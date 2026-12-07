<?php
// Pruebas 1 a 14 de la sección 8: ventas, apartado, escaneo, kits, cancelaciones, devoluciones,
// id_cliente, sesiones, permisos por URL, métricas, existencias negativas, API idempotente y conteo físico.
declare(strict_types=1);

prueba('01 · Registrar aparta y da folios consecutivos sin huecos con 2 ventas al mismo tiempo', function () {
    $a = producto_prueba('A1', 10);
    $v = venta_prueba([$a => 2]);
    igual(2, (int)stock_de($a)['reservado'], 'La venta aparta 2');
    igual('V-00001', valor('SELECT folio FROM ventas WHERE id = ?', [$v]), 'Primer folio');
    $t = (string)(microtime(true) + 1.0);
    $r = en_paralelo([['venta', $a, 1, $t], ['venta', $a, 1, $t], ['venta', $a, 1, $t]]);
    $folios = array_map(fn($x) => substr($x, 0, 7), $r);
    sort($folios);
    igual(['V-00002', 'V-00003', 'V-00004'], $folios, 'Folios de los procesos simultáneos (' . implode(' / ', $r) . ')');
    igual(5, (int)stock_de($a)['reservado'], 'Apartado total');
});

prueba('02 · Escanear un producto que no va en la venta no suma y queda en chequeos', function () {
    $a = producto_prueba('A1', 5);
    $b = producto_prueba('B1', 5);
    $v = venta_prueba([$a => 1]);
    $r = escanear_en_venta($v, 'B1', null, 1);
    igual('no_va', $r['resultado'], 'Resultado del escaneo');
    igual(0, (int)valor('SELECT escaneadas FROM venta_avance WHERE venta_id = ?', [$v]), 'No suma');
    igual(1, (int)valor("SELECT COUNT(*) FROM chequeos WHERE venta_id = ? AND resultado = 'no_coincide' AND producto_id = ?", [$v, $b]), 'Queda en chequeos');
});

prueba('03 · Confirmar la salida descuenta el stock exacto (por pieza en un kit) y libera lo apartado', function () {
    $a = producto_prueba('PA', 10);
    $b = producto_prueba('PB', 10);
    $kit = producto_prueba('KIT', 0, ['piezas' => [$a => 2, $b => 1]]);
    $v = venta_prueba([$kit => 2, $b => 1]);
    igual(['stock' => 10, 'reservado' => 4], array_map('intval', stock_de($a)), 'Kit aparta 2×2 de A');
    igual(['stock' => 10, 'reservado' => 3], array_map('intval', stock_de($b)), 'Aparta 2 de B por el kit + 1 suelta');
    escanear_todo($v);
    confirmar_salida_venta($v, como('admin'));
    igual(['stock' => 6, 'reservado' => 0], array_map('intval', stock_de($a)), 'A después de salir');
    igual(['stock' => 7, 'reservado' => 0], array_map('intval', stock_de($b)), 'B después de salir');
    // A solo viene del kit: su salida queda ligada al kit. B viene del kit y suelta: queda sin kit.
    igual($kit, (int)valor("SELECT kit_id FROM movimientos WHERE venta_id = ? AND tipo = 'salida' AND producto_id = ?", [$v, $a]), 'A sale ligada al kit');
    igual(null, valor("SELECT kit_id FROM movimientos WHERE venta_id = ? AND tipo = 'salida' AND producto_id = ?", [$v, $b]), 'B (kit + suelta) sale sin kit');
});

prueba('04 · Cancelar una venta surtida regresa el stock con devoluciones por cancelación', function () {
    $a = producto_prueba('A1', 5);
    $v = venta_prueba([$a => 3]);
    escanear_todo($v);
    confirmar_salida_venta($v, como('admin'));
    igual(2, (int)stock_de($a)['stock'], 'Salieron 3');
    cancelar_venta($v, como('admin'), 'El cliente se arrepintió');
    igual(5, (int)stock_de($a)['stock'], 'Regresan las 3');
    igual(3, (int)valor("SELECT SUM(cantidad) FROM movimientos WHERE venta_id = ? AND tipo = 'devolucion' AND por_cancelacion = 1", [$v]), 'Devolución por cancelación');
    igual('cancelada', valor('SELECT estado FROM ventas WHERE id = ?', [$v]), 'Estado');
});

