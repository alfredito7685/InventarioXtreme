<?php
// Vistas por rol: administrador principal, nombres de etapas y avisos por Telegram a los administradores.
declare(strict_types=1);

prueba('40 · Administrador principal: solo él crea o cambia administradores y puede pasar su cargo', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (6, 'ADMIN DOS', 'admin2', 'x', 'admin', 1)");
    igual(1, admin_principal_id(), 'Sin ajuste, el principal es el admin más antiguo (no Integraciones)');
    afirmar(!es_admin_principal(6), 'El admin 6 no es principal');
    $admin2 = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = 6');
    $principal = como('admin');
    $nuevo = fn(string $usr, string $rol) => ['nombre' => "CUENTA $usr", 'usuario' => $usr, 'rol' => $rol, 'pass' => 'contrasena-larga', 'activo' => '1'];

    falla(fn() => guardar_cuenta($nuevo('admin3', 'admin'), $admin2), 'Un admin no principal no crea administradores', 'administrador principal');
    $bod = guardar_cuenta($nuevo('bodega2', 'bodega'), $admin2);
    afirmar($bod > 0, 'Sí crea cuentas que no son de administrador');
    falla(fn() => guardar_cuenta(['id' => 1, 'nombre' => 'ADMIN PRUEBA', 'usuario' => 'admin', 'rol' => 'bodega', 'activo' => '1'], $admin2), 'No cambia a otro administrador', 'administrador principal');
    falla(fn() => guardar_cuenta(['id' => $bod, 'nombre' => 'X', 'usuario' => 'bodega2', 'rol' => 'admin', 'activo' => '1'], $admin2), 'No asciende a nadie a administrador', 'administrador principal');
    guardar_cuenta(['id' => 6, 'nombre' => 'ADMIN DOS PÉREZ', 'usuario' => 'admin2', 'rol' => 'admin', 'activo' => '1'], $admin2);
    igual('ADMIN DOS PÉREZ', valor('SELECT nombre FROM usuarios WHERE id = 6'), 'Cada admin edita sus propios datos');

    $id3 = guardar_cuenta($nuevo('admin3', 'admin'), $principal);
    igual('admin', valor('SELECT rol FROM usuarios WHERE id = ?', [$id3]), 'El principal sí crea administradores');
    falla(fn() => guardar_cuenta(['id' => 1, 'nombre' => 'ADMIN PRUEBA', 'usuario' => 'admin', 'rol' => 'compras', 'activo' => '1'], $principal), 'El principal no se quita el rol sin pasar el cargo', 'pasa ese cargo');
    falla(fn() => pasar_admin_principal(1, $admin2), 'Solo el principal pasa el cargo', 'Solo el administrador principal');
    pasar_admin_principal(6, $principal);
    olvidar_caches();
    afirmar(es_admin_principal(6) && !es_admin_principal(1), 'El cargo pasó al admin 6');
    igual('Administrador principal', nombre_rol(fila('SELECT id, rol FROM usuarios WHERE id = 6')), 'Se muestra como principal');
    falla(fn() => guardar_cuenta($nuevo('admin4', 'admin'), $principal), 'El anterior ya no crea administradores', 'administrador principal');
});

prueba('41 · Un solo juego de nombres para las etapas del pedido', function () {
    igual(['Por surtir', 'Por empacar', 'Por entregar', 'Entregado', 'Cancelado'], array_values(ESTADOS_VENTA), 'Nombres de las etapas');
    igual('Por empacar', etiqueta_estado_venta('surtida'), 'Surtida se muestra como Por empacar');
});

