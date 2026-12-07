<?php
// Notas de venta, clientes, mayúsculas y órdenes de compra sin proveedor (migración 007).
declare(strict_types=1);

/** Cliente de prueba directo en la base. */
function cliente_prueba(string $nombre = 'FERRETERÍA EL CLAVO', array $extra = []): array
{
    q('INSERT INTO clientes (nombre, rfc, telefono, direccion, direccion_envio) VALUES (?,?,?,?,?)',
        [$nombre, $extra['rfc'] ?? 'FEC010101AB1', $extra['telefono'] ?? '6141234567', $extra['direccion'] ?? 'AV. JUÁREZ 100, CHIHUAHUA', $extra['direccion_envio'] ?? null]);
    return cliente((int)db()->lastInsertId());
}

/** Teléfono de venta (línea de WhatsApp de la empresa) de prueba. */
function linea_prueba(string $nombre = 'WHATSAPP 1', string $numero = '6140000001'): int
{
    q('INSERT INTO lineas_venta (nombre, numero) VALUES (?, ?)', [$nombre, $numero]);
    return (int)db()->lastInsertId();
}

/** Tarjeta (cuenta de pago con terminación) de prueba. */
function tarjeta_prueba(string $nombre = 'BBVA', string $terminacion = '1234'): int
{
    q('INSERT INTO cuentas_pago (nombre, terminacion) VALUES (?, ?)', [$nombre, $terminacion]);
    return (int)db()->lastInsertId();
}

/** Datos generales de una venta para nota (canal WhatsApp, que pide teléfono). */
function datos_venta_nota(): array
{
    return ['vendedor_id' => 1, 'surtidor_id' => null, 'fecha_venta' => date('Y-m-d'), 'canal_id' => 2, 'cuenta_ml_id' => null,
            'numero_venta' => null, 'telefono' => '6141234567', 'cuenta_pago_id' => null, 'nota' => 'ENTREGAR EN MOSTRADOR'];
}

prueba('30 · Mayúsculas: el texto libre se guarda en mayúsculas; correos, usuarios, estados y acciones no se tocan', function () {
    $post = normalizar_mayusculas([
        'nombre' => 'Mira roja ñandú', 'sku' => 'ab-12', 'otros' => ['x1', 'y2'], 'nota' => 'frágil',
        'cliente' => ['nombre' => 'José', 'email' => 'Jose@Correo.com'],
        'email' => 'ana@correo.com', 'usuario' => 'ana', 'estado' => 'pendiente_surtir', 'accion' => 'guardar', 'tipo' => 'entrada', 'q' => 'buscar',
    ]);
    igual('MIRA ROJA ÑANDÚ', $post['nombre'], 'Nombre con acentos y ñ');
    igual('AB-12', $post['sku'], 'SKU');
    igual(['X1', 'Y2'], $post['otros'], 'Listas de códigos');
    igual('FRÁGIL', $post['nota'], 'Nota');
    igual('JOSÉ', $post['cliente']['nombre'], 'Cliente nuevo desde la nota');
    igual(['ana@correo.com', 'ana', 'pendiente_surtir', 'guardar', 'entrada', 'buscar'],
        [$post['email'], $post['usuario'], $post['estado'], $post['accion'], $post['tipo'], $post['q']], 'Lo que no se toca');
    igual(['GOLPEADO', 'INCOMPLETO', 'DEFECTO DE FÁBRICA', 'OTRO'], MOTIVOS_DANADO, 'Motivos de dañado en mayúsculas');
    igual('SE CAYÓ', motivo_danado_de_formulario(normalizar_mayusculas(['motivo' => 'Otro', 'detalle' => 'se cayó'])), '"OTRO" pide el detalle y lo guarda');
    igual('GOLPEADO', motivo_danado_de_formulario(['motivo' => 'golpeado']), 'El motivo se compara sin importar cómo venga escrito');
    // Por la API también: el alta guarda el nombre en mayúsculas y el producto se encuentra igual escrito en minúsculas.
    $admin = como('admin');
    $llave = crear_llave_api('Mayúsculas', ['consultar', 'productos'], $admin);
    [$h, $r] = llamar_api($llave, 'POST', 'productos', ['nombre' => 'Lanzador azul', 'sku' => 'lz-01']);
    igual([201, 'LANZADOR AZUL', 'LZ-01'], [$h, $r['producto']['nombre'], $r['producto']['sku']], 'Alta por API en mayúsculas');
    igual((int)$r['producto']['id'], (int)(buscar_por_codigo('lz-01')[0]['id'] ?? 0), 'Se encuentra aunque se escanee en minúsculas');
});

