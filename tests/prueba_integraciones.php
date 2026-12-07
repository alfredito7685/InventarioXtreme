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
    $GLOBALS['ml_falso']['envios'][(string)$envio] = ['id' => $envio, 'order_id' => $id, 'status' => 'ready_to_ship',
        'logistic_type' => $extra['logistica'] ?? 'cross_docking'];
    ml_falso_orden($id, ['status' => $extra['status'] ?? 'paid', 'pack_id' => $extra['pack'] ?? null, 'shipping' => ['id' => $envio],
        'order_items' => [['item' => ['id' => $item, 'variation_id' => null, 'seller_sku' => $sku, 'title' => "Publicación $item"], 'quantity' => $cantidad, 'unit_price' => 150.0]]]);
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