prueba('42 · Telegram: las alertas y avisos llegan solo a los administradores ligados; el token no se guarda', function () {
    $token = '123456789:' . str_repeat('A', 35);
    $GLOBALS['CONFIG']['telegram_bot_token'] = $token;
    $enviados = [];
    usar_transporte(function ($m, $url, $enc, $cuerpo) use (&$enviados) {
        $metodo = substr($url, strrpos($url, '/') + 1);
        $d = json_decode((string)$cuerpo, true) ?: [];
        if ($metodo === 'getUpdates') {
            return ['http' => 200, 'cuerpo' => json_encode(['ok' => true, 'result' => [
                ['update_id' => 1, 'message' => ['text' => '/start OTRO', 'chat' => ['id' => 111]]],
                ['update_id' => 2, 'message' => ['text' => '/start INVCODIGO1', 'chat' => ['id' => 555]]],
            ]])];
        }
        if ($metodo === 'sendMessage') $enviados[] = $d;
        return ['http' => 200, 'cuerpo' => json_encode(['ok' => true, 'result' => ['username' => 'bot_prueba']])];
    });
    try {
        falla(fn() => telegram_ligar(como('admin'), 'INVNOEXISTE'), 'Sin el código no se liga', 'Todavía no llega');
        telegram_ligar(como('admin'), 'INVCODIGO1');
        igual('555', telegram_chat_de(1), 'Se ligó el chat que mandó el código');
        q("UPDATE usuarios SET telegram_chat_id = '999' WHERE id = 3");   // un usuario de bodega con chat: no recibe
        igual(['555'], chats_telegram_admins(), 'Solo administradores');

        $a = producto_prueba('TG1', 0);
        q("INSERT INTO reglas_alerta (nombre, tipo, roles, canales) VALUES ('AGOTADO TG', 'agotado', 'admin', 'telegram')");
        q('INSERT INTO alertas (regla_id, producto_id, mensaje) VALUES (?, ?, ?)', [(int)db()->lastInsertId(), $a, 'SE AGOTÓ']);
        $enviados = [];
        notificar_alertas_pendientes();
        igual(1, count($enviados), 'Un mensaje con las alertas nuevas');
        igual('555', (string)$enviados[0]['chat_id'], 'Al chat del administrador');
        afirmar(str_contains($enviados[0]['text'], 'SE AGOTÓ'), 'Con el texto de la alerta');

        $enviados = [];
        avisar_admins('CUENTA POR REAUTORIZAR', 'Vuelve a conectar la cuenta 3.');
        igual(1, count($enviados), 'Los avisos urgentes también llegan por Telegram');
        igual(0, (int)valor('SELECT COUNT(*) FROM bitacora WHERE detalle LIKE ?', ['%' . $token . '%']), 'El token no queda en la bitácora');
        igual(0, (int)valor('SELECT COUNT(*) FROM ajustes_app WHERE valor LIKE ?', ['%AAAAAAAAAA%']), 'Ni en los ajustes');
    } finally {
        unset($GLOBALS['CONFIG']['telegram_bot_token']);
        usar_transporte(null);
    }
});

