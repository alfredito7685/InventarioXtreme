<?php
declare(strict_types=1);

/* ---------- Mercado Libre Full: lectura del stock en Full y de las recepciones (7.11) ----------
   Solo LECTURA: el stock en Full lo manda Mercado Libre. Rutas a CONFIRMAR en la documentación vigente:
     GET /inventories/{inventory_id}/stock/fulfillment              → available_quantity, not_available_quantity, not_available_detail
     GET /stock/fulfillment/operations/search?seller_id=&inventory_id=&type=INBOUND_RECEPTION&date_from=
   Los envíos a los centros de ML se crean en el Seller Center; aquí solo se registra su número. */

/** Lee el stock en Full de todas las publicaciones Full ligadas de las cuentas conectadas. */
function ml_actualizar_stock_full(float $segundos = 40.0, ?int $solo_cuenta = null): array
{
    $r = ['leidas' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $par = [];
    $w = '';
    if ($solo_cuenta) { $w = ' AND pu.cuenta_ml_id = ?'; $par[] = $solo_cuenta; }
    $pubs = filas("SELECT pu.id, pu.cuenta_ml_id, pu.producto_id, pu.inventory_id, c.alias, s.no_disponible no_disp_antes, s.actualizado
                     FROM publicaciones pu JOIN cuentas_ml c ON c.id = pu.cuenta_ml_id
                     LEFT JOIN stock_full s ON s.publicacion_id = pu.id
                    WHERE pu.origen = 'ml' AND pu.logistica = 'fulfillment' AND pu.inventory_id IS NOT NULL AND pu.inventory_id <> ''
                      AND c.activo = 1 AND c.estado_conexion IN ('conectada','pausada') $w
                    ORDER BY s.actualizado IS NOT NULL, s.actualizado", $par);
    foreach ($pubs as $p) {
        if (microtime(true) > $limite) break;
        $res = ml_api((int)$p['cuenta_ml_id'], 'GET', '/inventories/' . rawurlencode((string)$p['inventory_id']) . '/stock/fulfillment');
        if ($res['http'] !== 200 || !is_array($res['datos'])) { $r['errores']++; continue; }
        $d = $res['datos'];
        $disp = (int)($d['available_quantity'] ?? 0);
        $nodisp = (int)($d['not_available_quantity'] ?? 0);
        $detalle = isset($d['not_available_detail']) ? json_encode($d['not_available_detail'], JSON_UNESCAPED_UNICODE) : null;
        q('INSERT INTO stock_full (publicacion_id, cuenta_ml_id, producto_id, inventory_id, disponible, no_disponible, detalle_no_disponible, actualizado)
           VALUES (?,?,?,?,?,?,?,NOW())
           ON DUPLICATE KEY UPDATE producto_id = VALUES(producto_id), inventory_id = VALUES(inventory_id), disponible = VALUES(disponible),
                                   no_disponible = VALUES(no_disponible), detalle_no_disponible = VALUES(detalle_no_disponible), actualizado = NOW()',
            [(int)$p['id'], (int)$p['cuenta_ml_id'], $p['producto_id'] ? (int)$p['producto_id'] : null, (string)$p['inventory_id'], $disp, $nodisp, $detalle]);
        if ($p['producto_id'] && $p['actualizado'] !== null && $nodisp > (int)$p['no_disp_antes']) {
            $motivos = implode(', ', array_map(fn($x) => ($x['status'] ?? '?') . ': ' . ($x['quantity'] ?? '?'), (array)($d['not_available_detail'] ?? [])));
            alerta_no_disponible_full((int)$p['producto_id'], (string)$p['alias'], (int)$p['no_disp_antes'], $nodisp, $motivos ?: null);
        }
        $r['leidas']++;
    }
    return $r;
}

/** Lee las recepciones de ML de los inventarios con envíos en tránsito y las asigna a los envíos. */
function ml_leer_recepciones_full(float $segundos = 30.0): array
{
    $r = ['operaciones' => 0, 'piezas' => 0, 'sin_asignar' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $abiertos = filas("SELECT e.cuenta_ml_id, pu.inventory_id, MIN(e.enviado) desde, c.ml_user_id
                         FROM envios_full e JOIN envio_full_partidas ep ON ep.envio_full_id = e.id JOIN publicaciones pu ON pu.id = ep.publicacion_id
                         JOIN cuentas_ml c ON c.id = e.cuenta_ml_id
                        WHERE e.estado IN ('enviado','recibido_parcial','con_diferencias') AND e.cerrado IS NULL AND pu.inventory_id IS NOT NULL
                          AND c.estado_conexion IN ('conectada','pausada')
                        GROUP BY e.cuenta_ml_id, pu.inventory_id, c.ml_user_id");
    foreach ($abiertos as $a) {
        if (microtime(true) > $limite) break;
        $q = ['seller_id' => $a['ml_user_id'], 'inventory_id' => $a['inventory_id'], 'type' => 'INBOUND_RECEPTION',
              'date_from' => gmdate('Y-m-d\TH:i:s\Z', strtotime((string)$a['desde']) - 86400)];
        $res = ml_api((int)$a['cuenta_ml_id'], 'GET', '/stock/fulfillment/operations/search?' . http_build_query($q));
        if ($res['http'] !== 200 || !is_array($res['datos'])) { $r['errores']++; continue; }
        foreach ((array)($res['datos']['results'] ?? []) as $op) {
            $oid = (string)($op['id'] ?? '');
            if ($oid === '' || valor('SELECT 1 FROM full_operaciones WHERE operacion_id = ?', [$oid])) continue;
            $det = (array)($op['detail'] ?? $op['result'] ?? []);
            $disp = max(0, (int)($det['available_quantity'] ?? $op['available_quantity'] ?? 0));
            $nodisp = max(0, (int)($det['not_available_quantity'] ?? $op['not_available_quantity'] ?? 0));
            $inbound = null;
            foreach ((array)($op['external_references'] ?? []) as $ref) if (str_contains((string)($ref['type'] ?? ''), 'inbound')) $inbound = (string)($ref['value'] ?? '');
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $sobra = asignar_recepcion_full((int)$a['cuenta_ml_id'], (string)$a['inventory_id'], $disp, $nodisp, $inbound);
                q('INSERT INTO full_operaciones (operacion_id, cuenta_ml_id, inventory_id, tipo, disponibles, no_disponibles, inbound_ml, fecha, sin_asignar) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$oid, (int)$a['cuenta_ml_id'], (string)$a['inventory_id'], (string)($op['type'] ?? 'INBOUND_RECEPTION'), $disp, $nodisp, $inbound,
                     ml_fecha_local((string)($op['date_created'] ?? '')), $sobra]);
                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                if (!es_duplicado($ex)) { $r['errores']++; error_log('Recepción Full ' . $oid . ': ' . $ex->getMessage()); }
                continue;
            }
            $r['operaciones']++;
            $r['piezas'] += $disp + $nodisp - $sobra;
            $r['sin_asignar'] += $sobra;
        }
    }
    return $r;
}

/** Notificación de operaciones de stock de Full: vuelve a leer esa cuenta (confirmar el nombre del tópico en la app de ML). */
function ml_procesar_operacion_full(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    ml_cuenta_para_procesar($cuenta_id);
    ml_leer_recepciones_full(15.0);
    ml_actualizar_stock_full(15.0, $cuenta_id);
    return 'hecho';
}

registrar_procesador('ml', 'fbm_stock_operations', 'ml_procesar_operacion_full');
