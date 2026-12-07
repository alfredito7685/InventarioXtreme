<?php
declare(strict_types=1);

/* ---------- Mercado Libre Full: envíos, tránsito, cobertura y alertas (7.11) ----------
   Tres bolsas que nunca se mezclan:
     Bodega      = productos.stock (nuestros movimientos; envio_full resta, retorno_full suma)
     En tránsito = enviado − recibido por ML − no disponible, de envíos sin cerrar
     En Full     = stock_full (lo que dice ML; solo se lee)
   Flujo: borrador → preparando (aparta) → escaneo → "Confirmar salida a Full" (movimiento envio_full, libera
   lo apartado) → enviado → recibido_parcial / recibido (lo dice ML) o con_diferencias (lo cierra un admin). */

const ESTADOS_ENVIO_FULL = [
    'borrador' => 'Borrador',
    'preparando' => 'Preparando',
    'enviado' => 'En tránsito',
    'recibido_parcial' => 'Recibido en parte',
    'recibido' => 'Recibido',
    'con_diferencias' => 'Con diferencias',
    'cancelado' => 'Cancelado',
];
const MOTIVOS_RETORNO_FULL = ['RETIRO SOLICITADO', 'DEVOLUCIÓN DE MERCADO LIBRE', 'PRODUCTO NO APTO'];