prueba('31 · Nota de venta: folio N- propio, aparta piezas, guarda precios capturados, cliente al día y calcula IVA, envío, descuento y saldo', function () {
    $tarjeta = tarjeta_prueba();
    $a = producto_prueba('NA1', 10, ['precio' => 500.0]);
    $b = producto_prueba('NB1', 4, ['precio' => 80.0]);
    $c = cliente_prueba('FERRETERÍA EL CLAVO', ['direccion_envio' => 'BODEGA NORTE 5']);
    $partidas = [$a => 2, $b => 3];
    $linea = linea_prueba();
    $post = ['linea_venta_id' => (string)$linea, 'precios' => [$a => '450.00', $b => '80'], 'condiciones' => 'CONTADO', 'envio_via' => 'RECOGE EN TIENDA',
             'costo_envio' => '150', 'descuento' => '100', 'iva_tasa' => '16', 'anticipo' => '500'];
    $nota = datos_nota_de_formulario($post, $partidas, $c);
    // Con anticipo hay que decir en qué tarjeta se recibió (008: el anticipo es el primer pago de la nota).
    falla(fn() => registrar_venta(datos_venta_nota(), $partidas, 1, null, 'manual', $nota), 'Anticipo sin tarjeta', 'tarjeta');
    $id = registrar_venta(['cuenta_pago_id' => $tarjeta] + datos_venta_nota(), $partidas, 1, null, 'manual', $nota);
    $v = venta($id);
    $pagos = pagos_nota($id);
    igual([1, 500.0, $tarjeta, 'ANTICIPO'], [count($pagos), (float)$pagos[0]['importe'], (int)$pagos[0]['cuenta_pago_id'], $pagos[0]['nota']], 'El anticipo queda como primer pago, con su tarjeta');
    igual([1, (int)$c['id'], 'CONTADO', '16.00'], [(int)$v['es_nota'], (int)$v['cliente_id'], $v['condiciones'], $v['iva_tasa']], 'Datos de la nota');
    igual('N-00001', $v['folio'], 'La nota lleva su propio folio');
    igual('V-00001', venta(venta_prueba([$b => 1]))['folio'], 'Las demás ventas siguen con V- y su propia numeración');
    igual($id, (int)venta_por_referencia('n-1')['id'], 'Se encuentra por folio de nota (devoluciones)');
    afirmar(str_contains(texto_vendido_a(cliente((int)$c['id'])), 'RFC: FEC010101AB1') && str_contains(texto_enviar_a(cliente((int)$c['id'])), 'BODEGA NORTE 5'), 'Vendido a / Enviar a');
    $precios = array_column(filas('SELECT producto_id, precio_unitario, costo_unitario FROM venta_partidas WHERE venta_id = ?', [$id]), 'precio_unitario', 'producto_id');
    igual(['450.00', '80.00'], [$precios[$a], $precios[$b]], 'Precio capturado, no el del producto');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta como cualquier venta');
    igual('6141234567', datos_venta_de_formulario(con_telefono_del_cliente(['vendedor_id' => 1, 'fecha_venta' => date('Y-m-d'), 'canal_id' => canal_whatsapp_id(), 'cliente_id' => (string)$c['id']]), null)['telefono'], 'WhatsApp toma el teléfono del cliente');
    // subtotal 900 + 240 = 1140; − 100 = 1040; IVA 166.40; + envío 150 = 1356.40; − anticipo 500 = 856.40
    $t = totales_nota($v, partidas_venta($id));
    igual([1140.0, 166.4, 1356.4, 856.4], [$t['subtotal'], $t['iva'], $t['total'], $t['saldo']], 'Cuentas de la nota');

    // Los datos del cliente se corrigen después y la nota sale con lo corregido.
    q("UPDATE clientes SET direccion = 'OTRA DIRECCIÓN' WHERE id = ?", [$c['id']]);
    afirmar(str_contains(texto_vendido_a(cliente((int)venta($id)['cliente_id'])), 'OTRA DIRECCIÓN'), 'La nota muestra al cliente corregido');

    // Editar: cambia precio y cantidad; lo apartado se ajusta y queda en la bitácora. Lo pagado no se cambia al editar.
    $nuevas = [$a => 1, $b => 3];
    $nota2 = datos_nota_de_formulario(['precios' => [$a => '470', $b => '80'], 'iva_tasa' => '0', 'anticipo' => '999'] + $post, $nuevas, cliente((int)$c['id']), venta($id));
    igual('500.00', $nota2['anticipo'], 'Al editar, lo pagado sale de los pagos');
    editar_venta($id, datos_venta_nota(), $nuevas, 1, $nota2);
    igual('470.00', (string)valor('SELECT precio_unitario FROM venta_partidas WHERE venta_id = ? AND producto_id = ?', [$id, $a]), 'Precio editado');
    igual(1, (int)stock_de($a)['reservado'], 'Apartado ajustado');
    afirmar((bool)valor("SELECT 1 FROM bitacora WHERE tipo = 'venta_cambio' AND entidad_id = ? AND detalle LIKE '%precio%'", [$id]), 'El cambio de precio queda en la bitácora');

    // Sigue el flujo de cualquier venta: se escanea, surte y descuenta.
    escanear_todo($id);
    confirmar_salida_venta($id, como('bodega'));
    igual([9, 0], [(int)stock_de($a)['stock'], (int)stock_de($a)['reservado']], 'Salió la pieza de la nota');
});

