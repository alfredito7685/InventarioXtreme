<?php
// Pruebas 63 a 68: evidencias por Telegram (011), con el bot simulado (tests/simuladores/telegram_falso.php).
declare(strict_types=1);

/** Liga el chat a un usuario por el enlace profundo, como en la app. */
function tg_ligar_prueba(int $usuario_id, int $chat): void
{
    tgf_texto($chat, '/start LIGAR_' . telegram_crear_codigo($usuario_id, 'ligar'));
    correr_trabajadores();
}

/** Venta manual de un producto, para fotografiarla. Regresa [venta_id, folio]. */
function venta_tg_prueba(): array
{
    $a = producto_prueba('TG' . mt_rand(100, 999), 10);
    $id = venta_prueba([$a => 1]);
    return [$id, (string)valor('SELECT folio FROM ventas WHERE id = ?', [$id])];
}

prueba('63 · Webhook de Telegram: secreto incorrecto 403, update repetido una sola vez y chat no ligado recibe "privado" una vez', function () {
    tg_falso_iniciar();
    try {
        igual(403, tgf_update(['message' => tgf_msg(1, ['text' => 'hola'])], 'otro-secreto'), 'Secreto incorrecto');
        igual(403, tgf_update(['message' => tgf_msg(1, ['text' => 'hola'])], null), 'Sin encabezado');
        $GLOBALS['CONFIG']['telegram_webhook_secret'] = '';
        igual(403, tgf_update(['message' => tgf_msg(1, ['text' => 'hola'])], ''), 'Sin secreto en config.php todo se rechaza');
        $GLOBALS['CONFIG']['telegram_webhook_secret'] = TG_FALSO_SECRETO;
        igual(0, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE origen = 'telegram'"), 'Nada rechazado se guardó');

        $u = json_encode(['update_id' => 77, 'message' => tgf_msg(900, ['text' => 'hola'])]);
        for ($i = 0; $i < 3; $i++) igual(200, recibir_webhook_telegram(TG_FALSO_SECRETO, $u), 'Responde 200');
        igual(1, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE origen = 'telegram'"), 'El mismo update_id se guarda una vez');
        tgf_texto(900, 'otra vez');
        correr_trabajadores();
        igual(['Este bot es privado.'], tgf_mensajes(900), 'Al desconocido se le contesta una sola vez');
        igual(1, (int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'telegram' AND detalle LIKE '%chat 900%'"), 'El intento queda en la bitácora');
        igual(2, (int)valor('SELECT intentos FROM telegram_desconocidos WHERE chat_id = 900'), 'Cuenta los intentos');
        igual(0, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE origen = 'telegram' AND estado <> 'hecho'"), 'Todo procesado');
    } finally {
        tg_falso_terminar();
    }
});

prueba('64 · Ligar con /start LIGAR_: válido para cualquier rol, vencido o usado no sirve; un usuario desactivado deja de ser atendido', function () {
    tg_falso_iniciar();
    try {
        $codigo = telegram_crear_codigo(3, 'ligar');   // bodega
        tgf_texto(501, '/start LIGAR_' . $codigo);
        correr_trabajadores();
        igual('501', telegram_chat_de(3), 'Bodega quedó ligada');
        afirmar(str_contains(tgf_ultimo(501), 'quedó ligado'), 'Le confirma: ' . tgf_ultimo(501));
        tgf_texto(502, '/start LIGAR_' . $codigo);
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(502), 'ya no sirve'), 'Un código usado no sirve');
        igual('501', telegram_chat_de(3), 'Sigue con su chat');

        $vencido = telegram_crear_codigo(4, 'ligar');
        q('UPDATE telegram_codigos SET vence = NOW() - INTERVAL 1 MINUTE WHERE codigo = ?', [$vencido]);
        tgf_texto(503, '/start LIGAR_' . $vencido);
        correr_trabajadores();
        igual(null, telegram_chat_de(4), 'Un código vencido no liga');
        afirmar(str_contains(tgf_ultimo(503), 'ya no sirve'), 'Le avisa');

        tgf_texto(501, '/ayuda');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(501), 'Hola'), 'Un usuario ligado sí es atendido');
        q('UPDATE usuarios SET activo = 0 WHERE id = 3');
        tgf_texto(501, '/ayuda');
        correr_trabajadores();
        igual('Este bot es privado.', tgf_ultimo(501), 'Desactivado: deja de ser atendido');
        igual([], chats_telegram_admins(), 'Los avisos siguen siendo solo para administradores');
    } finally {
        tg_falso_terminar();
    }
});

prueba('65 · Flujo de fotos: por folio con botones, 3 fotos en orden, "Rehacer" reemplaza, "Saltar" y "Cancelar"; por enlace de la app', function () {
    tg_falso_iniciar();
    try {
        tg_ligar_prueba(3, 601);
        [$vid, $folio] = venta_tg_prueba();
        tgf_texto(601, mb_strtolower($folio));
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), "Pedido $folio"), 'Encontró el pedido por folio');
        tgf_boton(601, 'tg:etapa:empaque');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'Foto 1 de 3: la publicación'), 'Pide la foto 1');
        tgf_foto(601, 'F1');
        tgf_foto(601, 'F2');
        tgf_boton(601, 'tg:rehacer');
        tgf_foto(601, 'F2B');
        correr_trabajadores();
        igual('F2B', (string)valor("SELECT telegram_file_id FROM evidencias WHERE venta_id = ? AND etapa = 'empaque' AND paso = 'descripcion'", [$vid]), 'Rehacer reemplaza la anterior');
        igual('F1', (string)valor("SELECT telegram_file_id FROM evidencias WHERE venta_id = ? AND paso = 'publicacion'", [$vid]), 'Toma el tamaño más grande');
        igual([960, 1280, 98000], array_map('intval', array_values(fila("SELECT ancho, alto, bytes FROM evidencias WHERE venta_id = ? AND paso = 'publicacion'", [$vid]))), 'Con sus medidas');
        tgf_update(['message' => tgf_msg(601, ['document' => ['file_id' => 'F3DOC', 'mime_type' => 'image/jpeg', 'file_size' => 500000]])]);
        correr_trabajadores();
        igual("Listo: pedido $folio, empaque, 3 fotos.", tgf_ultimo(601), 'Resumen al terminar (imagen como archivo también vale)');
        igual(null, fila("SELECT * FROM telegram_sesiones WHERE chat_id = '601'") ?: null, 'La sesión se cerró');
        igual(3, (int)valor("SELECT COUNT(*) FROM evidencias WHERE venta_id = ? AND usuario_id = 3", [$vid]), '3 fotos de quien las mandó');

        // Por el botón de la app: enlace de un solo uso con venta y etapa.
        $codigo = telegram_crear_codigo(3, 'evidencia', ['venta_id' => $vid, 'etapa' => 'bajada']);
        tgf_texto(601, '/start EV_' . $codigo);
        tgf_boton(601, 'tg:saltar');
        tgf_foto(601, 'B2');
        tgf_boton(601, 'tg:cancelar');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'Cancelado'), 'Cancelar cierra la sesión');
        igual(['descripcion'], array_column(filas("SELECT paso FROM evidencias WHERE venta_id = ? AND etapa = 'bajada'", [$vid]), 'paso'), 'Saltó la 1 y guardó la 2');
        tgf_foto(601, 'SUELTA');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'Primero escribe'), 'Sin sesión, una foto pide el folio');
        tgf_texto(601, '/start EV_' . $codigo);
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'ya no sirve'), 'El enlace es de un solo uso');
        tg_ligar_prueba(4, 602);
        tgf_texto(602, '/start EV_' . telegram_crear_codigo(3, 'evidencia', ['venta_id' => $vid, 'etapa' => 'bajada']));
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(602), 'otra persona'), 'Un enlace de otra persona no sirve');

        tgf_texto(601, $folio);
        tgf_boton(601, 'tg:etapa:bajada');
        correr_trabajadores();
        q("UPDATE telegram_sesiones SET vence = NOW() - INTERVAL 1 MINUTE WHERE chat_id = '601'");
        tgf_foto(601, 'TARDE');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'Primero escribe'), 'La sesión vence a los 30 minutos sin actividad');
        tgf_texto(601, 'NOEXISTE-123');
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(601), 'No encontré'), 'Folio que no existe');
    } finally {
        tg_falso_terminar();
    }
});