function envio_full(int $id): ?array
{
    return fila('SELECT e.*, c.alias cuenta, u.nombre creado_por_nombre, ue.nombre enviado_por_nombre
                   FROM envios_full e JOIN cuentas_ml c ON c.id = e.cuenta_ml_id JOIN usuarios u ON u.id = e.creado_por
                   LEFT JOIN usuarios ue ON ue.id = e.enviado_por WHERE e.id = ?', [$id]);
}

function partidas_envio_full(int $envio_id): array
{
    return filas('SELECT ep.*, p.nombre, p.sku, p.stock, p.reservado, p.es_kit, pu.externo_id, pu.titulo pub_titulo, pu.inventory_id,
                         ' . SQL_CODIGO_PRINCIPAL . ' codigo
                    FROM envio_full_partidas ep JOIN productos p ON p.id = ep.producto_id JOIN publicaciones pu ON pu.id = ep.publicacion_id
                   WHERE ep.envio_full_id = ? ORDER BY p.nombre', [$envio_id]);
}

/** La publicación Full ligada a este producto en esa cuenta (o null). */
function publicacion_full(int $cuenta_id, int $producto_id): ?array
{
    return fila("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND producto_id = ? AND logistica = 'fulfillment'
                  ORDER BY inventory_id IS NULL, id LIMIT 1", [$cuenta_id, $producto_id]) ?: null;
}

/** Piezas a apartar de unas partidas [producto_id => cantidad] (los kits se abren en sus piezas). */
function piezas_envio(array $cantidades): array
{
    return array_map(fn($x) => $x['requeridas'], piezas_de_partidas(array_filter($cantidades)));
}

function crear_envio_full(int $cuenta_id, array $usuario): int
{
    if (!valor("SELECT 1 FROM cuentas_ml WHERE id = ? AND activo = 1", [$cuenta_id])) throw new RuntimeException('Elige una cuenta de Mercado Libre activa.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $folio = siguiente_folio('full', 'F-');
        q('INSERT INTO envios_full (folio, cuenta_ml_id, creado_por) VALUES (?,?,?)', [$folio, $cuenta_id, $usuario['id']]);
        $id = (int)$pdo->lastInsertId();
        bitacora('full', $usuario['nombre'] . " creó el envío a Full $folio", 'envio_full', $id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $id;
}

/**
 * Guarda las cantidades del envío ([producto_id => cantidad]; 0 quita el renglón) y sus datos.
 * En 'preparando' ajusta lo apartado por la diferencia. Solo en borrador o preparando.
 */
function guardar_envio_full(int $envio_id, array $cantidades, array $datos, array $usuario): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e) throw new RuntimeException('Ese envío no existe.');
        if (!in_array($e['estado'], ['borrador', 'preparando'], true)) throw new RuntimeException('Solo se edita un envío en borrador o preparando.');
        $antes = [];
        foreach (filas('SELECT producto_id, cantidad, escaneadas FROM envio_full_partidas WHERE envio_full_id = ?', [$envio_id]) as $r) $antes[(int)$r['producto_id']] = $r;
        $despues = array_map(fn($r) => (int)$r['cantidad'], $antes);
        foreach ($cantidades as $pid => $cant) {
            $pid = (int)$pid;
            $cant = max(0, min(100000, (int)$cant));
            if ($cant === 0) {
                if (isset($antes[$pid])) {
                    if ((int)$antes[$pid]['escaneadas'] > 0) throw new RuntimeException('No se puede quitar un producto que ya se escaneó.');
                    q('DELETE FROM envio_full_partidas WHERE envio_full_id = ? AND producto_id = ?', [$envio_id, $pid]);
                }
                unset($despues[$pid]);
                continue;
            }
            $pub = publicacion_full((int)$e['cuenta_ml_id'], $pid);
            if (!$pub) throw new RuntimeException('"' . (string)valor('SELECT nombre FROM productos WHERE id = ?', [$pid]) . '" no tiene publicación Full ligada en esta cuenta.');
            if (isset($antes[$pid])) {
                if ($cant < (int)$antes[$pid]['escaneadas']) throw new RuntimeException('La cantidad no puede ser menor a lo ya escaneado.');
                q('UPDATE envio_full_partidas SET cantidad = ? WHERE envio_full_id = ? AND producto_id = ?', [$cant, $envio_id, $pid]);
            } else {
                q('INSERT INTO envio_full_partidas (envio_full_id, producto_id, publicacion_id, cantidad) VALUES (?,?,?,?)', [$envio_id, $pid, (int)$pub['id'], $cant]);
            }
            $despues[$pid] = $cant;
        }
        if ($e['estado'] === 'preparando') {
            $a = piezas_envio(array_map(fn($r) => (int)$r['cantidad'], $antes));
            $b = piezas_envio($despues);
            $dif = [];
            foreach ($a + $b as $pid => $_) $dif[$pid] = ($b[$pid] ?? 0) - ($a[$pid] ?? 0);
            ajustar_reservado(array_filter($dif));
        }
        $cita = trim((string)($datos['fecha_cita'] ?? ''));
        if ($cita !== '' && !strtotime($cita)) throw new RuntimeException('Fecha de cita no válida.');
        q('UPDATE envios_full SET inbound_ml = ?, fecha_cita = ?, nota = ? WHERE id = ?', [
            mb_substr(trim((string)($datos['inbound_ml'] ?? '')), 0, 40) ?: null,
            $cita !== '' ? date('Y-m-d H:i:s', strtotime($cita)) : null,
            mb_substr(trim((string)($datos['nota'] ?? '')), 0, 255) ?: null,
            $envio_id,
        ]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** borrador → preparando: aparta las piezas (igual que una venta) para que no se vendan en otras cuentas. */
function preparar_envio_full(int $envio_id, array $usuario): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e || $e['estado'] !== 'borrador') throw new RuntimeException('Solo un borrador pasa a preparando.');
        $cant = [];
        foreach (filas('SELECT producto_id, cantidad FROM envio_full_partidas WHERE envio_full_id = ?', [$envio_id]) as $r) $cant[(int)$r['producto_id']] = (int)$r['cantidad'];
        if (!$cant) throw new RuntimeException('Agrega al menos un producto.');
        ajustar_reservado(piezas_envio($cant));
        q("UPDATE envios_full SET estado = 'preparando' WHERE id = ?", [$envio_id]);
        bitacora('full', $usuario['nombre'] . " pasó el envío {$e['folio']} a preparando (" . array_sum($cant) . ' pz apartadas)', 'envio_full', $envio_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Escaneo en puerta: suma 1 al producto del código. Un producto que no va en el envío es error y no suma. */
function escanear_envio_full(int $envio_id, string $codigo): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e || $e['estado'] !== 'preparando') throw new RuntimeException('El envío no está en preparación.');
        $productos = array_map(fn($p) => (int)$p['id'], buscar_por_codigo($codigo));
        if (!$productos) throw new RuntimeException("El código $codigo no es de ningún producto.");
        $pa = null;
        foreach ($productos as $pid) {
            $pa = fila('SELECT ep.*, p.nombre FROM envio_full_partidas ep JOIN productos p ON p.id = ep.producto_id WHERE ep.envio_full_id = ? AND ep.producto_id = ? FOR UPDATE', [$envio_id, $pid]);
            if ($pa && (int)$pa['escaneadas'] < (int)$pa['cantidad']) break;
        }
        if (!$pa) throw new RuntimeException('Ese producto no va en este envío.');
        if ((int)$pa['escaneadas'] >= (int)$pa['cantidad']) throw new RuntimeException('Ya están todas las piezas de "' . $pa['nombre'] . '" (' . (int)$pa['cantidad'] . ').');
        q('UPDATE envio_full_partidas SET escaneadas = escaneadas + 1 WHERE id = ?', [(int)$pa['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return ['nombre' => $pa['nombre'], 'escaneadas' => (int)$pa['escaneadas'] + 1, 'cantidad' => (int)$pa['cantidad']];
}

/** Regresa a 0 el escaneo de un envío en preparación (por si se revolvió). */
function reiniciar_escaneo_full(int $envio_id, array $usuario): void
{
    $e = envio_full($envio_id);
    if (!$e || $e['estado'] !== 'preparando') throw new RuntimeException('El envío no está en preparación.');
    q('UPDATE envio_full_partidas SET escaneadas = 0 WHERE envio_full_id = ?', [$envio_id]);
    bitacora('full', $usuario['nombre'] . " reinició el escaneo del envío {$e['folio']}", 'envio_full', $envio_id);
}

/**
 * "Confirmar salida a Full", en UNA transacción: movimiento envio_full (−N) por producto, libera lo apartado
 * y pasa a enviado. Exige todo escaneado.
 */
function confirmar_salida_full(int $envio_id, array $usuario): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e || $e['estado'] !== 'preparando') throw new RuntimeException('El envío no está en preparación.');
        $partidas = filas('SELECT * FROM envio_full_partidas WHERE envio_full_id = ? ORDER BY producto_id', [$envio_id]);
        $faltan = array_sum(array_map(fn($p) => (int)$p['cantidad'] - (int)$p['escaneadas'], $partidas));
        if ($faltan > 0) throw new RuntimeException("Faltan $faltan piezas por escanear. Si van menos, baja la cantidad en el envío.");
        $cant = [];
        foreach ($partidas as $p) $cant[(int)$p['producto_id']] = (int)$p['cantidad'];
        ajustar_reservado(array_map(fn($n) => -$n, piezas_envio($cant)));
        $ops = array_map(fn($p) => [
            'producto_id' => (int)$p['producto_id'], 'tipo' => 'envio_full', 'cantidad' => (int)$p['cantidad'],
            'referencia' => $e['folio'], 'envio_full_id' => $envio_id, 'cuenta_ml_id' => (int)$e['cuenta_ml_id'],
            'nota' => $e['inbound_ml'] ? 'Envío ML ' . $e['inbound_ml'] : null,
        ], $partidas);
        $creados = registrar_movimientos($ops, (int)$usuario['id']);
        q("UPDATE envios_full SET estado = 'enviado', enviado_por = ?, enviado = NOW() WHERE id = ?", [$usuario['id'], $envio_id]);
        bitacora('full', $usuario['nombre'] . " confirmó la salida a Full del envío {$e['folio']} (" . array_sum($cant) . ' pz)', 'envio_full', $envio_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    evaluar_alertas_de($creados);
    return $creados;
}

/** Cancelar: solo antes de enviado. Si estaba preparando, libera lo apartado. */
function cancelar_envio_full(int $envio_id, array $usuario): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e || !in_array($e['estado'], ['borrador', 'preparando'], true)) throw new RuntimeException('Solo se cancela un envío que todavía no sale.');
        if ($e['estado'] === 'preparando') {
            $cant = [];
            foreach (filas('SELECT producto_id, cantidad FROM envio_full_partidas WHERE envio_full_id = ?', [$envio_id]) as $r) $cant[(int)$r['producto_id']] = (int)$r['cantidad'];
            ajustar_reservado(array_map(fn($n) => -$n, piezas_envio($cant)));
        }
        q("UPDATE envios_full SET estado = 'cancelado', cerrado = NOW(), cerrado_por = ? WHERE id = ?", [$usuario['id'], $envio_id]);
        bitacora('full', $usuario['nombre'] . " canceló el envío a Full {$e['folio']}", 'envio_full', $envio_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Un admin cierra un envío que no cuadró: lo que falta queda en la bitácora como pérdida en tránsito. */
function cerrar_envio_full(int $envio_id, string $motivo, array $usuario): void
{
    if ($usuario['rol'] !== 'admin') throw new RuntimeException('Solo un administrador cierra un envío con diferencias.');
    $motivo = mb_substr(trim($motivo), 0, 255);
    if ($motivo === '') throw new RuntimeException('Escribe el motivo del cierre.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $e = fila('SELECT * FROM envios_full WHERE id = ? FOR UPDATE', [$envio_id]);
        if (!$e || !in_array($e['estado'], ['enviado', 'recibido_parcial', 'con_diferencias'], true) || $e['cerrado']) throw new RuntimeException('Ese envío no se puede cerrar.');
        $faltan = [];
        foreach (partidas_envio_full($envio_id) as $p) {
            $n = (int)$p['cantidad'] - (int)$p['recibidas_ml'] - (int)$p['no_disponibles_ml'];
            if ($n > 0) $faltan[] = "$n × " . $p['nombre'];
        }
        q("UPDATE envios_full SET estado = IF(estado = 'enviado', 'con_diferencias', estado), cerrado = NOW(), cerrado_por = ?, motivo_cierre = ? WHERE id = ?",
            [$usuario['id'], $motivo, $envio_id]);
        bitacora('full', $usuario['nombre'] . " cerró el envío {$e['folio']}. " . ($faltan ? 'Pérdida en tránsito: ' . implode(', ', $faltan) . '. ' : '') . "Motivo: $motivo", 'envio_full', $envio_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Retorno de Full: entrada (+N) ligada a la cuenta, con motivo. */
function registrar_retorno_full(int $cuenta_id, array $cantidades, string $motivo, array $usuario, ?string $id_cliente = null): array
{
    $motivo = mayus($motivo);
    if (!in_array($motivo, MOTIVOS_RETORNO_FULL, true)) throw new RuntimeException('Elige el motivo del retorno.');
    if (!valor('SELECT 1 FROM cuentas_ml WHERE id = ?', [$cuenta_id])) throw new RuntimeException('Elige la cuenta de Mercado Libre.');
    $ops = [];
    foreach ($cantidades as $pid => $n) {
        if ((int)$n <= 0) continue;
        $ops[] = ['producto_id' => (int)$pid, 'tipo' => 'retorno_full', 'cantidad' => (int)$n, 'motivo' => $motivo, 'cuenta_ml_id' => $cuenta_id,
                  'referencia' => 'Retorno Full ' . valor('SELECT alias FROM cuentas_ml WHERE id = ?', [$cuenta_id])];
    }
    if (!$ops) throw new RuntimeException('Escanea al menos un producto.');
    return registrar_movimientos($ops, (int)$usuario['id'], $id_cliente);
}

/* ---------- Bolsas: tránsito y Full ---------- */

/** En tránsito por producto (y cuenta): [producto_id => piezas] o, con $por_cuenta, ["cuenta|producto" => piezas]. */
function en_transito_full(?array $producto_ids = null, bool $por_cuenta = false): array
{
    $w = $producto_ids !== null ? ' AND ep.producto_id IN (' . (implode(',', array_map('intval', $producto_ids)) ?: '0') . ')' : '';
    $out = [];
    foreach (filas("SELECT e.cuenta_ml_id, ep.producto_id, SUM(GREATEST(0, ep.cantidad - ep.recibidas_ml - ep.no_disponibles_ml)) n
                      FROM envio_full_partidas ep JOIN envios_full e ON e.id = ep.envio_full_id
                     WHERE e.estado IN ('enviado','recibido_parcial','con_diferencias') AND e.cerrado IS NULL $w
                     GROUP BY e.cuenta_ml_id, ep.producto_id") as $r) {
        $k = $por_cuenta ? $r['cuenta_ml_id'] . '|' . $r['producto_id'] : (int)$r['producto_id'];
        $out[$k] = ($out[$k] ?? 0) + (int)$r['n'];
    }
    return $out;
}

/** Bolsas de un producto: bodega, apartado, disponible, tránsito, Full (y desglose por cuenta). */
function bolsas_producto(array $p): array
{
    $pid = (int)$p['id'];
    $transito = en_transito_full([$pid], true);
    $por_cuenta = [];
    foreach (filas('SELECT s.cuenta_ml_id, c.alias, SUM(s.disponible) disponible, SUM(s.no_disponible) no_disponible
                      FROM stock_full s JOIN cuentas_ml c ON c.id = s.cuenta_ml_id WHERE s.producto_id = ? GROUP BY s.cuenta_ml_id, c.alias ORDER BY c.alias', [$pid]) as $r) {
        $por_cuenta[(int)$r['cuenta_ml_id']] = ['alias' => $r['alias'], 'full' => (int)$r['disponible'], 'no_disponible' => (int)$r['no_disponible'], 'transito' => 0];
    }
    foreach ($transito as $k => $n) {
        [$cid] = explode('|', (string)$k);
        $por_cuenta[(int)$cid] ??= ['alias' => (string)valor('SELECT alias FROM cuentas_ml WHERE id = ?', [(int)$cid]), 'full' => 0, 'no_disponible' => 0, 'transito' => 0];
        $por_cuenta[(int)$cid]['transito'] += $n;
    }
    $t = array_sum(array_column($por_cuenta, 'transito'));
    $f = array_sum(array_column($por_cuenta, 'full'));
    return ['bodega' => (int)$p['stock'], 'apartado' => (int)($p['reservado'] ?? 0), 'disponible' => disponible_producto($p),
            'transito' => $t, 'full' => $f, 'total' => (int)$p['stock'] + $t + $f, 'por_cuenta' => $por_cuenta];
}

/** Ventas Full de esa cuenta y producto en los últimos $dias (para el ritmo en Full). */
function ventas_full(int $cuenta_id, int $producto_id, int $dias): int
{
    return (int)valor("SELECT COALESCE(SUM(vp.cantidad), 0) FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                        WHERE v.es_full = 1 AND v.estado <> 'cancelada' AND v.cuenta_ml_id = ? AND vp.producto_id = ? AND v.fecha_venta >= CURDATE() - INTERVAL ? DAY",
        [$cuenta_id, $producto_id, $dias]);
}

/** Ritmo diario en Full (el mayor entre 7 y 30 días, como ritmo_venta()). */
function ritmo_full(int $cuenta_id, int $producto_id): float
{
    return max(ventas_full($cuenta_id, $producto_id, 7) / 7, ventas_full($cuenta_id, $producto_id, 30) / 30);
}

/**
 * Publicaciones Full con su cobertura: [cuenta, producto, disponible_full, transito, ritmo, dias, sugerido, alerta…].
 * $cuenta_id null = todas. Ordenadas por días de cobertura (las más urgentes primero).
 */
function cobertura_full(?int $cuenta_id = null): array
{
    $reabasto = max(1, (int)ajuste_app('dias_reabasto_full', 10));
    $objetivo = max(1, (int)ajuste_app('dias_objetivo_full', 30));
    $par = [];
    $w = '';
    if ($cuenta_id) { $w = ' AND s.cuenta_ml_id = ?'; $par[] = $cuenta_id; }
    $filas = filas("SELECT s.*, p.id, c.alias cuenta, p.nombre, p.sku, p.stock, p.reservado, p.es_kit, p.activo, pu.titulo, pu.externo_id
                      FROM stock_full s JOIN cuentas_ml c ON c.id = s.cuenta_ml_id JOIN productos p ON p.id = s.producto_id
                      JOIN publicaciones pu ON pu.id = s.publicacion_id
                     WHERE s.producto_id IS NOT NULL AND p.activo = 1 $w", $par);
    $transito = en_transito_full(array_column($filas, 'producto_id'), true);
    $out = [];
    foreach ($filas as $f) {
        $ritmo = ritmo_full((int)$f['cuenta_ml_id'], (int)$f['producto_id']);
        $tr = $transito[$f['cuenta_ml_id'] . '|' . $f['producto_id']] ?? 0;
        $dias = $ritmo > 0 ? (int)$f['disponible'] / $ritmo : null;
        $falta = $ritmo > 0 ? (int)ceil($ritmo * $objetivo - ((int)$f['disponible'] + $tr)) : 0;
        $alertas = [];
        if ($dias !== null && $dias < $reabasto + 3 && $tr < $falta + (int)$f['disponible']) $alertas[] = 'cobertura';
        if ($f['minimo_full'] !== null && (int)$f['disponible'] <= (int)$f['minimo_full']) $alertas[] = 'minimo';
        if ((int)$f['disponible'] === 0 && ventas_full((int)$f['cuenta_ml_id'], (int)$f['producto_id'], 30) > 0) $alertas[] = 'agotado';
        $out[] = $f + ['transito' => $tr, 'ritmo' => $ritmo, 'dias' => $dias, 'falta' => max(0, $falta), 'alertas' => $alertas, 'disponible_bodega' => disponible_producto($f)];
    }
    usort($out, fn($a, $b) => [$a['dias'] === null ? 1 : 0, $a['dias'] ?? 0] <=> [$b['dias'] === null ? 1 : 0, $b['dias'] ?? 0]);
    return $out;
}

/**
 * "Armar sugerido" de una cuenta: [producto_id => cantidad] para las publicaciones Full con alerta.
 * Cantidad = ritmo × días objetivo − (en Full + en tránsito), con tope en el disponible de bodega.
 * Si varias cuentas piden el mismo producto y no alcanza, se reparte proporcional al ritmo y se avisa.
 * Regresa ['cantidades' => [...], 'avisos' => [texto, …]].
 */
function armar_sugerido_full(int $cuenta_id): array
{
    $todas = array_filter(cobertura_full(), fn($r) => $r['alertas'] && $r['falta'] > 0);
    $por_producto = [];
    foreach ($todas as $r) $por_producto[(int)$r['producto_id']][] = $r;
    $cant = [];
    $avisos = [];
    foreach ($por_producto as $pid => $lista) {
        $mia = array_values(array_filter($lista, fn($r) => (int)$r['cuenta_ml_id'] === $cuenta_id));
        if (!$mia) continue;
        $disp = max(0, (int)$mia[0]['disponible_bodega']);
        $total = array_sum(array_column($lista, 'falta'));
        $pide = (int)$mia[0]['falta'];
        if ($total <= $disp) { $n = $pide; }
        else {
            $ritmos = array_sum(array_column($lista, 'ritmo')) ?: 1;
            $n = (int)floor($disp * ((float)$mia[0]['ritmo'] / $ritmos));
            $avisos[] = '"' . $mia[0]['nombre'] . "\": las cuentas piden $total y en bodega hay $disp disponibles; a esta cuenta le tocan $n (proporcional a su venta).";
        }
        if ($n > 0) $cant[$pid] = min($n, $disp);
    }
    return ['cantidades' => $cant, 'avisos' => $avisos];
}

/* ---------- Recepción en ML ---------- */

/**
 * Asigna una recepción de ML a los envíos en tránsito de esa cuenta y producto: primero el envío con el
 * mismo número de inbound; si no, del más viejo al más nuevo. Regresa las piezas que no cupieron.
 */
function asignar_recepcion_full(int $cuenta_id, string $inventory_id, int $disponibles, int $no_disponibles, ?string $inbound): int
{
    $pub = fila("SELECT id, producto_id FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND inventory_id = ? AND producto_id IS NOT NULL LIMIT 1", [$cuenta_id, $inventory_id]);
    if (!$pub) return $disponibles + $no_disponibles;
    $partidas = filas("SELECT ep.*, e.inbound_ml FROM envio_full_partidas ep JOIN envios_full e ON e.id = ep.envio_full_id
                        WHERE e.cuenta_ml_id = ? AND ep.producto_id = ? AND e.estado IN ('enviado','recibido_parcial','con_diferencias') AND e.cerrado IS NULL
                        ORDER BY (e.inbound_ml IS NOT NULL AND e.inbound_ml = ?) DESC, e.enviado, e.id FOR UPDATE",
        [$cuenta_id, (int)$pub['producto_id'], (string)$inbound]);
    $envios = [];
    foreach ($partidas as $p) {
        $hueco = (int)$p['cantidad'] - (int)$p['recibidas_ml'] - (int)$p['no_disponibles_ml'];
        if ($hueco <= 0) continue;
        $d = min($hueco, $disponibles); $disponibles -= $d; $hueco -= $d;
        $nd = min($hueco, $no_disponibles); $no_disponibles -= $nd;
        if ($d || $nd) {
            q('UPDATE envio_full_partidas SET recibidas_ml = recibidas_ml + ?, no_disponibles_ml = no_disponibles_ml + ? WHERE id = ?', [$d, $nd, (int)$p['id']]);
            $envios[(int)$p['envio_full_id']] = true;
        }
        if ($disponibles + $no_disponibles === 0) break;
    }
    foreach (array_keys($envios) as $eid) actualizar_estado_envio_full($eid);
    return $disponibles + $no_disponibles;
}

/** enviado / recibido_parcial / recibido según lo que ML confirmó. */
function actualizar_estado_envio_full(int $envio_id): void
{
    $t = fila('SELECT SUM(cantidad) plan, SUM(recibidas_ml + no_disponibles_ml) llego FROM envio_full_partidas WHERE envio_full_id = ?', [$envio_id]);
    $nuevo = (int)$t['llego'] <= 0 ? 'enviado' : ((int)$t['llego'] >= (int)$t['plan'] ? 'recibido' : 'recibido_parcial');
    q("UPDATE envios_full SET estado = IF(estado = 'con_diferencias' AND ? <> 'recibido', estado, ?), cerrado = IF(? = 'recibido', COALESCE(cerrado, NOW()), cerrado)
        WHERE id = ? AND estado IN ('enviado','recibido_parcial','con_diferencias')", [$nuevo, $nuevo, $nuevo, $envio_id]);
}

/**
 * Envíos que pasados dias_reabasto_full + 5 días no cuadran: pasan a con_diferencias, con alerta y aviso.
 * Regresa cuántos cambió.
 */
function revisar_diferencias_full(): int
{
    $dias = max(1, (int)ajuste_app('dias_reabasto_full', 10)) + 5;
    $n = 0;
    foreach (filas("SELECT e.*, c.alias cuenta FROM envios_full e JOIN cuentas_ml c ON c.id = e.cuenta_ml_id
                     WHERE e.estado IN ('enviado','recibido_parcial') AND e.cerrado IS NULL AND e.enviado < NOW() - INTERVAL ? DAY", [$dias]) as $e) {
        $t = fila('SELECT SUM(cantidad) plan, SUM(recibidas_ml) llego, SUM(no_disponibles_ml) no_disp FROM envio_full_partidas WHERE envio_full_id = ?', [(int)$e['id']]);
        q("UPDATE envios_full SET estado = 'con_diferencias' WHERE id = ?", [(int)$e['id']]);
        $msg = "Envío {$e['folio']} a cuenta {$e['cuenta']}: se mandaron " . (int)$t['plan'] . ', ML recibió ' . (int)$t['llego'] . ((int)$t['no_disp'] ? ' (+' . (int)$t['no_disp'] . ' no disponibles)' : '') . '.';
        foreach (reglas_activas() as $regla) {
            if ($regla['tipo'] !== 'full_diferencia_recepcion') continue;
            foreach (filas('SELECT producto_id FROM envio_full_partidas WHERE envio_full_id = ? AND cantidad > recibidas_ml + no_disponibles_ml', [(int)$e['id']]) as $p) {
                abrir_alerta($regla, (int)$p['producto_id'], $msg);
            }
        }
        crear_aviso('full_diferencia', 'envio:' . $e['id'], $msg . ' Revísalo y ciérralo con un motivo.', false, null, (int)$e['cuenta_ml_id']);
        $n++;
    }
    return $n;
}

/* ---------- Alertas de Full (se evalúan al leer el stock de Full) ---------- */

function evaluar_alertas_full(): void
{
    $reglas = array_filter(reglas_activas(), fn($r) => str_starts_with($r['tipo'], 'full_') && !in_array($r['tipo'], ['full_diferencia_recepcion', 'full_no_disponible'], true));
    if (!$reglas) return;
    $reabasto = max(1, (int)ajuste_app('dias_reabasto_full', 10));
    $por_producto = [];
    foreach (cobertura_full() as $r) $por_producto[(int)$r['producto_id']][] = $r;
    // Productos con alerta abierta de Full que ya no tienen publicación en stock_full: se resuelven.
    foreach ($reglas as $regla) {
        foreach (filas("SELECT producto_id FROM alertas WHERE regla_id = ? AND estado = 'abierta'", [$regla['id']]) as $a) {
            if (!isset($por_producto[(int)$a['producto_id']])) resolver_alerta($regla, (int)$a['producto_id']);
        }
    }
    foreach ($por_producto as $pid => $lista) {
        $p = producto($pid);
        if (!$p) continue;
        foreach ($reglas as $regla) {
            if (!regla_aplica($regla, $p)) continue;
            $msgs = [];
            foreach ($lista as $r) {
                $hay = in_array(match ($regla['tipo']) { 'full_cobertura_baja' => 'cobertura', 'full_minimo' => 'minimo', 'full_agotado' => 'agotado', default => '-' }, $r['alertas'], true);
                if ($regla['tipo'] === 'full_cobertura_baja' && $hay) $msgs[] = "A {$p['nombre']} en cuenta {$r['cuenta']} le quedan " . (int)floor((float)$r['dias']) . " días en Full; un envío tarda $reabasto.";
                elseif ($regla['tipo'] === 'full_minimo' && $hay) $msgs[] = "{$p['nombre']} en cuenta {$r['cuenta']}: " . (int)$r['disponible'] . " en Full (mínimo {$r['minimo_full']}).";
                elseif ($regla['tipo'] === 'full_agotado' && $hay) $msgs[] = "{$p['nombre']} se agotó en Full en cuenta {$r['cuenta']} y sí se vende: se está perdiendo venta.";
                elseif ($regla['tipo'] === 'full_sin_stock_bodega' && $r['alertas'] && $r['falta'] > (int)$r['disponible_bodega']) {
                    $msgs[] = "Full de {$r['cuenta']} necesita {$r['falta']} de {$p['nombre']}, pero en bodega solo hay " . max(0, (int)$r['disponible_bodega']) . ' disponibles.';
                }
            }
            if ($msgs) abrir_alerta($regla, $pid, implode(' ', $msgs));
            else resolver_alerta($regla, $pid);
        }
    }
}

/** Alerta de piezas no disponibles nuevas en Full (la llama la lectura de stock cuando sube no_disponible). */
function alerta_no_disponible_full(int $producto_id, string $cuenta, int $antes, int $ahora, ?string $detalle): void
{
    foreach (reglas_activas() as $regla) {
        if ($regla['tipo'] !== 'full_no_disponible') continue;
        $p = producto($producto_id);
        if (!$p || !regla_aplica($regla, $p)) continue;
        abrir_alerta($regla, $producto_id, "{$p['nombre']} en cuenta $cuenta: aparecieron piezas no disponibles en Full (de $antes a $ahora)" . ($detalle ? ": $detalle" : '') . '.');
    }
}

/** Resumen para el panel: piezas en Full, en tránsito, valor (si hay costo) y publicaciones por agotarse. */
function resumen_full(): array
{
    $f = fila('SELECT COALESCE(SUM(s.disponible), 0) piezas, SUM(s.disponible * p.costo) valor FROM stock_full s LEFT JOIN productos p ON p.id = s.producto_id');
    $t = en_transito_full();
    $valor_t = 0.0;
    foreach ($t as $pid => $n) $valor_t += $n * (float)(valor('SELECT costo FROM productos WHERE id = ?', [$pid]) ?? 0);
    $reabasto = max(1, (int)ajuste_app('dias_reabasto_full', 10));
    $por_agotarse = count(array_filter(cobertura_full(), fn($r) => $r['dias'] !== null && $r['dias'] < $reabasto + 3));
    return ['full' => (int)$f['piezas'], 'valor_full' => $f['valor'] !== null ? (float)$f['valor'] : null, 'transito' => array_sum($t),
            'valor_transito' => $valor_t, 'por_agotarse' => $por_agotarse, 'hay' => (bool)valor('SELECT 1 FROM stock_full LIMIT 1') || (bool)$t];
}

/* ---------- Por modelo (SKU): análisis por cuenta de Mercado Libre ----------
   Para el área de Full: un producto (modelo) y todas sus publicaciones de ML, cuenta por cuenta, con lo que hay
   en Full, lo que va en camino, lo vendido y los mínimos sugeridos. Los datos de publicaciones y del stock en Full
   llegan de la API de Mercado Libre (publicaciones y stock_full); las ventas, de las ventas registradas. */

/**
 * Ventas de ML de los últimos 30 días por cuenta y producto: ["cuenta|producto" => [v7, v30, f7, f30]]
 * (v = todas las de esa cuenta; f = solo las surtidas desde Full).
 */
function ventas_ml_por_cuenta(array $producto_ids): array
{
    $ids = array_values(array_filter(array_map('intval', $producto_ids)));
    if (!$ids) return [];
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach (filas("SELECT v.cuenta_ml_id, vp.producto_id,
                           SUM(CASE WHEN v.fecha_venta >= CURDATE() - INTERVAL 7 DAY THEN vp.cantidad ELSE 0 END) v7,
                           SUM(vp.cantidad) v30,
                           SUM(CASE WHEN v.es_full = 1 AND v.fecha_venta >= CURDATE() - INTERVAL 7 DAY THEN vp.cantidad ELSE 0 END) f7,
                           SUM(CASE WHEN v.es_full = 1 THEN vp.cantidad ELSE 0 END) f30
                      FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                     WHERE v.estado <> 'cancelada' AND v.cuenta_ml_id IS NOT NULL AND v.fecha_venta >= CURDATE() - INTERVAL 30 DAY
                       AND vp.producto_id IN ($marcas)
                     GROUP BY v.cuenta_ml_id, vp.producto_id", $ids) as $r) {
        $out[$r['cuenta_ml_id'] . '|' . $r['producto_id']] = ['v7' => (int)$r['v7'], 'v30' => (int)$r['v30'], 'f7' => (int)$r['f7'], 'f30' => (int)$r['f30']];
    }
    return $out;
}

/** Ritmo diario: el mayor entre la última semana y el mes (igual que ritmo_venta y ritmo_full). */
function ritmo_7_30(int $v7, int $v30): float
{
    return max($v7 / 7, $v30 / 30);
}

/**
 * Análisis de un modelo: bolsas (bodega, apartado, disponible, tránsito, Full) y, por cuenta de ML,
 * publicaciones, stock en Full, en camino, ventas, días de cobertura, mínimo actual y sugerido, y cuánto enviar.
 *   mínimo sugerido en Full = ritmo en Full × (días de reabasto de Full + 3)  (lo mismo que dispara la alerta)
 *   enviar = ritmo en Full × días objetivo − (en Full + en camino)
 */
function analisis_modelo(array $p): array
{
    $pid = (int)$p['id'];
    $reabasto = max(1, (int)ajuste_app('dias_reabasto_full', 10));
    $objetivo = max(1, (int)ajuste_app('dias_objetivo_full', 30));
    $ventas = ventas_ml_por_cuenta([$pid]);
    $transito = en_transito_full([$pid], true);
    $cuentas = [];
    $nueva = fn(int $cid, string $alias) => ['id' => $cid, 'alias' => $alias, 'pubs' => [], 'pubs_full' => 0, 'full' => 0, 'no_disponible' => 0,
        'transito' => (int)($transito["$cid|$pid"] ?? 0), 'minimo_full' => null, 'actualizado' => null];
    foreach (filas("SELECT pu.id, pu.cuenta_ml_id, c.alias, pu.externo_id, pu.variacion_id, pu.titulo, pu.estado_externo, pu.logistica,
                           pu.stock_externo, s.disponible, s.no_disponible, s.minimo_full, s.actualizado
                      FROM publicaciones pu JOIN cuentas_ml c ON c.id = pu.cuenta_ml_id
                      LEFT JOIN stock_full s ON s.publicacion_id = pu.id
                     WHERE pu.origen = 'ml' AND pu.producto_id = ? ORDER BY c.alias, pu.logistica, pu.externo_id", [$pid]) as $x) {
        $cid = (int)$x['cuenta_ml_id'];
        $cuentas[$cid] ??= $nueva($cid, (string)$x['alias']);
        $cuentas[$cid]['pubs'][] = $x;
        if ($x['logistica'] === 'fulfillment') {
            $cuentas[$cid]['pubs_full']++;
            $cuentas[$cid]['full'] += (int)$x['disponible'];
            $cuentas[$cid]['no_disponible'] += (int)$x['no_disponible'];
            if ($x['minimo_full'] !== null) $cuentas[$cid]['minimo_full'] = (int)($cuentas[$cid]['minimo_full'] ?? 0) + (int)$x['minimo_full'];
            if ($x['actualizado'] && $x['actualizado'] > (string)$cuentas[$cid]['actualizado']) $cuentas[$cid]['actualizado'] = $x['actualizado'];
        }
    }
    // Cuentas que vendieron el modelo aunque su publicación no esté ligada: también se enseñan.
    foreach ($ventas as $k => $v) {
        $cid = (int)explode('|', $k)[0];
        if (!isset($cuentas[$cid])) $cuentas[$cid] = $nueva($cid, (string)valor('SELECT alias FROM cuentas_ml WHERE id = ?', [$cid]));
    }
    foreach ($cuentas as $cid => &$c) {
        $v = $ventas["$cid|$pid"] ?? ['v7' => 0, 'v30' => 0, 'f7' => 0, 'f30' => 0];
        $c += $v;
        $c['ritmo'] = ritmo_7_30($v['v7'], $v['v30']);
        $c['ritmo_full'] = ritmo_7_30($v['f7'], $v['f30']);
        $c['es_full'] = $c['pubs_full'] > 0;
        $c['dias'] = $c['es_full'] && $c['ritmo_full'] > 0 ? $c['full'] / $c['ritmo_full'] : null;
        $c['minimo_sugerido'] = $c['es_full'] ? (int)ceil($c['ritmo_full'] * ($reabasto + 3)) : null;
        $c['enviar'] = $c['es_full'] && $c['ritmo_full'] > 0 ? max(0, (int)ceil($c['ritmo_full'] * $objetivo - $c['full'] - $c['transito'])) : 0;
        // Fase E: lo que sugiere Mercado Libre mandar a Full (reposición), para compararlo con el cálculo propio.
        $c['sugerencia_ml'] = $c['es_full'] && function_exists('sugerencia_full_ml') ? sugerencia_full_ml($cid, $pid) : null;
        $c['alerta'] = $c['es_full'] && (($c['dias'] !== null && $c['dias'] < $reabasto + 3)
            || ($c['minimo_full'] !== null && $c['full'] <= $c['minimo_full']) || ($c['full'] === 0 && $c['f30'] > 0));
    }
    unset($c);
    uasort($cuentas, fn($a, $b) => [$b['v30'], $a['alias']] <=> [$a['v30'], $b['alias']]);
    $bolsas = bolsas_producto($p);
    $enviar = array_sum(array_column($cuentas, 'enviar'));
    return [
        'bolsas' => $bolsas,
        'cuentas' => array_values($cuentas),
        'reabasto' => $reabasto,
        'objetivo' => $objetivo,
        'v30_ml' => array_sum(array_column($cuentas, 'v30')),
        'enviar' => $enviar,
        'no_alcanza' => $enviar > max(0, $bolsas['disponible']),
        'minimo_general' => ritmo_venta($pid, (int)$p['stock'])['sugerido'],
    ];
}

/**
 * Pone a las publicaciones Full de un modelo el mínimo sugerido de su cuenta (o de una sola cuenta).
 * Si una cuenta tiene varias publicaciones Full del mismo modelo, el mínimo se reparte entre ellas. 0 = sin mínimo.
 * Queda en la bitácora. Regresa cuántas publicaciones cambiaron.
 */
function aplicar_minimos_full(array $p, array $usuario, ?int $solo_cuenta = null): int
{
    $a = analisis_modelo($p);
    $n = 0;
    foreach ($a['cuentas'] as $c) {
        if (!$c['es_full'] || ($solo_cuenta && $c['id'] !== $solo_cuenta)) continue;
        $pubs = array_values(array_filter($c['pubs'], fn($x) => $x['logistica'] === 'fulfillment' && $x['actualizado'] !== null));
        if (!$pubs) continue;
        $cada = (int)ceil((int)$c['minimo_sugerido'] / count($pubs)) ?: null;
        foreach ($pubs as $x) {
            if ((string)$x['minimo_full'] === (string)$cada) continue;
            q('UPDATE stock_full SET minimo_full = ? WHERE publicacion_id = ?', [$cada, (int)$x['id']]);
            bitacora('producto_cambio', $usuario['nombre'] . " cambió el mínimo en Full de {$p['nombre']} en {$c['alias']} ({$x['externo_id']}) "
                . antes_despues($x['minimo_full'] ?? 'sin mínimo', $cada ?? 'sin mínimo'), 'producto', (int)$p['id'], (int)$usuario['id']);
            $n++;
        }
    }
    return $n;
}

/** Un producto por código, SKU, número de publicación de ML (MLM…) o SKU de la publicación. */
function modelo_por_codigo(string $texto): array
{
    $texto = trim($texto);
    if ($texto === '') return [];
    $pid = valor("SELECT producto_id FROM publicaciones WHERE origen = 'ml' AND producto_id IS NOT NULL AND (externo_id = ? OR sku_externo = ?) LIMIT 1",
        [mb_strtoupper($texto), $texto]);
    if ($pid) return filas('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [(int)$pid]);
    return buscar_productos($texto, 30);
}