prueba('32 · Nota de venta: rechaza precio vacío, descuento mayor al subtotal y anticipo mayor al total', function () {
    $a = producto_prueba('NC1', 5, ['precio' => 100.0]);
    $c = cliente_prueba();
    $l = linea_prueba();
    falla(fn() => datos_nota_de_formulario(['precios' => [$a => '100'], 'iva_tasa' => '0'], [$a => 1], $c), 'Sin teléfono de venta', 'teléfono donde se vendió');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => ''], 'iva_tasa' => '0'], [$a => 1], $c), 'Sin precio', 'Escribe el precio');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '100'], 'iva_tasa' => '0', 'descuento' => '150'], [$a => 1], $c), 'Descuento grande', 'descuento');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '100'], 'iva_tasa' => '0', 'anticipo' => '101'], [$a => 1], $c), 'Anticipo grande', 'anticipo');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '100'], 'iva_tasa' => '8'], [$a => 1], $c), 'Tasa de IVA no válida', 'IVA');
    igual(0, (int)valor('SELECT COUNT(*) FROM ventas'), 'No se registró nada');
});

prueba('33 · Órdenes de compra sin proveedores: todo lo elegido va en una sola orden y el proveedor viejo se conserva', function () {
    $a = producto_prueba('OC1', 0, ['stock_min' => 5]);
    $b = producto_prueba('OC2', 0, ['stock_min' => 5]);
    q("INSERT INTO proveedores (id, nombre) VALUES (7, 'PROVEEDOR VIEJO')");
    q('UPDATE productos SET proveedor_id = 7 WHERE id = ?', [$a]);   // dato de antes: se conserva, ya no se usa
    $ids = armar_ordenes_compra([$a => 10, $b => 4], 1);
    igual(1, count($ids), 'Una sola orden aunque tengan distinto proveedor');
    igual(2, (int)valor('SELECT COUNT(*) FROM orden_compra_partidas WHERE orden_id = ?', [$ids[0]]), 'Con los dos productos');
    afirmar(valor('SELECT proveedor_id FROM ordenes_compra WHERE id = ?', [$ids[0]]) === null, 'La orden no lleva proveedor');
    // Editar el producto no borra el proveedor que tenía.
    $p = producto($a);
    $d = datos_producto_de_formulario(['nombre' => $p['nombre'], 'sku' => $p['sku'], 'activo' => '1'], $p);
    igual(7, (int)$d['proveedor_id'], 'Se conserva el proveedor viejo');
    afirmar(!isset(PESTANAS_LISTAS['proveedor']) && !isset(LISTAS_REGISTRO['proveedor']), 'Proveedores ya no está en Listas');
});

