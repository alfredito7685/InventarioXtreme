<?php
// Pruebas 15 a 28 de la sección 8, con los simuladores de Mercado Libre y WooCommerce (nunca contra cuentas reales).
declare(strict_types=1);

/** Publicación en el simulador de ML y una orden pagada con un renglón. */
function orden_ml(int $id, string $item, ?string $sku, int $cantidad, array $extra = []): void
{
    if (!isset($GLOBALS['ml_falso']['items'][$item])) {
        ml_falso_item($item, ['seller_sku' => $sku, 'shipping' => ['logistic_type' => $extra['logistica'] ?? 'cross_docking']]);
    }
    $envio = $extra['envio'] ?? (900000 + $id);
    $GLOBALS['ml_falso']['envios'][(string)$envio] = ['id' => $envio, 'order_id' => $id, 'status' => 'ready_to_ship', 'substatus' => $extra['substatus'] ?? 'ready_to_print',
        'logistic_type' => $extra['logistica'] ?? 'cross_docking'];
    ml_falso_orden($id, ['status' => $extra['status'] ?? 'paid', 'pack_id' => $extra['pack'] ?? null, 'shipping' => ['id' => $envio],
        'order_items' => [['item' => ['id' => $item, 'variation_id' => null, 'seller_sku' => $sku, 'title' => "Publicación $item"], 'quantity' => $cantidad, 'unit_price' => 150.0]
                          + (isset($extra['sale_fee']) ? ['sale_fee' => $extra['sale_fee']] : [])]]);
}

/** Notificación de ML como la guarda ml_notificaciones.php. */
function notificar_ml(int $cuenta, string $tema, string $recurso, ?string $enviada = null): ?int
{
    return guardar_evento('ml', $cuenta, null, $tema, $recurso, json_encode(['resource' => $recurso, 'topic' => $tema]), $enviada ?? (string)microtime(true));
}

function llamadas_ml(string $metodo, string $ruta): array
{
    return array_values(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['metodo'] === $metodo && $l['ruta'] === $ruta));
}

prueba('15 · La misma notificación de ML recibida 5 veces crea una sola venta', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    orden_ml(2001, 'MLM1', 'A1', 2);
    for ($i = 0; $i < 5; $i++) notificar_ml(1, 'orders_v2', '/orders/2001', $i < 3 ? 'misma' : "otra-$i");
    igual(3, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE tema = 'orders_v2'"), 'Las repetidas exactas no se guardan dos veces');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM ventas WHERE origen = 'api_ml'"), 'Una sola venta');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta una sola vez');
});

prueba('16 · Un carrito (pack) con 3 órdenes crea una sola venta con todas sus partidas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $ids = [producto_prueba('A1', 5), producto_prueba('B1', 5), producto_prueba('C1', 5)];
    foreach ([['A1', 'MLM1'], ['B1', 'MLM2'], ['C1', 'MLM3']] as $i => [$sku, $item]) orden_ml(3001 + $i, $item, $sku, 1, ['pack' => 7777, 'envio' => 99]);
    notificar_ml(1, 'orders_v2', '/orders/3001');
    notificar_ml(1, 'orders_v2', '/orders/3003');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una venta');
    $v = fila('SELECT * FROM ventas');
    igual('7777', (string)$v['ml_pack_id'], 'Con el número de carrito');
    igual(3, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Con las 3 partidas');
    foreach ($ids as $pid) igual(1, (int)stock_de($pid)['reservado'], 'Aparta cada producto');
});

prueba('17 · Cancelada en ML antes de surtir libera; después de surtir regresa el stock y avisa urgente', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    orden_ml(4001, 'MLM1', 'A1', 1);
    orden_ml(4002, 'MLM1', 'A1', 2);
    notificar_ml(1, 'orders_v2', '/orders/4001');
    notificar_ml(1, 'orders_v2', '/orders/4002');
    correr_trabajadores();
    igual(3, (int)stock_de($a)['reservado'], 'Las dos apartan');
    $v2 = (int)valor("SELECT id FROM ventas WHERE numero_venta = '4002'");
    escanear_todo($v2);
    confirmar_salida_venta($v2, como('admin'));
    igual(3, (int)stock_de($a)['stock'], 'Salieron 2');

    $GLOBALS['ml_falso']['ordenes'][4001]['status'] = 'cancelled';
    $GLOBALS['ml_falso']['ordenes'][4002]['status'] = 'cancelled';
    notificar_ml(1, 'orders_v2', '/orders/4001');
    notificar_ml(1, 'orders_v2', '/orders/4002');
    correr_trabajadores();
    igual(['stock' => 5, 'reservado' => 0], array_map('intval', stock_de($a)), 'Libera lo apartado y regresa lo surtido');
    igual(2, (int)valor("SELECT COUNT(*) FROM ventas WHERE estado = 'cancelada'"), 'Las dos canceladas');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'cancelada_armada' AND urgente = 1 AND venta_id = ?", [$v2]), 'Aviso urgente: detener el paquete');
});

prueba('18 · Una orden con un SKU sin ligar crea la venta con requiere_revision y no se pierde', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    orden_ml(5001, 'MLM9', 'NO-EXISTE', 1);
    notificar_ml(1, 'orders_v2', '/orders/5001');
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    afirmar($v !== null, 'La venta existe');
    igual(1, (int)$v['requiere_revision'], 'Requiere revisión');
    igual(null, valor('SELECT producto_id FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Renglón sin producto');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'venta_sin_ligar'"), 'Con aviso');
    falla(fn() => confirmar_salida_venta((int)$v['id'], como('admin')), 'No se puede surtir sin decir qué producto es', 'renglones sin producto');
});

prueba('19 · Dos procesos renuevan el token al mismo tiempo: solo uno lo renueva y los dos usan el nuevo', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q('UPDATE cuentas_ml SET token_expira = NOW() - INTERVAL 1 HOUR WHERE id = 1');
    $t = (string)(microtime(true) + 1.0);
    $r = en_paralelo([['token', 1, $t], ['token', 1, $t]]);
    $partes = array_map(fn($x) => explode('|', $x, 2), $r);
    igual(1, (int)$partes[0][0] + (int)$partes[1][0], 'Renovaciones pedidas a ML (' . implode(' / ', $r) . ')');
    igual($partes[0][1] ?? null, $partes[1][1] ?? null, 'Los dos usan el mismo token');
    igual('conectada', valor('SELECT estado_conexion FROM cuentas_ml WHERE id = 1'), 'La cuenta sigue conectada');
});