prueba('05 · Una devolución en mal estado deja el disponible igual y crea los dos movimientos ligados', function () {
    $a = producto_prueba('A1', 4);
    $movs = registrar_movimientos([
        ['producto_id' => $a, 'tipo' => 'devolucion', 'cantidad' => 2, 'referencia' => 'Cliente'],
        ['producto_id' => $a, 'tipo' => 'danado', 'cantidad' => 2, 'motivo' => 'Golpeado', 'nota' => 'De una devolución', 'ligar_anterior' => true],
    ], 1);
    igual(4, (int)stock_de($a)['stock'], 'Disponible sin cambio');
    igual(2, count($movs), 'Dos movimientos');
    igual((int)$movs[0]['id'], (int)valor('SELECT origen_id FROM movimientos WHERE id = ?', [$movs[1]['id']]), 'El dañado apunta a la devolución');
});

prueba('06 · Un id_cliente repetido no duplica movimientos ni ventas', function () {
    $a = producto_prueba('A1', 10);
    $uuid = uuid_v4();
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 3]], 1, $uuid);
    $otra = registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 3]], 1, $uuid);
    igual(13, (int)stock_de($a)['stock'], 'Solo una entrada');
    afirmar(!empty($otra[0]['repetido']), 'La segunda dice que es repetida');
    $u2 = uuid_v4();
    $v1 = venta_prueba([$a => 1], ['id_cliente' => $u2]);
    $v2 = venta_prueba([$a => 1], ['id_cliente' => $u2]);
    igual($v1, $v2, 'La misma venta');
    igual(1, (int)stock_de($a)['reservado'], 'Aparta una sola vez');
});

prueba('07 · Una sesión cerrada desde Seguridad deja de funcionar en la siguiente petición', function () {
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    session_cache_limiter('');
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    unset($GLOBALS['__usuario_api']);
    abrir_sesion_registrada(3);
    validar_sesion_registrada(true);
    igual(3, (int)($_SESSION['uid'] ?? 0), 'La sesión vale');
    afirmar(cerrar_sesion_registrada((string)sesion_actual_id(), 1), 'El admin la cierra');
    validar_sesion_registrada(true);
    igual(0, (int)($_SESSION['uid'] ?? 0), 'En la siguiente petición ya no hay usuario');
    $_SESSION = [];
    session_write_close();
    como('admin');
});