prueba('34 · Resumen de notas: ventas por vendedor, por teléfono de venta y pagos por tarjeta (sin canceladas)', function () {
    $a = producto_prueba('NR1', 20, ['precio' => 100.0]);
    $c = cliente_prueba();
    q("INSERT INTO trabajadores (id, nombre) VALUES (2, 'ANA')");
    $l1 = linea_prueba('WHATSAPP 1', '6140000001');
    $l2 = linea_prueba('WHATSAPP 2', '6140000002');
    $t1 = tarjeta_prueba('BBVA', '1234');
    $nota = function (int $vendedor, int $linea, ?int $tarjeta, int $cant, string $anticipo) use ($a, $c): int {
        $d = ['vendedor_id' => $vendedor, 'cuenta_pago_id' => $tarjeta] + datos_venta_nota();
        $n = datos_nota_de_formulario(['linea_venta_id' => $linea, 'precios' => [$a => '100'], 'iva_tasa' => '0', 'anticipo' => $anticipo], [$a => $cant], $c);
        return registrar_venta($d, [$a => $cant], 1, null, 'manual', $n);
    };
    $nota(1, $l1, $t1, 2, '200');     // vendedor 1, pagada completa a BBVA ·· 1234
    $nota(2, $l1, $t1, 1, '50');      // ANA, pagó la mitad
    $nota(2, $l2, null, 3, '0');      // ANA, por otro teléfono, sin pago
    $cancelada = $nota(1, $l2, null, 5, '0');
    cancelar_venta($cancelada, como('admin'), 'PRUEBA');

    $r = resumen_notas(notas_del_periodo(date('Y-m-01'), date('Y-m-d')));
    igual(['notas' => 3, 'piezas' => 6, 'total' => 600.0, 'pagado' => 250.0, 'saldo' => 350.0], $r['todo'], 'Totales del periodo (sin la cancelada)');
    igual(['notas' => 2, 'piezas' => 4, 'total' => 400.0, 'pagado' => 50.0, 'saldo' => 350.0], $r['vendedor']['ANA'], 'Ventas de ANA');
    igual(2, $r['linea']['WHATSAPP 1 · 6140000001']['notas'], 'Notas por el teléfono 1');
    afirmar(!isset($r['tarjeta']), 'Las tarjetas ya no salen de las notas sino de los pagos');
    $tj = pagos_por_tarjeta(pagos_del_periodo(date('Y-m-01'), date('Y-m-d')));
    igual(['BBVA ·· 1234' => ['pagos' => 2, 'importe' => 250.0]], $tj, 'Pagos recibidos en la tarjeta 1234 (cada anticipo es un pago)');
    igual('ANA', array_key_first($r['vendedor']), 'El que más vendió va primero');
});

/** Apartado de prueba: nota con anticipo marcada como apartado. */
function apartado_prueba(int $producto, int $cant, string $precio, string $anticipo, int $tarjeta): int
{
    $c = cliente_prueba('RODRIGO PÉREZ');
    $l = linea_prueba('WHATSAPP AP', '6140000099');
    $d = ['cuenta_pago_id' => $tarjeta] + datos_venta_nota();
    $n = datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$producto => $precio], 'iva_tasa' => '0',
                                   'anticipo' => $anticipo, 'es_apartado' => '1'], [$producto => $cant], $c);
    return registrar_venta($d, [$producto => $cant], 1, null, 'manual', $n);
}