prueba('66 · Foto de devolución: queda en devolucion_id, sale preseleccionada y se manda a ML como attachment (copia local)', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_ok', 'return_review_fail']);
    tg_falso_iniciar();
    try {
        tg_ligar_prueba(3, 701);
        tgf_texto(701, 'RET9');   // la guía del envío de regreso
        correr_trabajadores();
        afirmar(str_contains(tgf_ultimo(701), 'Devolución') && str_contains(tgf_ultimo(701), 'el paquete como llegó'), 'Por la guía de regreso abre la etapa devolución: ' . tgf_ultimo(701));
        tgf_foto(701, 'D1');
        tgf_boton(701, 'tg:cancelar');
        correr_trabajadores();
        $ev = fila("SELECT * FROM evidencias WHERE telegram_file_id = 'D1'");
        igual([$id, null, 'devolucion'], [(int)$ev['devolucion_id'], $ev['venta_id'], $ev['etapa']], 'Ligada a la devolución');
        $lista = evidencias_de_devolucion(fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]));
        igual('devolucion', $lista[0]['etapa'], 'Sale primero (preseleccionada en la ficha)');

        $err = revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R2', 'mensaje' => 'Golpe', 'evidencias' => [(int)$ev['id']]], [], usuario_integraciones());
        igual(null, $err, 'ML aceptó la revisión con la foto de Telegram');
        igual(['reason' => 'R2', 'message' => 'Golpe', 'attachments' => ['ml-1-' . basename((string)valor('SELECT ruta_local FROM evidencias WHERE id = ?', [(int)$ev['id']]))]],
            $GLOBALS['ml_falso']['revisiones']['6101'][0]['cuerpo'], 'Subió la foto de Telegram');
        $ruta = (string)valor('SELECT ruta_local FROM evidencias WHERE id = ?', [(int)$ev['id']]);
        afirmar(str_starts_with($ruta, CARPETA_EVIDENCIAS . '/') && is_file(BASE_DIR . '/' . $ruta), 'Quedó copia local para ML');
        @unlink(BASE_DIR . '/' . $ruta);
    } finally {
        tg_falso_terminar();
    }
});