prueba('20 · Un 429 de ML provoca reintento con espera sin perder el envío', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLM1', ['seller_sku' => 'A1', 'available_quantity' => 0]);
    $pub = publicacion_ligada('ml', 1, 'MLM1', '', $a);
    encolar_stock([$a], true);
    ml_falso_fallar('PUT', '/items/MLM1', 429, 2);
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['items']['MLM1']['available_quantity'], 'ML tiene el valor correcto');
    igual(3, count(llamadas_ml('PUT', '/items/MLM1')), 'Dos 429 y el bueno');
    igual(['ultimo_enviado' => 5, 'error' => null], ['ultimo_enviado' => (int)valor('SELECT ultimo_enviado FROM publicaciones WHERE id = ?', [$pub]), 'error' => valor('SELECT error FROM publicaciones WHERE id = ?', [$pub])], 'Publicación al día');
});

prueba('21 · 30 movimientos del mismo producto en un minuto producen un solo envío con el valor final', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 0);
    ml_falso_item('MLM1', ['seller_sku' => 'A1']);
    publicacion_ligada('ml', 1, 'MLM1', '', $a);
    for ($i = 0; $i < 30; $i++) registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 1]], 1);
    igual(1, (int)valor('SELECT COUNT(*) FROM cola_stock'), 'Un solo renglón en la cola');
    $GLOBALS['ml_falso']['llamadas'] = [];
    correr_trabajadores();
    $puts = llamadas_ml('PUT', '/items/MLM1');
    igual(1, count($puts), 'Un solo envío');
    igual(30, (int)json_decode((string)$puts[0]['cuerpo'], true)['available_quantity'], 'Con el valor final');
});

prueba('22 · Un kit publicado se actualiza cuando se mueve cualquiera de sus piezas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('PA', 10);
    $b = producto_prueba('PB', 4);
    $kit = producto_prueba('KIT', 0, ['piezas' => [$a => 1, $b => 2]]);
    ml_falso_item('MLK', ['seller_sku' => 'KIT']);
    publicacion_ligada('ml', 1, 'MLK', '', $kit);
    encolar_stock([$kit], true);
    correr_trabajadores();
    igual(2, (int)$GLOBALS['ml_falso']['items']['MLK']['available_quantity'], 'Kit: min(10/1, 4/2)');
    registrar_movimientos([['producto_id' => $b, 'tipo' => 'danado', 'cantidad' => 2, 'motivo' => 'Golpeado']], 1);
    correr_trabajadores();
    igual(1, (int)$GLOBALS['ml_falso']['items']['MLK']['available_quantity'], 'Bajó al moverse una pieza');
});

prueba('23 · Un webhook de Woo con firma inválida se rechaza (401) y no crea nada; uno válido crea la venta', function () {
    simuladores_limpios();
    $tienda = tienda_woo_prueba('secreto-bueno');
    $a = producto_prueba('A1', 5);
    $pedido = ['id' => 601, 'number' => '601', 'status' => 'processing', 'date_created_gmt' => gmdate('Y-m-d\TH:i:s'),
               'line_items' => [['product_id' => 88, 'variation_id' => 0, 'sku' => 'A1', 'quantity' => 2, 'total' => '300.00', 'total_tax' => '48.00']]];
    woo_falso_pedido(601, $pedido);
    [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, 'secreto-malo');
    igual(401, woo_recibir_webhook($tienda, $cuerpo, $enc)[0], 'Firma mala: 401');
    igual(0, (int)valor('SELECT COUNT(*) FROM eventos_entrantes'), 'No guarda el evento');
    igual(1, (int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'integracion' AND detalle LIKE '%firma inválida%'"), 'Queda en la bitácora');
    igual([200, null], [woo_recibir_webhook($tienda, 'webhook_id=5', [])[0], null], 'El ping sin firma responde 200');

    [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, 'secreto-bueno', 'entrega-1');
    igual(200, woo_recibir_webhook($tienda, $cuerpo, $enc)[0], 'Firma buena: 200');
    woo_recibir_webhook($tienda, $cuerpo, $enc);   // Woo reintenta la misma entrega
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    afirmar($v !== null && $v['origen'] === 'woo', 'Crea la venta de la tienda');
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una sola');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta');
    igual(174.0, (float)valor('SELECT precio_unitario FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Precio con impuesto por pieza');

    $GLOBALS['woo_falso']['pedidos'][601]['status'] = 'cancelled';
    [$cuerpo, $enc] = woo_falso_webhook('order.updated', $GLOBALS['woo_falso']['pedidos'][601], 'secreto-bueno', 'entrega-2');
    woo_recibir_webhook($tienda, $cuerpo, $enc);
    correr_trabajadores();
    igual('cancelada', valor('SELECT estado FROM ventas WHERE id = ?', [$v['id']]), 'Cancelado en Woo: venta cancelada');
    igual(0, (int)stock_de($a)['reservado'], 'Libera lo apartado');
});

prueba('24 · Una publicación Full nunca recibe stock y su venta no toca la bodega', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLF', ['seller_sku' => 'A1', 'shipping' => ['logistic_type' => 'fulfillment'], 'inventory_id' => 'INV1']);
    $pub = publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    igual(0, (int)valor('SELECT sincroniza FROM publicaciones WHERE id = ?', [$pub]), 'Full no sincroniza');
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 3]], 1);
    encolar_stock([$a], true);
    correr_trabajadores();
    igual([], llamadas_ml('PUT', '/items/MLF'), 'Nunca se manda stock a Full');
    orden_ml(6001, 'MLF', 'A1', 2, ['logistica' => 'fulfillment']);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    igual([1, 'despachada'], [(int)$v['es_full'], $v['estado']], 'Venta Full despachada desde que entra');
    igual(['stock' => 8, 'reservado' => 0], array_map('intval', stock_de($a)), 'La bodega no se toca');
});