prueba('35 · Apartado: producto sobre pedido sin existencia queda apartado con su anticipo y no se surte hasta liquidar', function () {
    $a = producto_prueba('AUD1', 0, ['precio' => 2500.0]);   // AUDÍFONOS 1: todavía no hay
    $t = tarjeta_prueba('BBVA', '1234');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => linea_prueba('X', '1'), 'precios' => [$a => '2500'], 'iva_tasa' => '0', 'es_apartado' => '1'],
        [$a => 1], cliente_prueba('SIN ANTICIPO')), 'Apartado sin anticipo', 'anticipo');

    $id = apartado_prueba($a, 1, '2500', '1000', $t);
    $v = venta($id);
    igual(1, (int)$v['es_apartado'], 'Quedó marcado como apartado');
    igual(1, (int)stock_de($a)['reservado'], 'La pieza queda apartada aunque no haya existencia');
    $pagos = pagos_nota($id);
    igual(1, count($pagos), 'El anticipo es el primer pago');
    igual(['1000.00', $t, 'ANTICIPO'], [$pagos[0]['importe'], (int)$pagos[0]['cuenta_pago_id'], $pagos[0]['nota']], 'Con importe, tarjeta y concepto');
    igual(1500.0, saldo_nota($v), 'Saldo del apartado');
    $ap = apartados_abiertos();
    igual(1, count($ap), 'Sale en Apartados');
    afirmar(!$ap[0]['llego'], 'Todavía esperando el producto');

    // Llega el producto: ya hay existencia, pero sin liquidar no sale.
    q('UPDATE productos SET stock = 1 WHERE id = ?', [$a]);
    afirmar(apartados_abiertos()[0]['llego'], 'Ya llegó el producto');
    escanear_todo($id);
    falla(fn() => confirmar_salida_venta($id, como('bodega')), 'No se surte con saldo', 'falta liquidar');
    igual([1, 1], [(int)stock_de($a)['stock'], (int)stock_de($a)['reservado']], 'Nada se descontó');

    // Pagos: no más que el saldo; abono y liquidación.
    falla(fn() => registrar_pago_nota($id, '1600', $t, date('Y-m-d'), 1), 'Pago mayor al saldo', 'mayor que el saldo');
    falla(fn() => registrar_pago_nota($id, '100', null, date('Y-m-d'), 1), 'Pago sin tarjeta', 'tarjeta');
    igual(1000.0, registrar_pago_nota($id, '500', $t, date('Y-m-d'), 1), 'Abono: queda saldo');
    igual('ABONO', pagos_nota($id)[1]['nota'], 'Concepto automático del abono');
    igual(0.0, registrar_pago_nota($id, '1000', $t, date('Y-m-d'), 1), 'Liquidación');
    igual('LIQUIDACIÓN', pagos_nota($id)[2]['nota'], 'Concepto automático de la liquidación');
    igual('2500.00', venta($id)['anticipo'], 'Lo pagado se acumula en la nota');
    falla(fn() => registrar_pago_nota($id, '1', $t, date('Y-m-d'), 1), 'Ya no recibe pagos', 'mayor que el saldo');

    confirmar_salida_venta($id, como('bodega'));
    igual('surtida', venta($id)['estado'], 'Liquidado: ya se surte para enviarlo');
    igual([0, 0], [(int)stock_de($a)['stock'], (int)stock_de($a)['reservado']], 'Salió la pieza');
    igual(0, count(apartados_abiertos()), 'Ya no está en Apartados');
});