prueba('43 · Menú de 5 botones por rol, etiqueta "Admin" y viñeta de actividad del principal', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (6, 'LUIS PÉREZ', 'luis', 'x', 'admin', 1)");
    $admin = como('admin');
    igual(['inicio', 'escanear', 'pedidos', 'productos', 'full', 'reportes'], array_keys(botones_menu()), 'El administrador ve todos los botones');
    igual('Admin', etiqueta_usuario($admin), 'El principal es "Admin"');
    igual('Admin LUIS', etiqueta_usuario(fila('SELECT id, nombre, rol FROM usuarios WHERE id = 6')), 'Los demás administradores: "Admin" y su nombre');
    igual(['entrada', 'salida', 'devolucion', 'danado', 'ajuste', 'chequeo', 'conteo'], array_column(modos_escanear(), 'clave'), 'Escanear: los 7 botones en orden');

    como('bodega');
    igual(['inicio', 'escanear', 'pedidos', 'productos'], array_keys(botones_menu()), 'Bodega: sin Reportes');
    igual(['entrada', 'devolucion', 'danado', 'chequeo', 'conteo'], array_column(modos_escanear(), 'clave'), 'Bodega no hace salidas manuales ni ajustes');
    afirmar(!puede('costos') && !puede('compras') && !puede('ajuste'), 'Bodega no ve precios, compras ni ajustes');
    como('paqueteria');
    igual(['inicio', 'pedidos', 'productos'], array_keys(botones_menu()), 'Paquetería: sin Escanear, Full ni Reportes');
    afirmar(!puede('full_preparar') && !puede('entrada') && !puede('costos'), 'Paquetería no hace Full; sin entradas ni precios');
    $titulos = array_column(botones_rol(['pendiente_surtir' => 0, 'surtida' => 2, 'empacada' => 1]), 0);
    igual(['Por empacar', 'Por entregar', 'Buscar producto'], $titulos, 'Inicio de paquetería: sus botones grandes');

    // Viñeta: lo que hacen los demás (no las entradas al sistema) cuenta hasta que el principal lo revisa.
    bitacora('acceso', 'BODEGA ENTRÓ', 'usuario', 3, 3);
    bitacora('venta_cancelada', 'BODEGA CANCELÓ ALGO', 'venta', 1, 3);
    bitacora('producto_cambio', 'LUIS CAMBIÓ UN PRODUCTO', 'producto', 1, 6);
    como('admin');
    bitacora('producto_cambio', 'EL PRINCIPAL CAMBIÓ ALGO', 'producto', 1, 1);
    $act = actividad_nueva();
    igual(2, $act['total'], 'Cuenta lo de bodega y del otro admin, no sus propias acciones ni las entradas');
    igual([3 => 1, 6 => 1], nuevas_por_usuario(), 'Por usuario');
    marcar_actividad_vista();
    igual(0, actividad_nueva()['total'], 'Al revisarlo queda en 0');
    bitacora('producto_cambio', 'OTRA', 'producto', 1, 6);
    igual(1, actividad_nueva()['total'], 'Lo nuevo vuelve a contar');
    como('bodega');
    igual(0, actividad_nueva()['total'], 'Solo el principal tiene viñeta');
});

prueba('44 · Reportes: cifras con filtros, margen, top con utilidad y periodo de un año', function () {
    como('admin');
    $a = producto_prueba('R1', 20, ['costo' => 60.0, 'precio' => 100.0]);
    $b = producto_prueba('R2', 20, ['costo' => 150.0, 'precio' => 200.0]);
    venta_prueba([$a => 3]);                       // WhatsApp (canal 2)
    venta_prueba([$b => 1], ['canal_id' => 3, 'numero_venta' => 'W-1']);
    $hoy = date('Y-m-d');
    $man = date('Y-m-d', strtotime('+1 day'));
    $todo = ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0];
    $c = cifras_reporte($hoy, $man, $todo);
    igual([2, 4, 500.0, 170.0], [$c['ventas'], $c['piezas'], $c['dinero'], $c['utilidad']], 'Ventas, piezas, dinero y utilidad');
    igual(34.0, round($c['margen'], 1), 'Margen = utilidad / ventas');
    $w = cifras_reporte($hoy, $man, ['canal' => 2] + $todo);
    igual([1, 3, 120.0], [$w['ventas'], $w['piezas'], $w['utilidad']], 'Filtrado por canal');
    $top = top_reporte($hoy, $man, $todo);
    igual([$a, 3, 120.0], [(int)$top[0]['id'], (int)$top[0]['piezas'], (float)$top[0]['utilidad']], 'Top con piezas y utilidad');
    $canales = canales_reporte($hoy, $man, $todo);
    igual(100.0, round(array_sum(array_column($canales, 'pct')), 1), 'Los porcentajes por canal suman 100');
    igual('+50% vs nov', str_replace('▲ ', '', comparar_reporte(150, 100, 'nov')['texto']), 'Comparación corta');
    igual('baja', comparar_reporte(10, 5, 'nov', 'pct', true)['tono'], 'Más devoluciones es malo');
    igual('+2.5 pts vs nov', comparar_reporte(32.5, 30.0, 'nov', 'pts')['texto'], 'Margen en puntos');
    $r = rango_periodo('anio', $hoy);
    igual([date('Y') . '-01-01', (date('Y') + 1) . '-01-01'], [$r['inicio'], $r['fin']], 'El año va de enero a enero');
    igual(12, count(serie_reporte($r, $todo)), 'La gráfica del año va por mes');
    igual(4, array_sum(array_column(serie_reporte($r, $todo), 'vendidas')), 'Con lo vendido');
    $sm = sin_movimiento_reporte(60);
    igual(2, $sm['productos'], 'Sin salidas en 60 días (vender no es surtir: aún no sale de bodega)');
});