prueba('25 · La reconciliación crea la venta de una orden perdida y corrige el stock publicado', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 7);
    orden_ml(7001, 'MLM1', 'A1', 1);   // pagada, pero la notificación nunca llegó
    $r = ml_reconciliar_ordenes(20);
    igual(1, $r['encoladas'], 'La encuentra');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM ventas WHERE numero_venta = '7001'"), 'Crea la venta');

    $GLOBALS['ml_falso']['items']['MLM1']['available_quantity'] = 3;   // alguien lo cambió a mano en ML
    publicacion_ligada('ml', 1, 'MLM1', '', $a);
    q('DELETE FROM cola_stock');
    $s = ml_reconciliar_stock(20);
    igual(1, $s['diferentes'], 'Detecta la diferencia');
    correr_trabajadores();
    igual(6, (int)$GLOBALS['ml_falso']['items']['MLM1']['available_quantity'], 'Corrige: 7 − 1 apartada');
});

prueba('26 · Un envío a Full en preparación aparta y baja lo publicado; al salir descuenta una vez y queda en tránsito', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    $tienda = tienda_woo_prueba();
    $a = producto_prueba('A1', 10);
    ml_falso_item('MLF', ['seller_sku' => 'A1', 'shipping' => ['logistic_type' => 'fulfillment'], 'inventory_id' => 'INV1']);
    ml_falso_item('MLN', ['seller_sku' => 'A1']);
    ml_falso_item('MLKV2', ['seller_sku' => 'NO-EXISTE', 'tags' => ['kit_virtual']]);
    woo_falso_producto(500, ['sku' => 'A1']);
    publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    publicacion_ligada('ml', 2, 'MLN', '', $a);
    publicacion_ligada('woo', $tienda, '500', '', $a);
    $admin = como('admin');
    $envio = crear_envio_full(1, $admin);
    guardar_envio_full($envio, [$a => 4], [], $admin);
    preparar_envio_full($envio, $admin);
    igual(4, (int)stock_de($a)['reservado'], 'Aparta 4');
    correr_trabajadores();
    igual(6, (int)$GLOBALS['ml_falso']['items']['MLN']['available_quantity'], 'La otra cuenta publica 6');
    igual(6, (int)$GLOBALS['woo_falso']['productos'][500]['stock_quantity'], 'La tienda publica 6');
    for ($i = 0; $i < 4; $i++) escanear_envio_full($envio, 'A1');
    confirmar_salida_full($envio, $admin);
    igual(['stock' => 6, 'reservado' => 0], array_map('intval', stock_de($a)), 'Descuenta la bodega y libera');
    igual(1, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'envio_full' AND envio_full_id = ?", [$envio]), 'Un solo movimiento');
    igual(4, en_transito_full([$a])[$a] ?? 0, 'En tránsito');
    falla(fn() => confirmar_salida_full($envio, $admin), 'No se confirma dos veces');
    [$codigo, $texto] = verificar_existencias();
    igual(0, $codigo, "verificar_existencias.php:\n$texto");
});

prueba('27 · Una recepción de ML menor a lo enviado deja el envío con diferencias y alerta, después del plazo', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    $admin = como('admin');
    $envio = crear_envio_full(1, $admin);
    guardar_envio_full($envio, [$a => 4], [], $admin);
    preparar_envio_full($envio, $admin);
    for ($i = 0; $i < 4; $i++) escanear_envio_full($envio, 'A1');
    confirmar_salida_full($envio, $admin);
    igual(0, asignar_recepcion_full(1, 'INV1', 3, 0, null), 'Las 3 recibidas caben en el envío');
    igual('recibido_parcial', valor('SELECT estado FROM envios_full WHERE id = ?', [$envio]), 'Recibido en parte');
    igual(0, revisar_diferencias_full(), 'Antes del plazo no hay diferencia');
    q('UPDATE envios_full SET enviado = NOW() - INTERVAL 20 DAY WHERE id = ?', [$envio]);
    igual(1, revisar_diferencias_full(), 'Después del plazo sí');
    igual('con_diferencias', valor('SELECT estado FROM envios_full WHERE id = ?', [$envio]), 'Con diferencias');
    igual(1, (int)valor("SELECT COUNT(*) FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE r.tipo = 'full_diferencia_recepcion' AND a.producto_id = ? AND a.estado = 'abierta'", [$a]), 'Alerta abierta');
    igual(1, en_transito_full([$a])[$a] ?? 0, 'Falta 1 en tránsito');
});

prueba('28 · Full con 5 días de cobertura y 10 de reabasto alerta; el sugerido no pasa del disponible en bodega', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 12);
    $pub = publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    q("INSERT INTO stock_full (publicacion_id, cuenta_ml_id, producto_id, inventory_id, disponible, actualizado) VALUES (?, 1, ?, 'INV1', 5, NOW())", [$pub, $a]);
    // 7 piezas vendidas en Full en la última semana = 1 por día → le alcanza para 5 días.
    registrar_venta_externa(['origen' => 'api_ml', 'canal_id' => canal_ml_id(), 'cuenta_ml_id' => 1, 'tienda_woo_id' => null, 'numero_venta' => 'F-1',
                             'fecha_venta' => date('Y-m-d', strtotime('-2 days')), 'es_full' => true],
        [['producto_id' => $a, 'publicacion_id' => $pub, 'sku_externo' => 'A1', 'cantidad' => 7, 'precio_unitario' => 100.0]]);
    $c = cobertura_full(1)[0];
    igual(5, (int)round((float)$c['dias']), 'Cobertura de 5 días');
    afirmar(in_array('cobertura', $c['alertas'], true), 'Con alerta de cobertura');
    igual(25, (int)$c['falta'], 'Faltan 1 × 30 − 5');
    evaluar_alertas_full();
    igual(1, (int)valor("SELECT COUNT(*) FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE r.tipo = 'full_cobertura_baja' AND a.producto_id = ? AND a.estado = 'abierta'", [$a]), 'Alerta full_cobertura_baja');
    $s = armar_sugerido_full(1);
    igual(12, $s['cantidades'][$a] ?? 0, 'Sugerido: 25 que faltan, con tope en las 12 de bodega');
});