prueba('36 · Pagos de nota: se anulan (no se borran), no se repiten con el mismo id_cliente y cuentan por día del pago', function () {
    $a = producto_prueba('AUD2', 0, ['precio' => 1000.0]);
    $t1 = tarjeta_prueba('BBVA', '1234');
    $t2 = tarjeta_prueba('SANTANDER', '9876');
    $id = apartado_prueba($a, 1, '1000', '300', $t1);
    $uuid = uuid_v4();
    registrar_pago_nota($id, '200', $t2, date('Y-m-d'), 1, '', $uuid);
    registrar_pago_nota($id, '200', $t2, date('Y-m-d'), 1, '', $uuid);   // doble envío del formulario
    igual(2, count(pagos_nota($id)), 'El doble envío no duplica el pago');
    igual('500.00', venta($id)['anticipo'], 'Pagado 300 + 200');

    $pago = pagos_nota($id)[1];
    falla(fn() => anular_pago_nota((int)$pago['id'], como('admin'), ''), 'Anular sin motivo', 'por qué');
    anular_pago_nota((int)$pago['id'], como('admin'), 'se capturó en otra nota');
    $p = fila('SELECT * FROM nota_pagos WHERE id = ?', [$pago['id']]);
    afirmar($p !== null && $p['anulado'] !== null, 'El pago sigue en la nota, marcado como anulado');
    igual('SE CAPTURÓ EN OTRA NOTA', $p['motivo_anulado'], 'Motivo en mayúsculas');
    igual('300.00', venta($id)['anticipo'], 'Ya no cuenta en lo pagado');
    falla(fn() => anular_pago_nota((int)$pago['id'], como('admin'), 'OTRA VEZ'), 'No se anula dos veces', 'ya estaba anulado');

    // Un pago con fecha de ayer cuenta ayer; los anulados no cuentan.
    $ayer = date('Y-m-d', strtotime('-1 day'));
    registrar_pago_nota($id, '100', $t2, $ayer, 1);
    igual(['BBVA ·· 1234' => ['pagos' => 1, 'importe' => 300.0]], pagos_por_tarjeta(pagos_del_periodo(date('Y-m-d'), date('Y-m-d'))), 'Hoy: solo el anticipo (el anulado no cuenta)');
    igual(['SANTANDER ·· 9876' => ['pagos' => 1, 'importe' => 100.0]], pagos_por_tarjeta(pagos_del_periodo($ayer, $ayer)), 'Ayer: el abono con fecha de ayer');
    falla(fn() => registrar_pago_nota($id, '10', $t2, date('Y-m-d', strtotime('+1 day')), 1), 'Pago con fecha futura', 'futuro');
    afirmar((int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'nota_pago' AND entidad = 'venta' AND entidad_id = ?", [$id]) >= 3, 'Pagos y anulación quedan en la bitácora');
});

prueba('37 · Nota normal (no apartado) con saldo sí se surte; al editar no cambia lo pagado', function () {
    $a = producto_prueba('NN1', 5, ['precio' => 100.0]);
    $t = tarjeta_prueba();
    $c = cliente_prueba();
    $l = linea_prueba();
    $n = datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '100'], 'iva_tasa' => '0', 'anticipo' => '50'], [$a => 2], $c);
    $id = registrar_venta(['cuenta_pago_id' => $t] + datos_venta_nota(), [$a => 2], 1, null, 'manual', $n);
    // Editar con otro anticipo en el formulario no lo cambia: el pagado sale de los pagos.
    $n2 = datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '120'], 'iva_tasa' => '0', 'anticipo' => '999'], [$a => 2], $c, venta($id));
    igual('50.00', $n2['anticipo'], 'Al editar, lo pagado se respeta');
    falla(fn() => datos_nota_de_formulario(['linea_venta_id' => $l, 'precios' => [$a => '10'], 'iva_tasa' => '0'], [$a => 2], $c, venta($id)), 'Total menor a lo pagado', 'ya pagó');
    escanear_todo($id);
    confirmar_salida_venta($id, como('bodega'));
    igual('surtida', venta($id)['estado'], 'Una nota que no es apartado sale aunque tenga saldo');
    falla(fn() => anular_pago_nota((int)pagos_nota($id)[0]['id'], como('admin'), 'X'), 'Ya salió: el pago no se anula', 'salió de bodega');
});

