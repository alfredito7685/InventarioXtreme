<?php
declare(strict_types=1);

/* ---------- Mercado Libre: kits virtuales (migración 012) ----------
   Guía "Kits virtuales": un kit agrupa de 2 a 6 productos del vendedor y su stock lo calcula ML. Al venderse,
   ML crea UNA ORDEN POR COMPONENTE, ligadas entre sí; con el order_id de cualquiera, el recurso de bundle
   regresa todas las órdenes de esa venta de kit.
   Si las órdenes vienen en un pack, ya caen juntas como carrito y aquí no se hace nada. Sin pack, se consulta
   el bundle y todas las órdenes del kit forman una sola venta, con la misma lógica que un carrito:
   número de venta = id del bundle (o "B" + el menor order_id del grupo si ML no da id). */

/** Ruta del recurso de bundle. CONFIRMAR con una venta de kit real (puede ser /orders/{id}/bundle u otra). */
const ML_RUTA_BUNDLE = '/orders/%s/bundle';

/**
 * ¿Esta orden es de un componente de kit? Cualquier indicio: nodo bundle en la orden o en su renglón, etiqueta
 * de kit (ML_TAGS_KIT) en la orden o en el ítem, o el ítem es una publicación guardada como kit (kit_ml = 1).
 * CONFIRMAR qué indicio trae la orden real.
 */
function ml_orden_es_de_kit(int $cuenta_id, array $orden): bool
{
    if (!empty($orden['bundle']) || !empty($orden['bundle_id'])) return true;
    if (array_intersect(ML_TAGS_KIT, array_map('strval', (array)($orden['tags'] ?? [])))) return true;
    foreach ((array)($orden['order_items'] ?? []) as $oi) {
        if (!empty($oi['bundle']) || !empty($oi['item']['bundle'])) return true;
        if (array_intersect(ML_TAGS_KIT, array_map('strval', (array)($oi['item']['tags'] ?? [])))) return true;
        $item = (string)($oi['item']['id'] ?? '');
        if ($item !== '' && valor("SELECT 1 FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND externo_id = ? AND kit_ml = 1 LIMIT 1", [$cuenta_id, $item])) return true;
    }
    return false;
}

/** Id de orden de un elemento de la lista del bundle (número suelto u objeto con id / order_id). */
function ml_id_orden_de($x): ?string
{
    if (is_array($x)) $x = $x['id'] ?? ($x['order_id'] ?? null);
    return is_scalar($x) && preg_match('/^\d+$/', (string)$x) ? (string)$x : null;
}

/**
 * Las órdenes hermanas de un kit. Regresa ['ok' => bool, 'id' => ?string (id del bundle), 'ordenes' => [order_id…],
 * 'titulo' => ?string]. Si ML no responde, ok = false y solo la orden que llegó. La respuesta se lee con tolerancia.
 */
function ml_grupo_kit(int $cuenta_id, array $orden): array
{
    $oid = (string)$orden['id'];
    $r = ml_api($cuenta_id, 'GET', sprintf(ML_RUTA_BUNDLE, rawurlencode($oid)));
    if ($r['http'] !== 200 || !is_array($r['datos'])) return ['ok' => false, 'id' => null, 'ordenes' => [$oid], 'titulo' => null];
    $d = $r['datos'];
    $b = isset($d['bundle']) && is_array($d['bundle']) ? $d['bundle'] + $d : $d;
    $lista = $b['orders'] ?? ($b['order_ids'] ?? ($b['related_orders'] ?? ($b['results'] ?? (array_is_list_compat($b) ? $b : []))));
    $ids = [$oid];
    foreach ((array)$lista as $x) if (($id = ml_id_orden_de($x)) !== null) $ids[] = $id;
    $id_bundle = $b['id'] ?? ($b['bundle_id'] ?? ($orden['bundle_id'] ?? ($orden['bundle']['id'] ?? null)));
    $titulo = $b['title'] ?? ($b['item']['title'] ?? null);
    return ['ok' => true, 'id' => is_scalar($id_bundle) && (string)$id_bundle !== '' ? (string)$id_bundle : null,
            'ordenes' => array_values(array_unique($ids)), 'titulo' => is_string($titulo) && $titulo !== '' ? $titulo : null];
}