/* ---------- Fase A: Mercado Libre al día con la documentación vigente (009) ---------- */

prueba('47 · El modo de stock sale de las etiquetas de la cuenta en ML', function () {
    igual('items', ml_modo_stock_de(['tags' => ['normal', 'mshops']]), 'Sin etiquetas especiales: por publicación');
    igual('user_products', ml_modo_stock_de(['tags' => ['user_product_seller']]), 'user_product_seller: User Products');
    igual('multiorigen', ml_modo_stock_de(['tags' => ['user_product_seller', 'multiwarehouse']]), 'multiwarehouse: multiorigen');
    igual('multiorigen', ml_modo_stock_de(['tags' => ['warehouse_management']]), 'warehouse_management: multiorigen');
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $GLOBALS['ml_falso']['tags'] = ['user_product_seller'];
    igual('user_products', ml_detectar_modo(1), 'Volver a detectar lee /users/me');
    igual('user_product_seller', (string)valor('SELECT tags_ml FROM cuentas_ml WHERE id = 1'), 'Guarda las etiquetas');
});

prueba('48 · Multiorigen: un solo envío por User Product a seller_warehouse, con el menor valor y reintento ante 409', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET modo_stock = 'multiorigen' WHERE id = 1");
    $a = producto_prueba('A1', 7);
    $p1 = publicacion_ligada('ml', 1, 'MLM10', '', $a, ['up' => 'UP1']);
    $p2 = publicacion_ligada('ml', 1, 'MLM11', '', $a, ['up' => 'UP1']);
    q('UPDATE publicaciones SET colchon = 2 WHERE id = ?', [$p2]);
    igual(5, disponible_para(fila('SELECT * FROM publicaciones WHERE id = ?', [$p1])), 'Las del mismo UP reciben el menor (7 − colchón 2)');

    encolar_stock([$a], true);
    correr_trabajadores();
    afirmar(str_contains((string)valor('SELECT error FROM publicaciones WHERE id = ?', [$p1]), 'depósito'), 'Sin depósito elegido no manda y lo dice');
    igual(0, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/seller_warehouse')), 'Ninguna llamada sin depósito');

    q("UPDATE cuentas_ml SET ml_store_id = 'S1', ml_network_node_id = 'N1', ml_deposito = 'Bodega' WHERE id = 1");
    ml_falso_fallar('PUT', '/user-products/UP1/stock/type/seller_warehouse', 409, 1);
    reenviar_stock_cuenta_ml(1);
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['stock_up']['UP1'], 'ML tiene 5 en el depósito de la bodega');
    igual(2, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/seller_warehouse')), 'Un 409 y el bueno: una sola vez por UP, no una por publicación');
    igual(0, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/selling_address')), 'Nunca usa selling_address (solo AR y CL)');
    igual([null, null], [valor('SELECT error FROM publicaciones WHERE id = ?', [$p1]), valor('SELECT error FROM publicaciones WHERE id = ?', [$p2])], 'Las dos al día');

    $GLOBALS['ml_falso']['stock_up']['UP1'] = 9;   // alguien lo cambió a mano
    q('UPDATE publicaciones SET revisado = NULL');
    q('DELETE FROM cola_stock');
    $r = ml_reconciliar_stock(20);
    igual(1, $r['diferentes'], 'La reconciliación lee seller_warehouse (no suma lo que está en Full)');
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['stock_up']['UP1'], 'Y lo corrige');
});

prueba('49 · User Products sin multiorigen: una sola llamada a PUT /items por User Product', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET modo_stock = 'user_products' WHERE id = 1");
    $a = producto_prueba('A1', 6);
    ml_falso_item('MLM20', ['seller_sku' => 'A1', 'user_product_id' => 'UP2']);
    ml_falso_item('MLM21', ['seller_sku' => 'A1', 'user_product_id' => 'UP2']);
    publicacion_ligada('ml', 1, 'MLM20', '', $a, ['up' => 'UP2']);
    $p = publicacion_ligada('ml', 1, 'MLM21', '', $a, ['up' => 'UP2']);
    q('UPDATE publicaciones SET tope = 4 WHERE id = ?', [$p]);
    encolar_stock([$a], true);
    $GLOBALS['ml_falso']['llamadas'] = [];
    correr_trabajadores();
    $puts = array_merge(llamadas_ml('PUT', '/items/MLM20'), llamadas_ml('PUT', '/items/MLM21'));
    igual(1, count($puts), 'Una sola llamada (ML copia el stock a las demás del mismo UP)');
    igual(4, (int)json_decode((string)$puts[0]['cuerpo'], true)['available_quantity'], 'Con el tope más estricto del grupo');
});

prueba('50 · /shipments lleva x-format-new y la fecha límite sale de /sla (expected_date)', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 5);
    orden_ml(8001, 'MLM1', 'A1', 1, ['envio' => 555001]);
    $GLOBALS['ml_falso']['sla']['555001'] = '2026-12-08T20:00:00.000-00:00';
    notificar_ml(1, 'orders_v2', '/orders/8001');
    correr_trabajadores();
    $esperada = (new DateTimeImmutable('2026-12-08T20:00:00Z'))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    igual($esperada, (string)valor("SELECT fecha_limite_despacho FROM ventas WHERE numero_venta = '8001'"), 'Fecha límite = expected_date en hora local');
    $envios = array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => str_starts_with($l['ruta'], '/shipments'));
    afirmar(count($envios) >= 2, 'Consultó el envío y su SLA');
    foreach ($envios as $l) afirmar(in_array('x-format-new: true', $l['enc'], true), 'Toda llamada a /shipments lleva x-format-new: true (' . $l['ruta'] . ')');
    igual('cross_docking', (string)valor("SELECT logistica FROM ventas WHERE numero_venta = '8001'"), 'Lee la logística del envío');
});