prueba('45 · Por resurtir: ritmo de venta en bloque igual al de cada producto', function () {
    como('admin');
    $a = producto_prueba('RS1', 30, ['stock_min' => 50]);
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'salida', 'cantidad' => 12]], 1);
    $uno = ritmo_venta($a);
    $bloque = ritmos_venta([$a])[$a];
    $reab = max(1, (int)ajuste_app('dias_reabasto', 30));
    igual($uno['sugerido'], (int)ceil($bloque['prom'] * $reab * 1.2), 'El mínimo sugerido sale igual');
    igual([], ritmos_venta([]), 'Sin productos, sin consulta');
});

prueba('46 · Full: rol propio y análisis por modelo (SKU) con mínimos por cuenta', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (7, 'ANA FULL', 'anafull', 'x', 'full', 1)");
    $GLOBALS['__usuario_api'] = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = 7');
    igual(['inicio', 'escanear', 'productos', 'full'], array_keys(botones_menu()), 'Full: su sección, chequeo y buscar productos');
    afirmar(!puede('costos') && !puede('ventas_validar') && !puede('ajuste') && puede('full_planear'), 'Full no ve precios, pedidos ni ajustes');

    $admin = como('admin');
    q("INSERT INTO cuentas_ml (id, alias) VALUES (21, 'CUENTA A'), (22, 'CUENTA B')");
    $a = producto_prueba('FS1', 50);
    q("INSERT INTO publicaciones (origen, cuenta_ml_id, externo_id, producto_id, logistica, inventory_id, titulo)
       VALUES ('ml', 21, 'MLM1', ?, 'fulfillment', 'INV1', 'X'), ('ml', 22, 'MLM2', ?, 'drop_off', NULL, 'Y')", [$a, $a]);
    $pub = (int)valor("SELECT id FROM publicaciones WHERE externo_id = 'MLM1'");
    q("INSERT INTO stock_full (publicacion_id, cuenta_ml_id, producto_id, inventory_id, disponible, actualizado) VALUES (?, 21, ?, 'INV1', 6, NOW())", [$pub, $a]);
    $v = venta_prueba([$a => 30], ['canal_id' => 1, 'cuenta_ml_id' => 21, 'numero_venta' => 'ML-1']);
    q('UPDATE ventas SET es_full = 1 WHERE id = ?', [$v]);
    venta_prueba([$a => 3], ['canal_id' => 1, 'cuenta_ml_id' => 22, 'numero_venta' => 'ML-2']);

    $p = fila('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [$a]);
    $c = array_column(analisis_modelo($p)['cuentas'], null, 'id');
    igual([6, 30, 30], [$c[21]['full'], $c[21]['v30'], $c[21]['f30']], 'Cuenta A: en Full y vendidas');
    igual(56, $c[21]['minimo_sugerido'], 'Mínimo sugerido = venta diaria en Full × (10 + 3)');
    igual(123, $c[21]['enviar'], 'Enviar = 30 días de venta − lo que hay');
    afirmar($c[21]['alerta'], 'Le alcanza para menos de 13 días: alerta');
    igual([false, 3, null], [$c[22]['es_full'], $c[22]['v30'], $c[22]['minimo_sugerido']], 'Cuenta B sin Full: solo ventas');
    igual(1, aplicar_minimos_full($p, $admin), 'Se aplica el mínimo a la publicación Full');
    igual(56, (int)valor('SELECT minimo_full FROM stock_full WHERE publicacion_id = ?', [$pub]), 'Queda guardado');
    igual(0, aplicar_minimos_full($p, $admin), 'Repetirlo no cambia nada');
    igual($a, (int)modelo_por_codigo('mlm1')[0]['id'], 'Se encuentra por número de publicación');
});