/** Número de venta estable del grupo: el id del bundle; si ML no lo da, "B" + el menor order_id. */
function ml_numero_kit(array $grupo): string
{
    if ($grupo['id'] !== null) return mb_substr($grupo['id'], 0, 60);
    $ids = $grupo['ordenes'];
    usort($ids, fn($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
    return 'B' . $ids[0];
}

/** Título de la publicación del kit: el del bundle; si no, el de la publicación guardada como kit; si no, uno genérico. */
function ml_titulo_kit(int $cuenta_id, array $grupo, array $ordenes): string
{
    if ($grupo['titulo']) return mb_substr($grupo['titulo'], 0, 255);
    foreach ($ordenes as $o) foreach ((array)($o['order_items'] ?? []) as $oi) {
        $t = valor("SELECT titulo FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND externo_id = ? AND kit_ml = 1 LIMIT 1", [$cuenta_id, (string)($oi['item']['id'] ?? '')]);
        if ($t) return mb_substr((string)$t, 0, 255);
    }
    return 'Kit de Mercado Libre';
}

/** Venta de kit ya registrada con este envío (para unir un componente cuando el bundle no respondió). */
function venta_kit_por_envio(int $cuenta_id, ?string $shipment_id): ?array
{
    if (!$shipment_id) return null;
    return fila('SELECT * FROM ventas WHERE cuenta_ml_id = ? AND ml_shipment_id = ? AND ml_kit_titulo IS NOT NULL ORDER BY id LIMIT 1', [$cuenta_id, $shipment_id]) ?: null;
}

/**
 * Une a una venta de kit ya registrada las órdenes componente que le faltaban: cada una aporta su renglón y
 * se aparta lo suyo (como un carrito). Si la venta ya no está por surtir, no se toca y se avisa.
 * $nuevas: [order_id => orden]; $renglones: los renglones de esas órdenes (ml_ligar_renglon).
 */
function unir_ordenes_kit(array $v, int $cuenta_id, array $nuevas, array $renglones): void
{
    $venta_id = (int)$v['id'];
    if (!$nuevas) return;
    if ($v['estado'] !== 'pendiente_surtir' && !$v['es_full']) {
        crear_aviso('kit_componente_tarde', "venta:$venta_id:" . implode(',', array_keys($nuevas)),
            "Llegó un componente del kit de la venta {$v['folio']} (órdenes " . implode(', ', array_keys($nuevas)) . ') cuando ya estaba ' . mb_strtolower(etiqueta_estado_venta($v['estado'])) . '. Revisa que el paquete lleve todos los componentes.',
            true, $venta_id, $cuenta_id);
        foreach (array_keys($nuevas) as $o) q('INSERT IGNORE INTO venta_ordenes_ml (venta_id, cuenta_ml_id, ml_order_id) VALUES (?,?,?)', [$venta_id, $cuenta_id, (string)$o]);
        return;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        fila('SELECT id FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        // Otra notificación ya las unió: nada que hacer.
        $ya = array_map('strval', array_column(filas('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ?', [$venta_id]), 'ml_order_id'));
        $faltan = array_diff(array_map('strval', array_keys($nuevas)), $ya);
        if (!$faltan) { $pdo->commit(); return; }
        $renglones = array_values(array_filter($renglones, fn($r) => in_array((string)$r['orden'], $faltan, true)));
        $ligados = [];
        $sueltos = [];
        foreach ($renglones as $r) {
            if ($r['producto_id']) $ligados[(int)$r['producto_id']] = ($ligados[(int)$r['producto_id']] ?? []) + ['cantidad' => 0, 'r' => $r];
            if ($r['producto_id']) $ligados[(int)$r['producto_id']]['cantidad'] += $r['cantidad'];
            else $sueltos[] = $r;
        }
        foreach ($ligados as $pid => $x) {
            if (valor('SELECT 1 FROM venta_partidas WHERE venta_id = ? AND producto_id = ?', [$venta_id, $pid])) {
                q('UPDATE venta_partidas SET cantidad = cantidad + ? WHERE venta_id = ? AND producto_id = ?', [$x['cantidad'], $venta_id, $pid]);
            } else {
                [$precio_actual, $costo] = precio_costo_actual($pid);
                q('INSERT INTO venta_partidas (venta_id, producto_id, sku_externo, publicacion_id, cantidad, precio_unitario, costo_unitario) VALUES (?,?,?,?,?,?,?)',
                    [$venta_id, $pid, $x['r']['sku_externo'] !== null ? mb_substr((string)$x['r']['sku_externo'], 0, 80) : null, $x['r']['publicacion_id'], $x['cantidad'], $x['r']['precio_unitario'] ?? $precio_actual, $costo]);
            }
        }
        foreach ($sueltos as $r) {
            q('INSERT INTO venta_partidas (venta_id, producto_id, sku_externo, publicacion_id, cantidad, precio_unitario) VALUES (?,NULL,?,?,?,?)',
                [$venta_id, $r['sku_externo'] !== null ? mb_substr((string)$r['sku_externo'], 0, 80) : null, $r['publicacion_id'], $r['cantidad'], $r['precio_unitario']]);
        }
        if (!$v['es_full'] && $ligados) {
            $piezas = piezas_de_partidas(array_map(fn($x) => $x['cantidad'], $ligados));
            foreach ($piezas as $pid => $x) {
                q('INSERT INTO venta_avance (venta_id, producto_id, requeridas) VALUES (?,?,?) ON DUPLICATE KEY UPDATE requeridas = requeridas + VALUES(requeridas)', [$venta_id, $pid, $x['requeridas']]);
            }
            ajustar_reservado(array_map(fn($x) => $x['requeridas'], $piezas));
        }
        foreach ($faltan as $o) q('INSERT IGNORE INTO venta_ordenes_ml (venta_id, cuenta_ml_id, ml_order_id) VALUES (?,?,?)', [$venta_id, $cuenta_id, $o]);
        // La comisión de las órdenes que se unen se suma a la de la venta.
        $comision = null;
        foreach ($faltan as $o) foreach ((array)($nuevas[$o]['order_items'] ?? []) as $oi) {
            if (isset($oi['sale_fee'])) $comision = ($comision ?? 0.0) + (float)$oi['sale_fee'] * max(1, (int)($oi['quantity'] ?? 1));
        }
        if ($comision !== null) q('UPDATE ventas SET comision_ml = ROUND(COALESCE(comision_ml, 0) + ?, 2) WHERE id = ?', [$comision, $venta_id]);
        if ($sueltos) q('UPDATE ventas SET requiere_revision = 1 WHERE id = ?', [$venta_id]);
        bitacora('venta_cambio', "Se unió a la venta {$v['folio']} un componente del kit de Mercado Libre (orden " . implode(', ', $faltan) . ', '
            . array_sum(array_column($renglones, 'cantidad')) . ' pz)', 'venta', $venta_id, usuario_integraciones()['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}