prueba('08 · Un rol sin permiso recibe 403 en cada pantalla, probado directo por URL', function () {
    $pantallas = [
        ['alertas', 'GET', ['alertas']], ['reglas', 'GET', ['reglas']], ['sugeridos', 'GET', ['sugeridos']], ['historial', 'GET', ['historial']],
        ['importar', 'GET', ['importar']], ['compras', 'GET', ['compras']], ['conteo', 'GET', ['conteo']], ['usuarios', 'GET', ['cuentas']],
        ['seguridad', 'GET', ['seguridad']], ['configuracion', 'GET', ['configuracion']], ['full', 'GET', ['full_planear', 'full_preparar']], ['full_sku', 'GET', ['full_planear', 'full_preparar']],
        ['integraciones', 'GET', ['integraciones', 'ligar_publicaciones']], ['ml_callback', 'GET', ['integraciones']], ['listas', 'GET', ['listas']],
        ['resurtir', 'GET', ['resurtir']], ['venta_nueva', 'GET', ['ventas_registrar']], ['venta_validar', 'GET', ['ventas_validar']],
        ['entradas', 'GET', ['entrada']], ['devoluciones', 'GET', ['devolucion']], ['danados', 'GET', ['danado']],
        ['api_venta_avance', 'GET', ['ventas_validar']], ['api_venta_referencia', 'GET', ['devolucion']], ['api_orden_compra', 'GET', ['entrada']],
        ['api_codigo_libre', 'GET', ['editar_producto']],
        ['reportes', 'GET', ['dashboard']], ['escanear', 'GET', ['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'danado', 'conteo']],
        ['notas', 'GET', ['ventas_registrar']], ['nota_nueva', 'GET', ['ventas_registrar']], ['clientes', 'GET', ['ventas_registrar']],
        ['guias', 'GET', ['ventas_empacar_despachar']], ['posventa', 'GET', ['posventa']], ['evidencia', 'GET', ['posventa']],
        ['preguntas', 'GET', ['preguntas']], ['cuentas_ml', 'GET', ['dashboard']], ['conversion', 'GET', ['dashboard']],
        ['telegram', 'GET', ['integraciones']], ['telegram', 'POST', ['integraciones'], ['accion=ajustes', 'dias=5']],
        ['integraciones', 'POST', ['integraciones'], ['accion=llave_crear', 'nombre=x', 'permisos[]=consultar']],
    ];
    $trabajos = [];
    foreach ($pantallas as $i => $x) {
        foreach (['compras', 'bodega', 'paqueteria'] as $rol) {
            if (array_intersect($x[2], PERMISOS[$rol])) continue;
            $trabajos["$rol · {$x[1]} ?p={$x[0]}"] = array_merge(['pagina', $rol, $x[0], $x[1]], $x[3] ?? []);
        }
    }
    $fallos = [];
    foreach (array_chunk($trabajos, 8, true) as $grupo) {
        foreach (en_paralelo($grupo) as $k => $salida) if (!str_contains($salida, 'HTTP:403')) $fallos[] = "$k → " . mb_substr($salida, -80);
    }
    igual([], $fallos, 'Pantallas que no respondieron 403');
    igual(0, (int)valor('SELECT COUNT(*) FROM llaves_api'), 'No se creó ninguna llave');
});

prueba('09 · Las métricas del panel cuadran con el historial y no cuentan canceladas ni devoluciones por cancelación', function () {
    $a = producto_prueba('A1', 20);
    $v1 = venta_prueba([$a => 2]);
    $v2 = venta_prueba([$a => 3]);
    $v3 = venta_prueba([$a => 4]);
    foreach ([$v1, $v2, $v3] as $v) { escanear_todo($v); confirmar_salida_venta($v, como('admin')); }
    cancelar_venta($v3, como('admin'), 'Prueba');
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'devolucion', 'cantidad' => 1]], 1);
    $hoy = date('Y-m-d');
    $m = metricas_periodo($hoy, date('Y-m-d', strtotime('+1 day')));
    igual(2, $m['ventas'], 'Ventas sin la cancelada');
    igual(5, $m['vendidas'], 'Piezas vendidas sin la cancelada');
    igual(1, $m['devoluciones'], 'Devoluciones sin las de cancelación');
    igual((int)valor("SELECT SUM(cantidad) FROM movimientos WHERE tipo = 'entrada' AND DATE(creado) = ?", [$hoy]), $m['entraron'], 'Entradas = historial');
    igual((int)-valor("SELECT SUM(cantidad) FROM movimientos WHERE tipo = 'salida' AND venta_id IS NOT NULL AND DATE(creado) = ?", [$hoy]), $m['salieron'], 'Salidas = historial');
});

prueba('10 · Una salida o un dañado que dejaría existencia negativa se rechaza sin dejar rastro', function () {
    $a = producto_prueba('A1', 3);
    $b = producto_prueba('B1', 1);
    $antes = (int)valor('SELECT COUNT(*) FROM movimientos');
    falla(fn() => registrar_movimientos([
        ['producto_id' => $a, 'tipo' => 'salida', 'cantidad' => 2],
        ['producto_id' => $b, 'tipo' => 'danado', 'cantidad' => 2, 'motivo' => 'Golpeado'],
    ], 1), 'Debe rechazarse');
    igual($antes, (int)valor('SELECT COUNT(*) FROM movimientos'), 'Sin movimientos parciales');
    igual(3, (int)stock_de($a)['stock'], 'A sin cambio');
    igual(1, (int)stock_de($b)['stock'], 'B sin cambio');
});

