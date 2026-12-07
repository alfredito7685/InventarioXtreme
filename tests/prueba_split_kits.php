<?php
// Pruebas 73 en adelante: división de paquetes (split) y kits virtuales de Mercado Libre (012), con el simulador de ML.
declare(strict_types=1);

/** Carrito de 2 órdenes (A1 y B1) en un solo envío, ya registrado como venta (o anotado en sombra). Regresa [venta_id|null, [a, b]]. */
function carrito_split_prueba(string $modo = 'real'): array
{
    reiniciar_bd();   // cada escenario empieza en limpio (la prueba 74 arma tres)
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => $modo]);
    $a = producto_prueba('A1', 5);
    $b = producto_prueba('B1', 5);
    orden_ml(6001, 'MLM1', 'A1', 1, ['pack' => 8001, 'envio' => 500]);
    orden_ml(6002, 'MLM2', 'B1', 2, ['pack' => 8001, 'envio' => 500]);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    correr_trabajadores();
    $vid = valor("SELECT id FROM ventas WHERE ml_pack_id = 8001");
    return [$vid ? (int)$vid : null, [$a, $b]];
}

/**
 * Lo que hace ML al dividir: pack "splitted", órdenes canceladas con pack_splitted y envío viejo pack_splitted.
 * $nuevas: [order_id => [item, sku, cantidad, envío nuevo]] — órdenes nuevas cuyo envío trae sibling_id (caso b).
 */
function dividir_ml_prueba(array $viejas, int $pack, int $envio_viejo, array $nuevas = []): void
{
    $s = &$GLOBALS['ml_falso'];
    $s['packs'][(string)$pack] = ['status' => 'cancelled', 'status_detail' => 'splitted'];
    foreach ($viejas as $o) {
        $s['ordenes'][$o]['status'] = 'cancelled';
        $s['ordenes'][$o]['cancel_detail'] = ['group' => 'shipment', 'code' => 'pack_splitted', 'description' => 'Pack splitted'];
    }
    $s['envios'][(string)$envio_viejo]['status'] = 'cancelled';
    $s['envios'][(string)$envio_viejo]['substatus'] = 'pack_splitted';
    foreach ($nuevas as $oid => [$item, $sku, $cant, $envio]) {
        orden_ml($oid, $item, $sku, $cant, ['envio' => $envio]);
        $s['envios'][(string)$envio]['sibling_id'] = $envio_viejo;
    }
}

