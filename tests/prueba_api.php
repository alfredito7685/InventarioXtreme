<?php
// API interna (7.9): llaves, límite por minuto, permisos, idempotencia y que use las mismas reglas que las pantallas.
declare(strict_types=1);

/** Llama una ruta de la API como si llegara por HTTP (sin el exit de api_responder). Regresa [http, datos] o [http, codigo de error]. */
function llamar_api(?string $llave, string $metodo, string $ruta, array $cuerpo = [], array $get = []): array
{
    unset($GLOBALS['__usuario_api']);
    $_GET = $get;
    $_SERVER['HTTP_AUTHORIZATION'] = $llave !== null ? "Bearer $llave" : '';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $GLOBALS['__api_cuerpo'] = $cuerpo;   // api_cuerpo() lo toma de aquí en línea de comandos
    try {
        api_autenticar();
        return api_ruta($metodo, array_values(array_filter(explode('/', trim($ruta, '/')), 'strlen')));
    } catch (Throwable $ex) {
        [$http, $codigo] = api_error_de($ex);
        return [$http, $codigo];
    } finally {
        unset($GLOBALS['__api_cuerpo']);
        como('admin');
    }
}

prueba('API · llave: sin llave 401, en la URL 400, revocada 401, límite de 60 por minuto 429', function () {
    $admin = como('admin');
    $llave = crear_llave_api('Sistema de prueba', ['consultar'], $admin);
    afirmar(str_starts_with($llave, 'ixk_'), 'Formato de la llave');
    afirmar(!valor('SELECT 1 FROM llaves_api WHERE hash = ? OR prefijo = ?', [$llave, $llave]), 'La llave no se guarda en claro');
    producto_prueba('A1', 3);
    igual(401, llamar_api(null, 'GET', 'productos')[0], 'Sin llave');
    igual(401, llamar_api('ixk_' . str_repeat('0', 48), 'GET', 'productos')[0], 'Llave inventada');
    igual(400, llamar_api($llave, 'GET', 'productos', [], ['llave' => $llave])[0], 'Llave en la URL');
    igual(200, llamar_api($llave, 'GET', 'productos')[0], 'Con llave');
    for ($i = 0; $i < 59; $i++) llamar_api($llave, 'GET', 'productos/buscar', [], ['codigo' => 'A1']);
    igual(429, llamar_api($llave, 'GET', 'productos')[0], 'La petición 61 del minuto');
    revocar_llave_api((int)valor('SELECT id FROM llaves_api'), $admin);
    q('DELETE FROM api_uso');
    igual(401, llamar_api($llave, 'GET', 'productos')[0], 'Revocada');
});

prueba('API · permisos: una llave de consulta recibe 403 al escribir; todo lo escrito queda con su nombre', function () {
    $admin = como('admin');
    $consulta = crear_llave_api('Solo consulta', ['consultar'], $admin);
    $escribe = crear_llave_api('Almacén externo', ['consultar', 'movimientos', 'productos'], $admin);
    $a = producto_prueba('A1', 3);
    igual(403, llamar_api($consulta, 'POST', 'movimientos', ['tipo' => 'entrada', 'producto_id' => $a, 'cantidad' => 2])[0], 'Consulta no registra');
    igual(403, llamar_api($consulta, 'POST', 'productos', ['nombre' => 'Nuevo'])[0], 'Consulta no da de alta');
    igual(403, llamar_api($escribe, 'POST', 'movimientos', ['tipo' => 'ajuste', 'producto_id' => $a, 'cantidad' => 9, 'motivo' => 'x'])[0], 'Sin permiso de correcciones');
    igual(403, llamar_api($escribe, 'GET', 'bitacora')[0], 'Sin permiso de bitácora');
    $uuid = uuid_v4();
    [$h1] = llamar_api($escribe, 'POST', 'movimientos', ['tipo' => 'entrada', 'producto_id' => $a, 'cantidad' => 2, 'id_cliente' => $uuid]);
    [$h2, $r2] = llamar_api($escribe, 'POST', 'movimientos', ['tipo' => 'entrada', 'producto_id' => $a, 'cantidad' => 2, 'id_cliente' => $uuid]);
    igual([201, 200], [$h1, $h2], 'Primera 201, repetida 200');
    afirmar($r2['repetido'] === true, 'La repetida lo dice');
    igual(5, (int)stock_de($a)['stock'], 'Entró una sola vez');
    igual(2, (int)valor("SELECT usuario_id FROM movimientos WHERE tipo = 'entrada' ORDER BY id DESC LIMIT 1"), 'Firmado por el usuario Integraciones');
    igual(422, llamar_api($escribe, 'POST', 'movimientos', ['tipo' => 'danado', 'producto_id' => $a, 'cantidad' => 50, 'motivo' => 'Golpeado'])[0], 'Regla de negocio: no hay piezas');
    [$h, $r] = llamar_api($escribe, 'POST', 'productos', ['nombre' => 'Producto por API', 'sku' => 'API-1', 'codigos' => ['upc' => '7501234567893']]);
    igual(201, $h, 'Alta por API');
    igual(0, $r['producto']['existencia'], 'Nace con existencia 0');
    igual(409, llamar_api($escribe, 'POST', 'productos', ['nombre' => 'Otro', 'sku' => 'API-1'])[0], 'SKU repetido: 409');
    [$h, $r] = llamar_api($escribe, 'PATCH', 'productos/' . $r['producto']['id'], ['stock_min' => 4]);
    igual([200, 4], [$h, $r['producto']['minimo']], 'Edición parcial');
    igual(404, llamar_api($escribe, 'GET', 'productos/99999')[0], 'Producto que no existe');
    igual(404, llamar_api($escribe, 'GET', 'no-existe')[0], 'Ruta que no existe');
});

prueba('API · ciclo de una venta: registrar, escanear, surtir, empacar y despachar con las mismas reglas', function () {
    $admin = como('admin');
    $llave = crear_llave_api('Página propia', ['consultar', 'ventas', 'ventas_proceso'], $admin);
    $a = producto_prueba('A1', 3);
    [$h, $r] = llamar_api($llave, 'POST', 'ventas', ['canal_id' => 3, 'numero_venta' => 'P-9', 'vendedor_id' => 1, 'partidas' => [['producto_id' => $a, 'cantidad' => 2]]]);
    igual(201, $h, 'Registrada');
    $id = $r['venta']['id'];
    igual(409, llamar_api($llave, 'POST', "ventas/$id/empacar")[0], 'No se empaca sin surtir');
    igual('no_encontrado', llamar_api($llave, 'POST', "ventas/$id/escaneos", ['codigo' => 'NADA'])[1]['resultado']['resultado'], 'Código desconocido');
    llamar_api($llave, 'POST', "ventas/$id/escaneos", ['codigo' => 'A1']);
    llamar_api($llave, 'POST', "ventas/$id/escaneos", ['codigo' => 'A1']);
    igual(200, llamar_api($llave, 'POST', "ventas/$id/surtir")[0], 'Surtida');
    igual(200, llamar_api($llave, 'POST', "ventas/$id/empacar")[0], 'Empacada');
    [$h, $r] = llamar_api($llave, 'POST', "ventas/$id/despachar", ['paqueteria_id' => 1, 'guia' => 'G-1']);
    igual([200, 'despachada'], [$h, $r['venta']['estado']], 'Despachada');
    igual(403, llamar_api($llave, 'POST', "ventas/$id/cancelar", ['motivo' => 'x'])[0], 'Sin permiso de cancelar');
    igual(1, (int)stock_de($a)['stock'], 'Salieron 2');
});