prueba('51 · Un kit virtual de ML se importa sin sincronizar y nunca recibe stock', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLKV', ['seller_sku' => 'A1', 'tags' => ['kit']]);
    ml_falso_item('MLN', ['seller_sku' => 'A1']);
    ml_falso_item('MLKV2', ['seller_sku' => 'NO-EXISTE', 'tags' => ['kit_virtual']]);
    ml_iniciar_importacion(1);
    correr_trabajadores();
    $kit = fila("SELECT * FROM publicaciones WHERE externo_id = 'MLKV'");
    igual(['kit_ml' => 1, 'sincroniza' => 0], ['kit_ml' => (int)$kit['kit_ml'], 'sincroniza' => (int)$kit['sincroniza']], 'Marcado como kit de ML, sin sincronizar');
    igual(null, disponible_para($kit), 'No se le calcula stock');
    igual(0, count(llamadas_ml('PUT', '/items/MLKV')), 'No se le manda stock');
    igual(5, (int)$GLOBALS['ml_falso']['items']['MLN']['available_quantity'], 'La publicación normal sí lo recibe');
    igual(0, sin_ligar_activas('ml', 1), 'El kit no bloquea encender la sincronización');
});

/* ---------- Fases B a F: despacho, posventa, dinero, métricas y robustez (010) ---------- */

prueba('52 · Imprimir guías: una sola llamada por cuenta de hasta 50, ZIP con varias cuentas y "solo sin imprimir"', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    producto_prueba('A1', 10);
    orden_ml(9101, 'MLM1', 'A1', 1, ['envio' => 700001]);
    orden_ml(9102, 'MLM1', 'A1', 1, ['envio' => 700002]);
    notificar_ml(1, 'orders_v2', '/orders/9101');
    notificar_ml(1, 'orders_v2', '/orders/9102');
    correr_trabajadores();
    $lista = ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => true]);
    igual(2, count($lista), 'Las dos ventas tienen guía lista');
    $GLOBALS['ml_falso']['llamadas'] = [];
    $r = ml_descargar_guias($lista, 'pdf');
    igual(1, count(llamadas_ml('GET', '/shipment_labels')), 'Una sola llamada para las dos');
    afirmar(str_starts_with((string)$r['contenido'], '%PDF'), 'Regresa el PDF');
    afirmar(str_contains((string)$r['contenido'], '700001,700002'), 'Con los dos envíos');
    marcar_guias_impresas($r['impresas'], usuario_integraciones());
    igual(0, count(ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => true])), 'Ya no salen en "solo sin imprimir"');
    igual(2, count(ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => false])), 'Pero sí para reimprimir');
    if (class_exists('ZipArchive')) {
        orden_ml(9201, 'MLM2', 'A1', 1, ['envio' => 700003]);
        notificar_ml(2, 'orders_v2', '/orders/9201');
        correr_trabajadores();
        $z = ml_descargar_guias(ventas_con_guia([]), 'zpl2');
        igual('application/zip', $z['tipo'], 'Dos cuentas: un ZIP');
        igual(3, count($z['impresas']), 'Con las tres guías');
    }
});

prueba('53 · Despacho: aviso antes de la hora, atraso leído de /delays y texto "Sale hoy"', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 10);
    orden_ml(9301, 'MLM1', 'A1', 1, ['envio' => 710001]);
    orden_ml(9302, 'MLM1', 'A1', 1, ['envio' => 710002]);
    notificar_ml(1, 'orders_v2', '/orders/9301');
    notificar_ml(1, 'orders_v2', '/orders/9302');
    correr_trabajadores();
    q("UPDATE ventas SET fecha_limite_despacho = NOW() + INTERVAL 30 MINUTE WHERE numero_venta = '9301'");
    q("UPDATE ventas SET fecha_limite_despacho = NOW() - INTERVAL 2 HOUR WHERE numero_venta = '9302'");
    $r = ml_revisar_atrasos(10);
    igual(['por_vencer' => 1, 'atrasados' => 1], $r, 'Un aviso de cada tipo');
    afirmar(str_contains((string)valor("SELECT ml_atraso FROM ventas WHERE numero_venta = '9302'"), 'handling delayed'), 'Anota lo que dice ML del atraso');
    igual(['por_vencer' => 0, 'atrasados' => 0], ml_revisar_atrasos(10), 'No repite los avisos');
    afirmar(str_starts_with((string)texto_despacho(date('Y-m-d H:i:s', strtotime('+1 hour'))), 'Sale hoy') || date('H') === '23', 'Sale hoy HH:MM');
    afirmar(str_starts_with((string)texto_despacho(date('Y-m-d H:i:s', strtotime('-1 hour'))), 'Atrasado'), 'Atrasado');
});

prueba('54 · Comisión de ML y costo del envío por venta; utilidad neta en Reportes', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 10, ['costo' => 100.0]);
    $GLOBALS['ml_falso']['costos']['720001'] = 80.0;
    orden_ml(9401, 'MLM1', 'A1', 2, ['envio' => 720001, 'sale_fee' => 25.0]);
    notificar_ml(1, 'orders_v2', '/orders/9401');
    correr_trabajadores();
    $v = fila("SELECT comision_ml, costo_envio_ml, ml_envio_estado, ml_envio_subestado FROM ventas WHERE numero_venta = '9401'");
    igual([50.0, 80.0, 'ready_to_ship', 'ready_to_print'], [(float)$v['comision_ml'], (float)$v['costo_envio_ml'], $v['ml_envio_estado'], $v['ml_envio_subestado']], 'Comisión 25 × 2, envío 80 y estado del envío');
    $c = cifras_reporte(date('Y-m-d'), date('Y-m-d', strtotime('+1 day')), ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0]);
    igual(100.0, $c['utilidad'], 'Utilidad: 2 × (150 − 100)');
    igual(-30.0, $c['utilidad_neta'], 'Neta: 100 − 50 − 80');
});

