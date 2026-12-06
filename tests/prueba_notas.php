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
    $a = producto_prueba('NA1', 10, ['precio' => 500.0]);
    $b = producto_prueba('NB1', 4, ['precio' => 80.0]);
    $c = cliente_prueba('FERRETERÍA EL CLAVO', ['direccion_envio' => 'BODEGA NORTE 5']);
    $partidas = [$a => 2, $b => 3];
    $linea = linea_prueba();
    $post = ['linea_venta_id' => (string)$linea, 'precios' => [$a => '450.00', $b => '80'], 'condiciones' => 'CONTADO', 'envio_via' => 'RECOGE EN TIENDA',
             'costo_envio' => '150', 'descuento' => '100', 'iva_tasa' => '16', 'anticipo' => '500'];
    $nota = datos_nota_de_formulario($post, $partidas, $c);
    $id = registrar_venta(datos_venta_nota(), $partidas, 1, null, 'manual', $nota);
    $v = venta($id);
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

    // Editar: cambia precio y cantidad; lo apartado se ajusta y queda en la bitácora.
    $nuevas = [$a => 1, $b => 3];
    $nota2 = datos_nota_de_formulario(['precios' => [$a => '470', $b => '80'], 'iva_tasa' => '0'] + $post, $nuevas, cliente((int)$c['id']));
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
    igual(250.0, $r['tarjeta']['BBVA ·· 1234']['pagado'], 'Pagos recibidos en la tarjeta 1234');
    igual(0.0, $r['tarjeta']['SIN PAGO REGISTRADO']['pagado'], 'Notas sin pago');
    igual('ANA', array_key_first($r['vendedor']), 'El que más vendió va primero');
});