prueba('67 · Control: indicador 6/6, filtro sin evidencia, exigir empaque, aviso diario, getFile en caché, copias solo con reclamo y su limpieza', function () {
    tg_falso_iniciar();
    try {
        tg_ligar_prueba(4, 801);
        [$v1, $f1] = venta_tg_prueba();
        [$v2, $f2] = venta_tg_prueba();
        foreach (['bajada', 'empaque'] as $et) {
            tgf_texto(801, $f1);
            tgf_boton(801, "tg:etapa:$et");
            foreach ([1, 2, 3] as $n) tgf_foto(801, "$et-$n");
        }
        correr_trabajadores();
        igual([$v1 => 6], conteo_evidencias([$v1, $v2]), 'Indicador: 6 de 6 y la otra sin fotos');

        q("UPDATE ventas SET estado = 'empacada' WHERE id IN (?, ?)", [$v1, $v2]);
        guardar_ajuste('exigir_evidencia_empaque', '1');
        falla(fn() => marcar_despachada($v2, como('paqueteria'), 1, ''), 'Sin fotos de empaque no se entrega', 'fotos de empaque');
        marcar_despachada($v1, como('paqueteria'), 1, '');
        guardar_ajuste('exigir_evidencia_empaque', '0');
        marcar_despachada($v2, como('paqueteria'), 1, '');
        como('admin');
        $_GET = ['estado' => 'despachada', 'evidencia' => 'incompleta'];
        [$w, $par] = filtros_ventas('despachada');
        igual([$v2], array_map('intval', array_column(filas("SELECT v.id FROM ventas v WHERE $w", $par), 'id')), 'Filtro: entregados sin evidencia completa');
        $_GET = [];

        q('UPDATE ventas SET despachada = NOW() - INTERVAL 1 DAY');
        $GLOBALS['tg_falso']['enviados'] = [];
        q("UPDATE usuarios SET telegram_chat_id = '1001' WHERE id = 1");
        igual(1, avisar_evidencia_incompleta(), 'Aviso diario con un pedido');
        afirmar(str_contains(tgf_ultimo(1001), $f2) && !str_contains(tgf_ultimo(1001), $f1), 'Solo el incompleto: ' . tgf_ultimo(1001));
        igual(0, avisar_evidencia_incompleta(), 'Una sola vez al día');

        $e = fila("SELECT * FROM evidencias WHERE venta_id = ? AND telegram_file_id = 'empaque-1'", [$v1]);
        $antes = count(array_filter($GLOBALS['tg_falso']['llamadas'], fn($l) => $l['metodo'] === 'getFile'));
        evidencia_bytes($e);
        evidencia_bytes(fila('SELECT * FROM evidencias WHERE id = ?', [(int)$e['id']]));
        igual($antes + 1, count(array_filter($GLOBALS['tg_falso']['llamadas'], fn($l) => $l['metodo'] === 'getFile')), 'getFile una vez: el file_path queda en caché');
        afirmar(!evidencia_merece_copia($e), 'Sin reclamo no se guarda copia local');
        q("INSERT INTO reclamos_ml (cuenta_ml_id, claim_id, venta_id, estado) VALUES (1, 77, ?, 'opened')", [$v1]);
        afirmar(evidencia_merece_copia($e), 'Con reclamo sí');
        igual(6, copiar_evidencias_venta($v1), 'Copia las 6 fotos de esa venta');
        q('UPDATE evidencias SET creado = NOW() - INTERVAL 100 DAY WHERE venta_id = ?', [$v1]);
        $rutas = array_column(filas('SELECT ruta_local FROM evidencias WHERE venta_id = ?', [$v1]), 'ruta_local');
        guardar_ajuste('evidencias_dias_locales', '90');
        igual(6, purgar_copias_evidencias(), 'Borra las copias de más de 90 días');
        afirmar(!array_filter($rutas, fn($r) => is_file(BASE_DIR . '/' . $r)), 'Y sus archivos');
        igual(6, (int)valor('SELECT COUNT(*) FROM evidencias WHERE venta_id = ?', [$v1]), 'La referencia de Telegram se queda');
    } finally {
        tg_falso_terminar();
        $_GET = [];
    }
});

