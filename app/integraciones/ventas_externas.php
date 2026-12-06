<?php
declare(strict_types=1);

/* ---------- Ventas que entran solas (ML y WooCommerce) ----------
   Reglas (7.5 y 7.6):
   - Nunca se pierde una venta: si un renglón no se puede ligar, la venta se crea igual con
     requiere_revision = 1 y el renglón con producto NULL + sku_externo. No se puede surtir hasta resolverlo.
   - Nunca se duplica: se busca por carrito/orden (ML), por tienda + número (Woo) o por canal + cuenta +
     número (una venta que la bodega capturó a mano). Si ya existe, se completa con los datos externos.
   - Full: se registra 'despachada' directamente, sin apartar ni descontar (no toca la bodega).
   - Las firma el usuario "Integraciones" (inactivo: nadie entra con él). */

const USUARIO_INTEGRACIONES = 'integraciones';

/** El usuario con el que se firman las acciones automáticas. Se crea la primera vez (inactivo, sin contraseña usable). */
function usuario_integraciones(): array
{
    static $u = null;
    if ($u) return $u;
    $f = fila('SELECT id, nombre, rol FROM usuarios WHERE usuario = ?', [USUARIO_INTEGRACIONES]);
    if (!$f) {
        // Solo se crea si ya hay un administrador real (si no, rompería el alta del primer administrador).
        if (!valor("SELECT 1 FROM usuarios WHERE rol = 'admin' AND usuario <> ? LIMIT 1", [USUARIO_INTEGRACIONES])) throw new RuntimeException('Primero crea el administrador.');
        q("INSERT IGNORE INTO usuarios (nombre, usuario, pass_hash, rol, activo) VALUES ('Integraciones (automático)', ?, ?, 'admin', 0)",
            [USUARIO_INTEGRACIONES, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
        $f = fila('SELECT id, nombre, rol FROM usuarios WHERE usuario = ?', [USUARIO_INTEGRACIONES]);
    }
    return $u = ['id' => (int)$f['id'], 'nombre' => $f['nombre'], 'rol' => 'admin'];
}

/* ---------- Avisos ---------- */

/** Crea un aviso (una sola vez por $clave). Los urgentes se mandan por correo a los admins. */
function crear_aviso(string $tipo, string $clave, string $mensaje, bool $urgente, ?int $venta_id = null, ?int $cuenta_ml_id = null, ?int $tienda_woo_id = null): bool
{
    $st = q('INSERT IGNORE INTO avisos_integracion (clave, tipo, urgente, mensaje, venta_id, cuenta_ml_id, tienda_woo_id) VALUES (?,?,?,?,?,?,?)',
        [hash('sha256', $tipo . '|' . $clave), $tipo, $urgente ? 1 : 0, mb_substr($mensaje, 0, 500), $venta_id, $cuenta_ml_id, $tienda_woo_id]);
    $nuevo = $st->rowCount() > 0;
    if ($nuevo && $urgente) avisar_admins(mb_substr($mensaje, 0, 80), $mensaje);
    return $nuevo;
}

function atender_aviso(int $id, array $usuario, string $nota): bool
{
    return q('UPDATE avisos_integracion SET atendido = NOW(), atendido_por = ?, nota = ? WHERE id = ? AND atendido IS NULL',
        [$usuario['id'], mb_substr(trim($nota), 0, 255) ?: null, $id])->rowCount() > 0;
}

function contar_avisos_pendientes(): int
{
    return (int)valor('SELECT COUNT(*) FROM avisos_integracion WHERE atendido IS NULL');
}

/* ---------- Registrar ---------- */

/** Venta que ya existe para estos datos externos (o null). */
function venta_externa_existente(array $d): ?array
{
    if ($d['origen'] === 'api_ml') {
        if (!empty($d['ml_pack_id']) && ($v = fila('SELECT * FROM ventas WHERE cuenta_ml_id = ? AND ml_pack_id = ?', [$d['cuenta_ml_id'], $d['ml_pack_id']]))) return $v;
        foreach ((array)($d['ordenes_ml'] ?? []) as $o) {
            if ($v = fila('SELECT v.* FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id = ?', [$d['cuenta_ml_id'], $o])) return $v;
        }
        // Capturada a mano por la bodega con el número de carrito o de orden.
        $numeros = array_values(array_unique(array_filter(array_merge([(string)($d['ml_pack_id'] ?? '')], array_map('strval', (array)($d['ordenes_ml'] ?? []))))));
        if ($numeros) {
            $marcas = implode(',', array_fill(0, count($numeros), '?'));
            return fila("SELECT * FROM ventas WHERE canal_id = ? AND cuenta_ml_id = ? AND numero_venta IN ($marcas) ORDER BY id LIMIT 1",
                array_merge([$d['canal_id'], $d['cuenta_ml_id']], $numeros)) ?: null;
        }
        return null;
    }
    return fila('SELECT * FROM ventas WHERE (tienda_woo_id = ? AND numero_venta = ?) OR (canal_id = ? AND cuenta_ml_id IS NULL AND numero_venta = ?) ORDER BY id LIMIT 1',
        [$d['tienda_woo_id'], $d['numero_venta'], $d['canal_id'], $d['numero_venta']]) ?: null;
}

/**
 * Registra una venta externa. $d: origen ('api_ml'|'woo'), canal_id, cuenta_ml_id, tienda_woo_id, numero_venta,
 * ml_pack_id, ml_shipment_id, logistica, fecha_limite_despacho, estado_externo, fecha_venta (Y-m-d local),
 * es_full, nota, ordenes_ml (lista de order_id).
 * $renglones: [['producto_id' => ?int, 'publicacion_id' => ?int, 'sku_externo' => ?string, 'cantidad' => int, 'precio_unitario' => ?float]].
 * Regresa ['id', 'nueva' => bool].
 */
function registrar_venta_externa(array $d, array $renglones): array
{
    $sys = usuario_integraciones();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($ya = venta_externa_existente($d)) {
            completar_venta_externa((int)$ya['id'], $d);
            $pdo->commit();
            return ['id' => (int)$ya['id'], 'nueva' => false];
        }

        // Juntar renglones del mismo producto (una partida por producto); los sin ligar van uno por uno.
        $ligados = [];
        $sueltos = [];
        foreach ($renglones as $r) {
            $cant = max(1, (int)$r['cantidad']);
            if (!empty($r['producto_id'])) {
                $pid = (int)$r['producto_id'];
                $x = $ligados[$pid] ?? ['cantidad' => 0, 'importe' => 0.0, 'con_precio' => true, 'publicacion_id' => $r['publicacion_id'] ?? null, 'sku_externo' => $r['sku_externo'] ?? null];
                $x['cantidad'] += $cant;
                if (isset($r['precio_unitario']) && $r['precio_unitario'] !== null) $x['importe'] += $cant * (float)$r['precio_unitario'];
                else $x['con_precio'] = false;
                $ligados[$pid] = $x;
            } else {
                $sueltos[] = $r + ['cantidad' => $cant];
            }
        }
        $es_full = !empty($d['es_full']);
        $piezas = $es_full ? [] : piezas_de_partidas(array_map(fn($x) => $x['cantidad'], $ligados));
        $sin_stock = 0;
        foreach ($piezas as $pid => $x) {
            $f = fila('SELECT stock, reservado FROM productos WHERE id = ? FOR UPDATE', [$pid]);
            if ($x['requeridas'] > (int)$f['stock'] - (int)$f['reservado']) $sin_stock = 1;
        }
        $folio = siguiente_folio();
        q('INSERT INTO ventas (folio, canal_id, cuenta_ml_id, tienda_woo_id, numero_venta, ml_pack_id, ml_shipment_id, logistica, fecha_limite_despacho,
                               estado_externo, fecha_venta, nota, estado, origen, requiere_revision, rebasa_disponible, sin_stock, es_full,
                               registrada_por, despachada_por, despachada)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$folio, $d['canal_id'], $d['cuenta_ml_id'] ?? null, $d['tienda_woo_id'] ?? null, mb_substr((string)$d['numero_venta'], 0, 60),
             $d['ml_pack_id'] ?? null, $d['ml_shipment_id'] ?? null, $d['logistica'] ?? null, $d['fecha_limite_despacho'] ?? null,
             isset($d['estado_externo']) ? mb_substr((string)$d['estado_externo'], 0, 40) : null, $d['fecha_venta'], isset($d['nota']) ? mb_substr((string)$d['nota'], 0, 255) : null,
             $es_full ? 'despachada' : 'pendiente_surtir', $d['origen'], $sueltos ? 1 : 0, $sin_stock, $sin_stock, $es_full ? 1 : 0,
             $sys['id'], $es_full ? $sys['id'] : null, $es_full ? date('Y-m-d H:i:s') : null]);
        $id = (int)$pdo->lastInsertId();

        foreach ($ligados as $pid => $x) {
            [$precio_actual, $costo] = precio_costo_actual($pid);
            $precio = $x['con_precio'] ? round($x['importe'] / $x['cantidad'], 2) : $precio_actual;
            q('INSERT INTO venta_partidas (venta_id, producto_id, sku_externo, publicacion_id, cantidad, precio_unitario, costo_unitario) VALUES (?,?,?,?,?,?,?)',
                [$id, $pid, $x['sku_externo'] !== null ? mb_substr((string)$x['sku_externo'], 0, 80) : null, $x['publicacion_id'], $x['cantidad'], $precio, $costo]);
        }
        foreach ($sueltos as $r) {
            q('INSERT INTO venta_partidas (venta_id, producto_id, sku_externo, publicacion_id, cantidad, precio_unitario) VALUES (?,NULL,?,?,?,?)',
                [$id, isset($r['sku_externo']) ? mb_substr((string)$r['sku_externo'], 0, 80) : null, $r['publicacion_id'] ?? null, $r['cantidad'], $r['precio_unitario'] ?? null]);
        }
        foreach ($piezas as $pid => $x) q('INSERT INTO venta_avance (venta_id, producto_id, requeridas) VALUES (?,?,?)', [$id, $pid, $x['requeridas']]);
        if ($piezas) ajustar_reservado(array_map(fn($x) => $x['requeridas'], $piezas));
        foreach ((array)($d['ordenes_ml'] ?? []) as $o) q('INSERT INTO venta_ordenes_ml (venta_id, cuenta_ml_id, ml_order_id) VALUES (?,?,?)', [$id, $d['cuenta_ml_id'], $o]);

        $donde = $d['origen'] === 'api_ml' ? 'Mercado Libre' : 'la página';
        bitacora('venta_alta', "Entró sola desde $donde la venta $folio (" . array_sum(array_map(fn($r) => max(1, (int)$r['cantidad']), $renglones)) . ' pz'
            . ($es_full ? ', Full' : '') . ($sueltos ? ', con renglones por revisar' : '') . ')', 'venta', $id, $sys['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        // Otro proceso la registró al mismo tiempo: se usa esa.
        if (es_duplicado($ex) && ($ya = venta_externa_existente($d))) return ['id' => (int)$ya['id'], 'nueva' => false];
        throw $ex;
    }
    if ($sin_stock) {
        crear_aviso('sobreventa', "venta:$id", "La venta $folio entró sin existencia suficiente (sobreventa): revisa si hay piezas sin registrar o avisa al cliente.",
            true, $id, $d['cuenta_ml_id'] ?? null, $d['tienda_woo_id'] ?? null);
    }
    if ($sueltos) {
        crear_aviso('venta_sin_ligar', "venta:$id", "La venta $folio entró con " . count($sueltos) . ' renglón(es) sin producto (' . implode(', ', array_map(fn($r) => $r['sku_externo'] ?? 'sin SKU', $sueltos))
            . '). No se puede surtir hasta decir qué producto es.', false, $id, $d['cuenta_ml_id'] ?? null, $d['tienda_woo_id'] ?? null);
    }
    return ['id' => $id, 'nueva' => true];
}

/** A una venta que ya existe (otra notificación, o capturada a mano) le pone los datos externos que falten. Va dentro de transacción. */
function completar_venta_externa(int $venta_id, array $d): void
{
    $sets = [];
    $par = [];
    foreach (['ml_pack_id', 'ml_shipment_id', 'logistica', 'fecha_limite_despacho', 'estado_externo', 'tienda_woo_id'] as $c) {
        if (!array_key_exists($c, $d) || $d[$c] === null || $d[$c] === '') continue;
        // ml_pack_id y tienda_woo_id solo si estaban vacíos (no se cambia la identidad de una venta).
        $sets[] = in_array($c, ['ml_pack_id', 'tienda_woo_id'], true) ? "$c = COALESCE($c, ?)" : "$c = ?";
        $par[] = $c === 'estado_externo' ? mb_substr((string)$d[$c], 0, 40) : $d[$c];
    }
    if ($sets) {
        $par[] = $venta_id;
        try { q('UPDATE ventas SET ' . implode(', ', $sets) . ' WHERE id = ?', $par); }
        catch (PDOException $ex) { if (!es_duplicado($ex)) throw $ex; }   // ese pack ya lo tiene otra venta: se deja como está
    }
    foreach ((array)($d['ordenes_ml'] ?? []) as $o) {
        q('INSERT IGNORE INTO venta_ordenes_ml (venta_id, cuenta_ml_id, ml_order_id) VALUES (?,?,?)', [$venta_id, $d['cuenta_ml_id'], $o]);
    }
}

/* ---------- Renglones sin producto ---------- */

/**
 * Dice qué producto es un renglón que entró sin ligar. Si la venta está pendiente de surtir, aparta las
 * piezas. Si $ligar_publicacion y el renglón vino de una publicación sin ligar, también la liga (bitácora).
 */
function resolver_partida_externa(int $partida_id, int $producto_id, array $usuario, bool $ligar_publicacion = true): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pa = fila('SELECT * FROM venta_partidas WHERE id = ?', [$partida_id]);
        if (!$pa) throw new RuntimeException('Ese renglón no existe.');
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [(int)$pa['venta_id']]);
        $pa = fila('SELECT * FROM venta_partidas WHERE id = ? FOR UPDATE', [$partida_id]);
        if ($pa['producto_id'] !== null) throw new RuntimeException('Ese renglón ya tiene producto.');
        if ($v['estado'] === 'cancelada') throw new RuntimeException('La venta está cancelada.');
        if (!$v['es_full'] && $v['estado'] !== 'pendiente_surtir') throw new RuntimeException('La venta ya no está pendiente de surtir.');
        $p = fila('SELECT id, nombre, activo FROM productos WHERE id = ?', [$producto_id]);
        if (!$p || !$p['activo']) throw new RuntimeException('Elige un producto activo.');
        if (valor('SELECT 1 FROM venta_partidas WHERE venta_id = ? AND producto_id = ?', [(int)$v['id'], $producto_id])) {
            throw new RuntimeException('Esa venta ya tiene un renglón con "' . $p['nombre'] . '". Si es el mismo producto, cancela la venta y regístrala a mano.');
        }
        [, $costo] = precio_costo_actual($producto_id);
        q('UPDATE venta_partidas SET producto_id = ?, costo_unitario = ? WHERE id = ?', [$producto_id, $costo, $partida_id]);
        if (!$v['es_full']) {
            $piezas = piezas_de_partidas([$producto_id => (int)$pa['cantidad']]);
            foreach ($piezas as $pid => $x) {
                q('INSERT INTO venta_avance (venta_id, producto_id, requeridas) VALUES (?,?,?) ON DUPLICATE KEY UPDATE requeridas = requeridas + VALUES(requeridas)',
                    [(int)$v['id'], $pid, $x['requeridas']]);
            }
            ajustar_reservado(array_map(fn($x) => $x['requeridas'], $piezas));
        }
        $quedan = (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ? AND producto_id IS NULL', [(int)$v['id']]);
        q('UPDATE ventas SET requiere_revision = ? WHERE id = ?', [$quedan ? 1 : 0, (int)$v['id']]);
        bitacora('venta_cambio', $usuario['nombre'] . ' dijo que el renglón "' . ($pa['sku_externo'] ?? 'sin SKU') . '" de la venta ' . $v['folio'] . ' es "' . $p['nombre'] . '"', 'venta', (int)$v['id']);
        if (!$quedan) q("UPDATE avisos_integracion SET atendido = NOW(), atendido_por = ? WHERE tipo = 'venta_sin_ligar' AND venta_id = ? AND atendido IS NULL", [$usuario['id'], (int)$v['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    if ($ligar_publicacion && $pa['publicacion_id'] && valor('SELECT 1 FROM publicaciones WHERE id = ? AND producto_id IS NULL', [(int)$pa['publicacion_id']])) {
        ligar_publicacion((int)$pa['publicacion_id'], $producto_id, $usuario);
    }
}

/* ---------- Cancelada o enviada en la plataforma ---------- */

/**
 * La plataforma canceló la venta (7.5): pendiente → se libera lo apartado; surtida o empacada → se regresa
 * el stock y aviso URGENTE "detener el paquete"; despachada → no se cancela, aviso para la devolución.
 * Full: se marca cancelada sin tocar stock.
 */
function cancelar_venta_externa(int $venta_id, string $motivo, string $donde): void
{
    $v = fila('SELECT * FROM ventas WHERE id = ?', [$venta_id]);
    if (!$v || $v['estado'] === 'cancelada') return;
    $sys = usuario_integraciones();
    $ids = ['venta_id' => $venta_id, 'cuenta' => $v['cuenta_ml_id'] ? (int)$v['cuenta_ml_id'] : null, 'tienda' => $v['tienda_woo_id'] ? (int)$v['tienda_woo_id'] : null];
    if ($v['es_full']) {
        q("UPDATE ventas SET estado = 'cancelada', cancelada_por = ?, cancelada = NOW(), motivo_cancelacion = ? WHERE id = ? AND estado <> 'cancelada'", [$sys['id'], $motivo, $venta_id]);
        bitacora('venta_cancelada', "La venta Full {$v['folio']} se canceló en $donde", 'venta', $venta_id, $sys['id']);
        return;
    }
    if ($v['estado'] === 'despachada') {
        crear_aviso('cancelada_despachada', "venta:$venta_id", "La venta {$v['folio']} se canceló en $donde pero ya estaba despachada: gestiona la devolución con el cliente.", true, $venta_id, $ids['cuenta'], $ids['tienda']);
        return;
    }
    $estaba = $v['estado'];
    cancelar_venta($venta_id, $sys, $motivo);
    if (in_array($estaba, ['surtida', 'empacada'], true)) {
        crear_aviso('cancelada_armada', "venta:$venta_id", "Venta {$v['folio']} cancelada en $donde pero ya se armó: detener el paquete. El stock ya se regresó al inventario.", true, $venta_id, $ids['cuenta'], $ids['tienda']);
    }
}

/** La plataforma dice que el paquete salió: empacada → despachada; si no se completó en bodega, aviso urgente. */
function marcar_enviada_externa(int $venta_id, string $donde, ?string $guia = null): void
{
    $v = fila('SELECT * FROM ventas WHERE id = ?', [$venta_id]);
    if (!$v || in_array($v['estado'], ['despachada', 'cancelada'], true)) return;
    if ($v['estado'] === 'empacada') {
        $sys = usuario_integraciones();
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
            if ($v['estado'] === 'empacada') {
                cambiar_estado_venta($v, 'despachada', $sys['id'], $guia !== null && $guia !== '' && !$v['guia'] ? ['guia' => mb_substr($guia, 0, 80)] : []);
                bitacora('venta_estado', "La venta {$v['folio']} quedó despachada: $donde avisó que el paquete salió", 'venta', $venta_id, $sys['id']);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return;
    }
    crear_aviso('salio_sin_proceso', "venta:$venta_id", "$donde dice que la venta {$v['folio']} ya salió, pero en bodega no se completó el proceso (está " . mb_strtolower(etiqueta_estado_venta($v['estado'])) . '). Revisa si el paquete salió sin escanear.',
        true, $venta_id, $v['cuenta_ml_id'] ? (int)$v['cuenta_ml_id'] : null, $v['tienda_woo_id'] ? (int)$v['tienda_woo_id'] : null);
}