prueba('73 · Split de un carrito de 2 órdenes: la venta no se cancela ni libera stock; queda con 2 envíos, 2 guías y sale cuando salen los dos', function () {
    [$vid, [$a, $b]] = carrito_split_prueba();
    afirmar($vid !== null, 'La venta del carrito existe');
    $folio = (string)valor('SELECT folio FROM ventas WHERE id = ?', [$vid]);

    dividir_ml_prueba([6001, 6002], 8001, 500, [6011 => ['MLM1', 'A1', 1, 501], 6012 => ['MLM2', 'B1', 2, 502]]);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    notificar_ml(1, 'shipments', '/shipments/500');
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas WHERE id = ?', [$vid]);
    igual('pendiente_surtir', $v['estado'], 'No se canceló');
    afirmar($v['ml_split_desde'] !== null, 'Quedó en división');
    igual([1, 2], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'No se liberó lo apartado');
    igual(0, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo LIKE '%cancel%'"), 'Sin aviso de cancelación');
    igual(1, (int)valor("SELECT COUNT(*) FROM bitacora WHERE detalle LIKE '%dividió el paquete en dos envíos%'"), 'Bitácora: ML dividió el paquete (una vez)');

    notificar_ml(1, 'orders_v2', '/orders/6011');
    notificar_ml(1, 'orders_v2', '/orders/6012');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Sigue siendo una sola venta');
    $v = fila('SELECT * FROM ventas WHERE id = ?', [$vid]);
    igual([$folio, null], [$v['folio'], $v['ml_split_desde']], 'Mismo folio y ya no está en división');
    igual(['500' => 'cancelled', '501' => 'ready_to_ship', '502' => 'ready_to_ship'],
        array_column(filas('SELECT ml_shipment_id, estado FROM ventas_envios_ml WHERE venta_id = ? ORDER BY ml_shipment_id', [$vid]), 'estado', 'ml_shipment_id'), 'Envío viejo dividido y 2 nuevos');
    igual(['500', '501', '502'], array_map('strval', array_column(filas('SELECT ml_shipment_id FROM ventas_envios_ml WHERE venta_id = ? ORDER BY ml_shipment_id', [$vid]), 'ml_shipment_id')), 'Relación venta ↔ envíos');
    igual(4, (int)valor('SELECT COUNT(*) FROM venta_ordenes_ml WHERE venta_id = ?', [$vid]), 'Órdenes viejas y nuevas en la venta');
    igual(2, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$vid]), 'Los renglones no cambian');
    igual([1, 2], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Lo apartado no cambia');
    igual([$vid => 2], conteo_envios_ml([$vid]), 'Pedidos: "2 envíos"');

    // Imprimir guías: las dos.
    $guias = ventas_con_guia(['solo_nuevas' => true]);
    igual(['501', '502'], array_map(fn($g) => (string)$g['ml_shipment_id'], $guias), 'Dos guías por imprimir');
    $r = ml_descargar_guias($guias, 'pdf');
    igual('501,502', llamadas_ml('GET', '/shipment_labels')[0]['query']['shipment_ids'] ?? null, 'Se piden las dos guías juntas');
    marcar_guias_impresas($r['impresas'], como('admin'), $r['envios']);
    igual([], ventas_con_guia(['solo_nuevas' => true]), 'Ya no quedan nuevas');

    // Sale cuando salen los dos envíos.
    escanear_todo($vid);
    confirmar_salida_venta($vid, como('admin'));
    marcar_empacada($vid, como('admin'));
    $GLOBALS['ml_falso']['envios']['501'] += ['tracking_number' => 'TRK501'];
    $GLOBALS['ml_falso']['envios']['501']['status'] = 'shipped';
    notificar_ml(1, 'shipments', '/shipments/501');
    correr_trabajadores();
    igual('empacada', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'Con un envío fuera sigue empacada');
    igual(0, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'salio_sin_proceso'"), 'Sin aviso falso de salida');
    $GLOBALS['ml_falso']['envios']['502']['status'] = 'shipped';
    notificar_ml(1, 'shipments', '/shipments/502');
    correr_trabajadores();
    igual('despachada', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'Despachada cuando salieron los dos');
});

prueba('74 · Split: el reproceso no duplica; órdenes que conservan su id (caso a) también se ligan; 24 h sin envíos nuevos avisa sin cancelar', function () {
    [$vid] = carrito_split_prueba();
    dividir_ml_prueba([6001, 6002], 8001, 500, [6011 => ['MLM1', 'A1', 1, 501], 6012 => ['MLM2', 'B1', 2, 502]]);
    foreach (['6001', '6002', '6011', '6012', '6011'] as $o) notificar_ml(1, 'orders_v2', "/orders/$o");
    foreach (['500', '501', '502', '501'] as $e) notificar_ml(1, 'shipments', "/shipments/$e");
    correr_trabajadores();
    foreach (['6011', '6012'] as $o) notificar_ml(1, 'orders_v2', "/orders/$o");
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una venta');
    igual(3, (int)valor('SELECT COUNT(*) FROM ventas_envios_ml WHERE venta_id = ?', [$vid]), 'Sin envíos repetidos');
    igual(1, (int)valor("SELECT COUNT(*) FROM bitacora WHERE detalle LIKE '%dividió el paquete%'"), 'La división se anota una vez');
    igual(2, (int)valor("SELECT COUNT(*) FROM bitacora WHERE detalle LIKE '%se ligó a la venta%' OR detalle LIKE '%Se ligó a la venta%'"), 'Cada envío nuevo se anota una vez');
    // La reconciliación no vuelve a encolar las órdenes del split.
    $c = fila('SELECT * FROM cuentas_ml WHERE id = 1');
    afirmar(!ml_orden_pendiente_de_procesar($c, $GLOBALS['ml_falso']['ordenes'][6001]), 'La orden cancelada por split ya está atendida');

    // Caso a: la orden conserva su order_id y llega pagada con otro envío, sin aviso previo del split.
    [$vid] = carrito_split_prueba();
    $s = &$GLOBALS['ml_falso'];
    $s['envios']['500']['status'] = 'cancelled';
    $s['envios']['500']['substatus'] = 'pack_splitted';
    foreach ([6001 => 511, 6002 => 512] as $o => $envio) {
        $s['ordenes'][$o]['pack_id'] = null;
        $s['ordenes'][$o]['shipping']['id'] = $envio;
        $s['envios'][(string)$envio] = ['id' => $envio, 'order_id' => $o, 'status' => 'ready_to_ship', 'substatus' => 'ready_to_print', 'logistic_type' => 'cross_docking'];
    }
    unset($s);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    notificar_ml(1, 'orders_v2', '/orders/6002');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Caso a: una sola venta');
    igual(2, ml_envios_vigentes($vid), 'Caso a: con sus 2 envíos');

    // En división por más de 24 horas: aviso, sin cancelar.
    [$vid] = carrito_split_prueba();
    dividir_ml_prueba([6001, 6002], 8001, 500);
    notificar_ml(1, 'orders_v2', '/orders/6002');
    correr_trabajadores();
    igual(0, ml_revisar_divisiones(), 'Antes de 24 h no avisa');
    q('UPDATE ventas SET ml_split_desde = NOW() - INTERVAL 25 HOUR WHERE id = ?', [$vid]);
    igual(1, ml_revisar_divisiones(), 'Después de 24 h avisa');
    igual(0, ml_revisar_divisiones(), 'Una sola vez');
    igual('pendiente_surtir', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'No se cancela sola');
    igual(1, (int)valor("SELECT urgente FROM avisos_integracion WHERE tipo = 'split_sin_envios' AND venta_id = ?", [$vid]), 'Aviso urgente para revisarla');
});

prueba('75 · Una cancelación real del carrito (sin pack_splitted) sigue cancelando y liberando como antes', function () {
    [$vid, [$a, $b]] = carrito_split_prueba();
    foreach ([6001, 6002] as $o) {
        $GLOBALS['ml_falso']['ordenes'][$o]['status'] = 'cancelled';
        $GLOBALS['ml_falso']['ordenes'][$o]['cancel_detail'] = ['group' => 'buyer', 'code' => 'buyer_cancel_express'];
    }
    notificar_ml(1, 'orders_v2', '/orders/6001');
    correr_trabajadores();
    igual('cancelada', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'Cancelada');
    igual(null, valor('SELECT ml_split_desde FROM ventas WHERE id = ?', [$vid]), 'Sin división');
    igual([0, 0], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Lo apartado se liberó');
});

prueba('76 · Split en modo sombra: solo se anota, sin tocar ventas ni avisar una cancelación', function () {
    [$vid] = carrito_split_prueba('sombra');
    igual(null, $vid, 'En sombra no se crea venta');
    igual('paid', valor("SELECT estado_externo FROM ml_sombra WHERE numero_venta = '8001'"), 'Anotada');
    dividir_ml_prueba([6001, 6002], 8001, 500, [6011 => ['MLM1', 'A1', 1, 501]]);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    notificar_ml(1, 'orders_v2', '/orders/6011');
    notificar_ml(1, 'shipments', '/shipments/501');
    correr_trabajadores();
    igual('pack_splitted', valor("SELECT estado_externo FROM ml_sombra WHERE numero_venta = '8001'"), 'Se anota la división');
    igual(0, (int)valor('SELECT COUNT(*) FROM ventas'), 'Sin ventas');
    igual(0, (int)valor('SELECT COUNT(*) FROM ventas_envios_ml'), 'Sin envíos ligados');
    igual(0, (int)valor('SELECT COUNT(*) FROM avisos_integracion'), 'Sin avisos');
    $c = fila('SELECT * FROM cuentas_ml WHERE id = 1');
    afirmar(!ml_orden_pendiente_de_procesar($c, $GLOBALS['ml_falso']['ordenes'][6001]), 'La reconciliación no la vuelve a encolar');
});

/* ---------- Kits virtuales ---------- */

/** Kit de 2 componentes (A1 ×1 y B1 ×2) vendido sin pack: una orden por componente, mismo envío. */
function kit_prueba(bool $con_bundle = true, array $extra = []): array
{
    reiniciar_bd();
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    $b = producto_prueba('B1', 5);
    orden_ml(7001, 'MLM1', 'A1', 1, ['envio' => 600, 'sale_fee' => 30.0, 'pack' => $extra['pack'] ?? null]);
    orden_ml(7002, 'MLM2', 'B1', 2, ['envio' => 600, 'sale_fee' => 20.0, 'pack' => $extra['pack'] ?? null]);
    foreach ([7001, 7002] as $o) $GLOBALS['ml_falso']['ordenes'][$o]['order_items'][0]['bundle'] = ['id' => 'BND77'];   // indicio de kit (CONFIRMAR)
    if ($con_bundle) {
        $resp = ['id' => 'BND77', 'title' => 'Kit pistola + diábolos', 'orders' => [['id' => 7001], ['id' => 7002]]];
        $GLOBALS['ml_falso']['bundles'] = ['7001' => $resp, '7002' => $resp];
    }
    return [$a, $b];
}

prueba('77 · Kit virtual de 2 componentes sin pack: una sola venta con 2 renglones, título del kit y la segunda notificación no crea otra', function () {
    [$a, $b] = kit_prueba();
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    notificar_ml(1, 'orders_v2', '/orders/7002');
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una sola venta');
    $v = fila('SELECT * FROM ventas');
    igual(['BND77', 'Kit pistola + diábolos'], [$v['numero_venta'], $v['ml_kit_titulo']], 'Número del bundle y título del kit');
    igual(2, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Dos renglones');
    igual(['7001', '7002'], array_map('strval', array_column(filas('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ? ORDER BY ml_order_id', [$v['id']]), 'ml_order_id')), 'Las dos órdenes');
    igual([1, 2], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Aparta la suma, como un carrito');
    igual(70.0, (float)$v['comision_ml'], 'Comisión sumada por orden (30 + 20×2)');
    igual(0, (int)valor('SELECT COUNT(*) FROM avisos_integracion'), 'Sin avisos');

    // Sin id de bundle: número "B" + el menor order_id.
    igual('B7001', ml_numero_kit(['id' => null, 'ordenes' => ['7002', '7001'], 'titulo' => null]), 'Número estable sin id de bundle');
});

prueba('78 · Kit dentro de un pack: igual que hoy (carrito), sin consultar el bundle', function () {
    kit_prueba(true, ['pack' => 9100]);
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una venta');
    igual(['9100', null], [(string)valor('SELECT numero_venta FROM ventas'), valor('SELECT ml_kit_titulo FROM ventas')], 'Con el número de carrito, sin tratarla como kit');
    igual(0, count(llamadas_ml('GET', '/orders/7001/bundle')), 'No consulta el bundle');
});

prueba('79 · Kit: si se cancelan todas sus órdenes se cancela la venta; si solo una, aviso de cancelación parcial', function () {
    [$a, $b] = kit_prueba();
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    $vid = (int)valor('SELECT id FROM ventas');
    $GLOBALS['ml_falso']['ordenes'][7002]['status'] = 'cancelled';
    notificar_ml(1, 'orders_v2', '/orders/7002');
    correr_trabajadores();
    igual('pendiente_surtir', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'Una sola cancelada: la venta sigue');
    $av = (string)valor("SELECT mensaje FROM avisos_integracion WHERE tipo = 'pack_cancelado_parcial' AND venta_id = ?", [$vid]);
    afirmar(str_contains($av, 'kit BND77') && str_contains($av, '1 de 2'), "Aviso de cancelación parcial del kit ($av)");
    $GLOBALS['ml_falso']['ordenes'][7001]['status'] = 'cancelled';
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    igual('cancelada', valor('SELECT estado FROM ventas WHERE id = ?', [$vid]), 'Todas canceladas: se cancela');
    igual([0, 0], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Libera lo apartado');
});

prueba('80 · Kit con el bundle caído: la venta se crea con la orden que llegó y un aviso; la siguiente orden del kit se une a ella', function () {
    [$a, $b] = kit_prueba(false);
    notificar_ml(1, 'orders_v2', '/orders/7001');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'No se pierde la venta');
    $v = fila('SELECT * FROM ventas');
    igual(1, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Con el renglón que llegó');
    afirmar($v['ml_kit_titulo'] !== null, 'Marcada como kit');
    $av = (string)valor("SELECT mensaje FROM avisos_integracion WHERE tipo = 'kit_sin_bundle'");
    afirmar(str_starts_with($av, 'Venta de kit: revisar que no falten componentes'), "Aviso ($av)");

    notificar_ml(1, 'orders_v2', '/orders/7002');
    notificar_ml(1, 'orders_v2', '/orders/7002', 'repetida');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'La segunda orden se une (por el envío), no crea otra venta');
    igual(2, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Ya con los 2 renglones');
    igual([1, 2], [(int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Aparta lo de las dos, una sola vez');
    igual(2, (int)valor('SELECT requeridas FROM venta_avance WHERE venta_id = ? AND producto_id = ?', [$v['id'], $b]), 'El avance de bodega incluye el componente nuevo');
    igual(70.0, (float)valor('SELECT comision_ml FROM ventas WHERE id = ?', [$v['id']]), 'Comisión de las dos órdenes');

    // Si el bundle vuelve después, tampoco se duplica nada.
    $resp = ['id' => 'BND77', 'title' => 'Kit pistola + diábolos', 'orders' => [7001, 7002]];
    $GLOBALS['ml_falso']['bundles'] = ['7001' => $resp, '7002' => $resp];
    notificar_ml(1, 'orders_v2', '/orders/7001', 'otra');
    correr_trabajadores();
    igual([1, 2, 1, 2], [(int)valor('SELECT COUNT(*) FROM ventas'), (int)valor('SELECT COUNT(*) FROM venta_partidas'), (int)stock_de($a)['reservado'], (int)stock_de($b)['reservado']], 'Sin duplicados');
    igual('Kit pistola + diábolos', valor('SELECT ml_kit_titulo FROM ventas'), 'Toma el título del kit');
});