prueba('68 · Sin token de Telegram la app funciona igual, oculta los botones y no llama a la API', function () {
    $llamadas = 0;
    usar_transporte(function () use (&$llamadas) { $llamadas++; return ['http' => 500, 'cuerpo' => '']; });
    try {
        [$vid, $folio] = venta_tg_prueba();
        q("UPDATE usuarios SET telegram_chat_id = '555' WHERE id = 1");
        $ver = function (string $p, array $get = []) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_GET = ['p' => $p] + $get;
            ob_start();
            ('pagina_' . $p)('GET');
            return (string)ob_get_clean();
        };
        como('admin');
        $h = $ver('venta', ['id' => (string)$vid]);
        afirmar(!str_contains($h, 'Enviar evidencia') && !str_contains($h, 'id="evidencia"'), 'La ficha no muestra la evidencia ni los botones');
        afirmar(!str_contains($ver('cuenta'), 'Ligar Telegram'), 'Mi cuenta no muestra Ligar Telegram');
        afirmar(str_contains($ver('ajustes'), 'Sin configurar.'), 'Ajustes dice "Sin configurar"');
        afirmar(str_contains($ver('telegram'), 'Bot sin configurar'), 'Ajustes → Telegram explica cómo crearlo');
        $h = $ver('salidas', ['estado' => 'pendiente_surtir']);
        afirmar(str_contains($h, $folio) && !str_contains($h, 'Evidencia 0/6'), 'Pedidos sin indicador de evidencia');
        igual(403, recibir_webhook_telegram('x', '{"update_id":1}'), 'El webhook rechaza todo');
        guardar_evento('telegram', null, null, 'message', 'update:5', json_encode(['update_id' => 5, 'message' => tgf_msg(555, ['text' => 'hola'])]), '5');
        correr_trabajadores();
        igual('ignorado', (string)valor("SELECT estado FROM eventos_entrantes WHERE origen = 'telegram'"), 'Un update guardado se ignora');
        igual(0, avisar_evidencia_incompleta(), 'Sin aviso diario');
        igual(0, $llamadas, 'No llamó a Telegram');
    } finally {
        usar_transporte(null);
        $_GET = [];
    }
});