prueba('55 · Reclamo y devolución: llegan solos; revisada OK vuelve al stock y con falla queda como merma', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    orden_ml(9501, 'MLM1', 'A1', 2, ['envio' => 730001]);
    notificar_ml(1, 'orders_v2', '/orders/9501');
    correr_trabajadores();
    $vid = (int)valor("SELECT id FROM ventas WHERE numero_venta = '9501'");
    $GLOBALS['ml_falso']['reclamos']['5001'] = ['id' => 5001, 'resource' => 'order', 'resource_id' => 9501, 'type' => 'mediations', 'stage' => 'claim',
        'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => ['return'],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => [['action' => 'send_message_to_complainant']]]],
        'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
    $GLOBALS['ml_falso']['devoluciones']['5001'] = ['id' => 6001, 'status' => 'shipped', 'shipments' => [['status' => 'shipped', 'tracking_number' => 'RET123']]];
    notificar_ml(1, 'claims', '/post-purchase/v1/claims/5001');
    correr_trabajadores();
    $r = fila('SELECT * FROM reclamos_ml WHERE claim_id = 5001');
    igual([$vid, 'opened', 'send_message_to_complainant'], [(int)$r['venta_id'], $r['estado'], $r['accion_pendiente']], 'Reclamo ligado a su venta, con lo que espera ML');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'reclamo_ml'"), 'Avisa del reclamo');
    $d = fila('SELECT * FROM devoluciones_ml WHERE return_id = 6001');
    igual([$vid, 'RET123', 99.5, 'pendiente'], [(int)$d['venta_id'], $d['guia'], (float)$d['costo'], $d['revision']], 'Devolución con guía, costo y por revisar');

    q("UPDATE ventas SET estado = 'despachada' WHERE id = ?", [$vid]);
    q('UPDATE productos SET stock = stock - 2, reservado = GREATEST(0, reservado - 2) WHERE id = ?', [$a]);   // como si se hubiera surtido
    $antes = (int)stock_de($a)['stock'];
    igual(1, registrar_bodega_devolucion((int)$d['id'], 'reingreso', [$a => 1], 'Caja bien', usuario_integraciones()), 'Un movimiento de devolución');
    igual($antes + 1, (int)stock_de($a)['stock'], 'Vuelve al stock: 1 pieza');
    falla(fn() => registrar_bodega_devolucion((int)$d['id'], 'reingreso', [$a => 1], '', usuario_integraciones()), 'La bodega no registra dos veces', 'ya registró');

    q("INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id) VALUES (1, 6002, 5001, ?)", [$vid]);
    $d2 = (int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6002');
    $antes = (int)stock_de($a)['stock'];
    registrar_bodega_devolucion($d2, 'merma', [$a => 1], 'Golpeado', usuario_integraciones());
    igual($antes, (int)stock_de($a)['stock'], 'Merma: entra y sale como dañada');
    igual('merma', (string)valor('SELECT decision FROM devoluciones_ml WHERE id = ?', [$d2]), 'Queda como merma');
    igual(1, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'danado' AND motivo LIKE 'DEVOLUCIÓN ML: GOLPEADO%'"), 'El dañado lleva la nota como motivo');
});

/** Venta despachada de ML con un reclamo y su devolución por revisar. Regresa [venta_id, devolucion_id, producto_id]. */
function devolucion_prueba(array $acciones, array $extra = []): array
{
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    foreach ($extra['ordenes'] ?? [9601] as $o) orden_ml($o, 'MLM1', 'A1', 1, ['envio' => 740001, 'pack' => isset($extra['ordenes']) ? 8801 : null]);
    notificar_ml(1, 'orders_v2', '/orders/' . ($extra['ordenes'] ?? [9601])[0]);
    correr_trabajadores();
    $vid = (int)valor('SELECT id FROM ventas ORDER BY id DESC LIMIT 1');
    q("UPDATE ventas SET estado = 'despachada' WHERE id = ?", [$vid]);
    $GLOBALS['ml_falso']['reclamos']['5101'] = ['id' => 5101, 'resource' => 'order', 'resource_id' => ($extra['ordenes'] ?? [9601])[0], 'type' => 'returns',
        'stage' => 'claim', 'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => ['return'],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => array_map(fn($x) => ['action' => $x], $acciones)]],
        'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
    $GLOBALS['ml_falso']['devoluciones']['5101'] = ['id' => 6101, 'status' => 'delivered', 'subtype' => 'return_total', 'status_money' => 'retained',
        'related_entities' => ['reviews'], 'shipments' => [['status' => 'delivered', 'tracking_number' => 'RET9']]] + (isset($extra['ordenes']) ? ['orders' => array_map(fn($o) => ['order_id' => $o], $extra['ordenes'])] : []);
    $GLOBALS['ml_falso']['triage']['6101'] = [['resource_reviews' => [['product_condition' => 'damaged', 'benefited' => 'buyer', 'seller_status' => 'pending']]]];
    $GLOBALS['ml_falso']['motivos']['5101'] = [
        ['id' => 'R4', 'name' => 'SRF4', 'detail' => 'Llegó incompleto', 'position' => 2, 'apply' => $extra['apply'] ?? 'package'],
        ['id' => 'R2', 'name' => 'SRF2', 'detail' => 'Llegó dañado', 'position' => 1, 'apply' => $extra['apply'] ?? 'package'],
        ['id' => 'R7', 'name' => 'SRF7', 'detail' => 'Es otro producto', 'position' => 3, 'apply' => $extra['apply'] ?? 'package'],
    ];
    notificar_ml(1, 'claims', '/post-purchase/v1/claims/5101');
    correr_trabajadores();
    return [$vid, (int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6101'), $a];
}

/** Foto de evidencia en datos/evidencias, como si se hubiera subido en la ficha. */
function foto_evidencia_prueba(string $nombre): array
{
    $ruta = CARPETA_EVIDENCIAS . '/prueba-' . $nombre;
    if (!is_dir(BASE_DIR . '/' . CARPETA_EVIDENCIAS)) mkdir(BASE_DIR . '/' . CARPETA_EVIDENCIAS, 0750, true);
    file_put_contents(BASE_DIR . '/' . $ruta, "\xFF\xD8\xFF\xE0 foto $nombre");
    $GLOBALS['__fotos_prueba'][] = BASE_DIR . '/' . $ruta;
    return ['tipo' => 'foto', 'ruta' => $ruta];
}

function borrar_fotos_prueba(): void
{
    foreach ($GLOBALS['__fotos_prueba'] ?? [] as $f) @unlink($f);
    $GLOBALS['__fotos_prueba'] = [];
}

prueba('59 · Devolución: datos de ML y triage; revisión OK sin cuerpo; si ML no la permite, la bodega sí registra', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba([]);
    $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
    igual(['return_total', 'retained', 'reviews', 'damaged'], [$d['subtipo'], $d['estado_dinero'], $d['entidades'], json_decode($d['triage'], true)['product_condition']],
        'Guarda subtipo, dinero, entidades y lo que dijo la revisión de ML');
    $err = revision_ml_devolucion($id, 'ok', '', '', [], usuario_integraciones());
    afirmar(str_contains((string)$err, 'no permite revisar'), 'Sin return_review_ok no se manda: ' . $err);
    igual(0, count($GLOBALS['ml_falso']['revisiones']['6101'] ?? []), 'No llamó a return-review');
    igual(1, registrar_bodega_devolucion($id, 'reingreso', [$a => 1], '', usuario_integraciones()), 'La bodega sí registra');

    $GLOBALS['ml_falso']['reclamos']['5101']['players'][0]['available_actions'] = [['action' => 'return_review_ok'], ['action' => 'return_review_fail']];
    igual(null, enviar_revision_ml($id), 'Al reintentar, ML ya la permite');
    igual([['cuerpo' => null]], $GLOBALS['ml_falso']['revisiones']['6101'], 'OK: una llamada sin cuerpo');
    afirmar(valor('SELECT revisado_ml FROM devoluciones_ml WHERE id = ?', [$id]) !== null, 'Queda como aceptada por ML');
    igual(['R2', 'R4', 'R7'], array_column(ml_motivos_falla(fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id])), 'id'), 'Motivos de ML ordenados por position');
});

prueba('60 · Falla con motivo SRF2: sin fotos da error claro; con fotos las sube y manda reason, message y attachments', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_ok', 'return_review_fail']);
    try {
        falla(fn() => revision_ml_devolucion($id, 'falla', 'R2', 'Golpeado', [], usuario_integraciones()), 'SRF2 sin fotos', 'pide fotos');
        falla(fn() => revision_ml_devolucion($id, 'falla', 'NOEXISTE', '', [], usuario_integraciones()), 'Motivo que no es de ML', 'lista de Mercado Libre');
        falla(fn() => revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R2', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones()),
            'Desde la ficha también valida antes de mover', 'pide fotos');
        igual(0, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'devolucion'"), 'No movió el inventario');
        igual(0, count($GLOBALS['ml_falso']['revisiones']['6101'] ?? []), 'No llamó a ML');

        $fotos = [foto_evidencia_prueba('uno.jpg'), foto_evidencia_prueba('dos.jpg')];
        igual(null, revision_ml_devolucion($id, 'falla', 'R2', 'Golpeado en una esquina', $fotos, usuario_integraciones()), 'ML la aceptó');
        igual(2, count(llamadas_ml('POST', '/post-purchase/v1/claims/5101/returns/attachments')), 'Subió las 2 fotos (form-data)');
        igual([['cuerpo' => ['reason' => 'R2', 'message' => 'Golpeado en una esquina', 'attachments' => ['ml-1-prueba-uno.jpg', 'ml-2-prueba-dos.jpg']]]],
            $GLOBALS['ml_falso']['revisiones']['6101'], 'Manda el id del motivo, el mensaje y los file_name');
        $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
        igual(['R2', 'SRF2', 'falla'], [$d['motivo_ml_id'], $d['motivo_ml_nombre'], $d['revision']], 'Guarda el motivo de ML');
        igual(['ml-1-prueba-uno.jpg', 'ml-2-prueba-dos.jpg'], json_decode($d['attachments_ml'], true), 'Guarda los attachments');
        falla(fn() => revision_ml_devolucion($id, 'ok', '', '', [], usuario_integraciones()), 'No se manda dos veces', 'ya tiene la revisión');
        igual(null, revision_ml_devolucion_sin_fotos_ok($id), 'Un motivo sin fotos (SRF7) no las pide');
    } finally {
        borrar_fotos_prueba();
    }
});

/** SRF7 no exige fotos: se valida sin adjuntos en otra devolución del mismo reclamo. */
function revision_ml_devolucion_sin_fotos_ok(int $id): ?string
{
    q('INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id) SELECT cuenta_ml_id, 6102, claim_id, venta_id FROM devoluciones_ml WHERE id = ?', [$id]);
    return revision_ml_devolucion((int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6102'), 'falla', 'R7', 'Otro modelo', [], usuario_integraciones());
}

prueba('61 · Carrito con motivo por orden (apply: order): una revisión por orden con order_id', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_fail'], ['ordenes' => [9701, 9702], 'apply' => 'order']);
    igual('9701,9702', (string)valor('SELECT ordenes_ml FROM devoluciones_ml WHERE id = ?', [$id]), 'Guarda las órdenes de la devolución');
    igual(null, revision_ml_devolucion($id, 'falla', 'R7', 'No es el modelo', [], usuario_integraciones()), 'ML aceptó');
    igual([9701, 9702], array_map(fn($r) => $r['cuerpo']['order_id'], $GLOBALS['ml_falso']['revisiones']['6101']), 'Una llamada por orden');
    afirmar(!isset($GLOBALS['ml_falso']['revisiones']['6101'][0]['cuerpo']['attachments']), 'Sin fotos no manda attachments');
});

prueba('62 · Si ML rechaza la revisión queda el error; Reintentar no repite movimientos ni lo que ya aceptó', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_ok', 'return_review_fail'], ['ordenes' => [9801, 9802], 'apply' => 'order']);
    falla(fn() => revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R4', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones()),
        'SRF4 sin fotos', 'pide fotos');
    try {
        ml_falso_fallar('POST', '/post-purchase/v1/returns/6101/return-review', 400, 1, 1);   // la 1.ª orden pasa; la 2.ª responde 400
        $id_foto = foto_evidencia_prueba('cuatro.jpg');
        q('UPDATE devoluciones_ml SET fotos = ? WHERE id = ?', [json_encode([$id_foto['ruta']]), $id]);   // foto ya subida en la ficha
        $err = revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R4', 'mensaje' => 'Faltan piezas', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones());
        afirmar(str_contains((string)$err, '400'), 'ML respondió error: ' . $err);
        $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
        igual(['merma', '9801', null], [$d['decision'], $d['ordenes_revisadas'], $d['revisado_ml']], 'La bodega quedó; ML aceptó solo la primera orden');
        $movs = (int)valor('SELECT COUNT(*) FROM movimientos');
        igual(null, enviar_revision_ml($id), 'Al reintentar ML acepta');
        igual($movs, (int)valor('SELECT COUNT(*) FROM movimientos'), 'Reintentar no repite movimientos');
        igual([9801, 9802], array_map(fn($r) => $r['cuerpo']['order_id'], $GLOBALS['ml_falso']['revisiones']['6101']), 'No repite la orden que ya aceptó');
        igual(1, count(llamadas_ml('POST', '/post-purchase/v1/claims/5101/returns/attachments')), 'No vuelve a subir la foto');
        igual(null, valor('SELECT error_ml FROM devoluciones_ml WHERE id = ?', [$id]), 'Se borra el error');
    } finally {
        borrar_fotos_prueba();
    }
});

prueba('56 · Preguntas: llegan solas, se responden desde la app y la reconciliación cierra las respondidas en ML', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $GLOBALS['ml_falso']['preguntas']['801'] = ['id' => 801, 'item_id' => 'MLM1', 'text' => '¿Tienes en negro?', 'status' => 'UNANSWERED', 'date_created' => gmdate('c')];
    $GLOBALS['ml_falso']['preguntas']['802'] = ['id' => 802, 'item_id' => 'MLM1', 'text' => '¿Envío a Juárez?', 'status' => 'UNANSWERED', 'date_created' => gmdate('c')];
    notificar_ml(1, 'questions', '/questions/801');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'Llegó por notificación');
    ml_reconciliar_preguntas(10);
    igual(2, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'La reconciliación trae la que no se notificó');
    responder_pregunta_ml((int)valor('SELECT id FROM preguntas_ml WHERE question_id = 801'), 'Sí, en negro', usuario_integraciones());
    igual('Sí, en negro', $GLOBALS['ml_falso']['respuestas']['801'], 'Se publicó en ML');
    $GLOBALS['ml_falso']['preguntas']['802']['status'] = 'ANSWERED';   // la respondieron directo en ML
    ml_reconciliar_preguntas(10);
    igual(0, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'Ya no quedan sin responder');
});

