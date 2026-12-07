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
        guardar_ajuste('telegram_chat_3', '999');   // un usuario de bodega con chat: no recibe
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