prueba('11 · Una venta despachada no se puede cancelar, ni por pantalla ni por API', function () {
    $a = producto_prueba('A1', 3);
    $v = venta_prueba([$a => 1]);
    escanear_todo($v);
    confirmar_salida_venta($v, como('admin'));
    marcar_empacada($v, como('admin'));
    marcar_despachada($v, como('admin'), 1, 'GUIA1');
    falla(fn() => cancelar_venta($v, como('admin'), 'No'), 'Por pantalla');
    como_api(['ventas_cancelar']);
    try {
        api_venta_accion($v, 'cancelar', ['motivo' => 'No']);
        throw new FalloPrueba('La API la canceló');
    } catch (ErrorApi $ex) {
        igual(409, $ex->http, 'La API responde 409');
    }
    igual('despachada', valor('SELECT estado FROM ventas WHERE id = ?', [$v]), 'Sigue despachada');
});

prueba('12 · El mismo pedido de la página enviado dos veces por la API regresa la misma venta (200)', function () {
    $a = producto_prueba('A1', 5);
    como_api(['ventas']);
    $pedido = ['canal_id' => 3, 'numero_venta' => 'WEB-1001', 'vendedor_id' => 1, 'partidas' => [['sku' => 'A1', 'cantidad' => 2]]];
    [$h1, $r1] = api_venta_registrar($pedido);
    [$h2, $r2] = api_venta_registrar($pedido);
    igual(201, $h1, 'Primera vez: 201');
    igual(200, $h2, 'Segunda vez: 200');
    igual($r1['venta']['id'], $r2['venta']['id'], 'La misma venta');
    igual(1, (int)valor("SELECT COUNT(*) FROM ventas WHERE numero_venta = 'WEB-1001'"), 'Una sola venta');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta una sola vez');
});

prueba('13 · verificar_existencias.php da 0 diferencias después de una mezcla de operaciones', function () {
    $a = producto_prueba('A1', 10);
    $b = producto_prueba('B1', 10);
    $kit = producto_prueba('K1', 0, ['piezas' => [$a => 1, $b => 2]]);
    $v1 = venta_prueba([$kit => 2]);
    $v2 = venta_prueba([$a => 1]);
    escanear_todo($v1);
    confirmar_salida_venta($v1, como('admin'));
    cancelar_venta($v1, como('admin'), 'Prueba');
    registrar_movimientos([['producto_id' => $b, 'tipo' => 'danado', 'cantidad' => 1, 'motivo' => 'Golpeado']], 1);
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'ajuste', 'cantidad' => 7, 'motivo' => 'Conteo']], 1);
    [$codigo, $texto] = verificar_existencias();
    igual(0, $codigo, "verificar_existencias.php:\n$texto");
});

prueba('14 · Aprobar un conteo físico crea exactamente las correcciones de las diferencias', function () {
    $a = producto_prueba('A1', 5);
    $b = producto_prueba('B1', 3);
    $c = producto_prueba('C1', 2);
    $conteo = iniciar_conteo(1, 3);
    contar_producto($conteo, $a, 5, true);   // igual
    contar_producto($conteo, $b, 1, true);   // faltan 2
    contar_producto($conteo, $c, 4, true);   // sobran 2
    enviar_conteo($conteo, 3, '');
    $r = aprobar_conteo($conteo, [], como('admin'));
    igual(2, $r['aplicadas'], 'Dos correcciones');
    igual(1, $r['sin_diferencia'], 'Uno sin diferencia');
    igual(2, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'ajuste' AND conteo_id = ?", [$conteo]), 'Solo dos movimientos de corrección');
    igual([5, 1, 4], [(int)stock_de($a)['stock'], (int)stock_de($b)['stock'], (int)stock_de($c)['stock']], 'Existencias finales');
});