prueba('57 · Tablero por cuenta, visitas y conversión, y la reposición de Full que sugiere ML', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    $GLOBALS['ml_falso']['reputacion'] = ['level_id' => '4_light_green', 'power_seller_status' => 'gold',
        'metrics' => ['claims' => ['rate' => 0.012], 'delayed_handling_time' => ['rate' => 0.05], 'cancellations' => ['rate' => 0.0], 'sales' => ['completed' => 340]]];
    ml_leer_metricas_cuentas(10, true);
    $t = tablero_cuentas_ml()[0];
    igual(['4_light_green', 1.2, 5.0, 340, 45], [$t['nivel'], $t['reclamos'], $t['atrasos'], $t['ventas_60d'], $t['respuesta_min']], 'Reputación, tasas, ventas y tiempo de respuesta');

    $p = publicacion_ligada('ml', 1, 'MLM1', '', $a, ['up' => 'UPF1']);
    $GLOBALS['ml_falso']['visitas']['MLM1'] = 200;
    orden_ml(9701, 'MLM1', 'A1', 3);
    notificar_ml(1, 'orders_v2', '/orders/9701');
    correr_trabajadores();
    ml_leer_visitas(10);
    igual(200, (int)valor('SELECT visitas_30d FROM publicaciones WHERE id = ?', [$p]), 'Guarda las visitas de 30 días');
    $c = conversion_publicaciones()[0];
    igual([200, 3, 1.5], [$c['visitas'], $c['vendidas'], $c['conversion']], 'Conversión: 3 ÷ 200');

    $GLOBALS['ml_falso']['reposicion'] = [['user_product_id' => 'UPF1', 'quantity' => 12, 'urgency' => 'URGENT']];
    ml_leer_reposicion_full(10);
    igual(['cantidad' => 12, 'urgencia' => 'URGENT'], array_intersect_key((array)sugerencia_full_ml(1, $a), ['cantidad' => 1, 'urgencia' => 1]), 'Sugerencia de ML por modelo y cuenta');
});