prueba('38 · Turno: si llega menos de lo que se espera, la pieza es de la venta que entró primero', function () {
    $a = producto_prueba('AUD3', 0, ['precio' => 1000.0]);
    $t = tarjeta_prueba();
    $primero = apartado_prueba($a, 1, '1000', '1000', $t);   // liquidado desde el inicio
    q("INSERT INTO clientes (nombre) VALUES ('SEGUNDO CLIENTE')");
    $cliente2 = cliente((int)db()->lastInsertId());
    $d = ['cuenta_pago_id' => $t] + datos_venta_nota();
    $n = datos_nota_de_formulario(['linea_venta_id' => (int)valor('SELECT id FROM lineas_venta LIMIT 1'), 'precios' => [$a => '1000'], 'iva_tasa' => '0',
                                   'anticipo' => '1000', 'es_apartado' => '1'], [$a => 1], $cliente2);
    $segundo = registrar_venta($d, [$a => 1], 1, null, 'manual', $n);
    $normal = venta_prueba([$a => 1]);                         // venta normal que entró después

    q('UPDATE productos SET stock = 1 WHERE id = ?', [$a]);    // llega UNA pieza
    $ap = array_column(apartados_abiertos(), null, 'id');
    afirmar($ap[$primero]['llego'], 'Al primero ya le llegó');
    afirmar(!$ap[$segundo]['llego'], 'El segundo sigue esperando');
    igual(venta($primero)['folio'], $ap[$segundo]['sin_turno'][0]['folios_antes'], 'Se dice quién va antes');

    foreach ([$segundo, $normal] as $id) {
        escanear_todo($id);
        falla(fn() => confirmar_salida_venta($id, como('bodega')), 'No se queda con la pieza del primero', 'entraron antes');
    }
    igual(1, (int)stock_de($a)['stock'], 'La pieza sigue en bodega');
    escanear_todo($primero);
    confirmar_salida_venta($primero, como('bodega'));
    igual('surtida', venta($primero)['estado'], 'El primero la recibe');

    q('UPDATE productos SET stock = 1 WHERE id = ?', [$a]);    // llega otra
    afirmar(apartado_llego($segundo), 'Ahora le toca al segundo');
    falla(fn() => confirmar_salida_venta($normal, como('bodega')), 'La venta normal sigue después del segundo', 'entraron antes');
    confirmar_salida_venta($segundo, como('bodega'));
    igual('surtida', venta($segundo)['estado'], 'El segundo la recibe');
});

prueba('39 · Actividad por usuario: cada acción queda con quién la hizo y el admin la ve por usuario', function () {
    $a = producto_prueba('AU1', 10, ['precio' => 100.0]);
    $t = tarjeta_prueba();
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (6, 'Admin Dos', 'admin2', 'x', 'admin', 1)");
    // Usuario 1 registra la nota; el admin 6 recibe un pago y la cancela.
    $c = cliente_prueba();
    $n = datos_nota_de_formulario(['linea_venta_id' => linea_prueba(), 'precios' => [$a => '100'], 'iva_tasa' => '0', 'anticipo' => '50'], [$a => 1], $c);
    $id = registrar_venta(['cuenta_pago_id' => $t] + datos_venta_nota(), [$a => 1], 1, null, 'manual', $n);
    registrar_pago_nota($id, '20', $t, date('Y-m-d'), 6);
    $admin2 = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = 6');
    cancelar_venta($id, $admin2, 'EL CLIENTE YA NO QUISO');

    $act = array_column(actividad_por_usuario(date('Y-m-d'), date('Y-m-d')), null, 'id');
    igual(1, $act[1]['col']['Ventas y notas'], 'El usuario 1 registró una nota');
    igual(1, $act[6]['col']['Pagos'], 'Admin Dos registró un pago');
    igual(1, $act[6]['col']['Canceladas'], 'Admin Dos canceló una');
    $h = filas("SELECT tipo, usuario_id, detalle FROM bitacora WHERE entidad = 'venta' AND entidad_id = ? ORDER BY id", [$id]);
    igual(['venta_alta', 'nota_pago', 'venta_cancelada'], array_column($h, 'tipo'), 'Historial de la nota en orden');
    igual([1, 6, 6], array_map('intval', array_column($h, 'usuario_id')), 'Cada acción con su usuario');
    afirmar(str_contains($h[2]['detalle'], 'Admin Dos canceló la nota'), 'El detalle dice quién canceló la nota');
    igual('?p=venta&id=' . $id, liga_entidad_bitacora('venta', $id), 'Liga a la nota desde la bitácora');
});