prueba('58 · Notificaciones perdidas entran a la bandeja una sola vez; stock-locations reencola el producto', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    publicacion_ligada('ml', 1, 'MLM1', '', $a, ['up' => 'UPS1']);
    q('DELETE FROM cola_stock');
    q("UPDATE ajustes_app SET valor = 'APP123' WHERE clave = 'ml_app_id'");
    olvidar_caches();
    $GLOBALS['ml_falso']['perdidas'] = [
        ['_id' => 'a1', 'user_id' => 111, 'topic' => 'orders_v2', 'resource' => '/orders/9801', 'sent' => '2026-12-07T10:00:00.000Z'],
        ['_id' => 'a2', 'user_id' => 111, 'topic' => 'stock-locations', 'resource' => '/user-products/UPS1/stock', 'sent' => '2026-12-07T10:01:00.000Z'],
        ['_id' => 'a3', 'user_id' => 999, 'topic' => 'orders_v2', 'resource' => '/orders/1', 'sent' => '2026-12-07T10:02:00.000Z'],
    ];
    $r = ml_leer_notificaciones_perdidas(10);
    igual(2, $r['nuevas'], 'Dos de cuentas conocidas (la de otro usuario se ignora)');
    igual(0, ml_leer_notificaciones_perdidas(10)['nuevas'], 'Leerlas otra vez no duplica');
    afirmar((bool)array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['ruta'] === '/missed_feeds' && ($l['query']['app_id'] ?? '') === 'APP123'), 'Usa el app_id');
    procesar_eventos(50, 10);
    igual(1, (int)valor('SELECT COUNT(*) FROM cola_stock WHERE producto_id = ?', [$a]), 'stock-locations encoló el producto para revisarlo');
});
