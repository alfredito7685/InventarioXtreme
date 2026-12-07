<?php
declare(strict_types=1);

/* ---------- Telegram (011) ----------
   Ajustes → Telegram (?p=telegram): estado del bot y del webhook, Conectar / Desconectar y ajustes de evidencias.
   ?p=evidencia_tg&id=…      una foto de evidencia (solo quien puede ver pedidos o devoluciones: trae datos personales).
   ?p=evidencia_enlace (POST) crea el código de un solo uso y abre el bot en la venta y etapa elegidas. */

function url_webhook_telegram(): string
{
    return rtrim((string)config('url', ''), '/') . '/integraciones/telegram_webhook.php';
}

function pagina_telegram(string $metodo): void
{
    exigir('integraciones');
    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        try {
            if ($accion === 'ajustes') {
                guardar_ajuste('evidencias_dias_locales', (string)max(1, min(3650, entero($_POST['dias'] ?? 90) ?: 90)));
                guardar_ajuste('exigir_evidencia_empaque', !empty($_POST['exigir']) ? '1' : '0');
                bitacora('configuracion', usuario()['nombre'] . ' cambió los ajustes de evidencias por Telegram');
                flash('Ajustes guardados.');
            } elseif ($accion === 'conectar') {
                $secreto = trim((string)config('telegram_webhook_secret', ''));
                if (!preg_match('/^[A-Za-z0-9_-]{16,256}$/', $secreto)) throw new RuntimeException('Falta telegram_webhook_secret en config.php (letras y números, de 16 a 256).');
                if (!str_starts_with(url_webhook_telegram(), 'https://')) throw new RuntimeException('Telegram solo acepta webhooks con https: revisa "url" en config.php.');
                telegram_api('setWebhook', ['url' => url_webhook_telegram(), 'secret_token' => $secreto, 'allowed_updates' => ['message', 'callback_query']]);
                bitacora('configuracion', usuario()['nombre'] . ' conectó el webhook del bot de Telegram');
                flash('Webhook conectado: el bot ya recibe mensajes.');
            } elseif ($accion === 'desconectar') {
                telegram_api('deleteWebhook', []);
                bitacora('configuracion', usuario()['nombre'] . ' desconectó el webhook del bot de Telegram');
                flash('Webhook desconectado: el bot deja de recibir mensajes.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=telegram');
    }
    $bot = null;
    $webhook = null;
    $error = null;
    if (telegram_activo()) {
        try {
            $bot = telegram_api('getMe');
            if (!empty($bot['username'])) guardar_ajuste('telegram_bot', (string)$bot['username']);
            $webhook = telegram_api('getWebhookInfo');
        } catch (Throwable $ex) {
            $error = mensaje_error($ex);
        }
    }
    vista('telegram', ['titulo' => 'Telegram', 'bot' => $bot, 'webhook' => $webhook, 'error' => $error,
        'secreto' => trim((string)config('telegram_webhook_secret', '')) !== '', 'url_webhook' => url_webhook_telegram(),
        'dias' => (int)ajuste_app('evidencias_dias_locales', 90), 'exigir' => (string)ajuste_app('exigir_evidencia_empaque', '0') === '1',
        'ligados' => (int)valor("SELECT COUNT(*) FROM usuarios WHERE activo = 1 AND telegram_chat_id IS NOT NULL AND telegram_chat_id <> ''"),
        'hoy' => (int)valor('SELECT COUNT(*) FROM evidencias WHERE creado >= CURDATE()')]);
}

/** ¿Puede ver fotos de evidencia? Las guías traen nombre y dirección del comprador. */
function puede_ver_evidencias(?array $e = null): bool
{
    $ventas = puede_alguno('ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar');
    if ($e && !$e['venta_id']) return $ventas || puede('posventa');   // solo de una devolución
    return $ventas || ($e && $e['devolucion_id'] && puede('posventa'));
}

function pagina_evidencia_tg(string $metodo): void
{
    if (!usuario()) redirigir('?p=login');
    $e = fila('SELECT * FROM evidencias WHERE id = ?', [entero($_GET['id'] ?? 0)]);
    if (!$e) { http_response_code(404); exit('No encontrada'); }
    if (!puede_ver_evidencias($e)) { http_response_code(403); exit('Sin permiso'); }
    try {
        $bytes = evidencia_bytes($e);
        if (!$e['ruta_local'] && evidencia_merece_copia($e)) guardar_copia_evidencia($e, $bytes);
    } catch (Throwable $ex) {
        error_log('Evidencia ' . $e['id'] . ': ' . $ex->getMessage());
        http_response_code(502);
        exit('No se pudo traer la foto de Telegram.');
    }
    header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg'));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

/** Botones "Enviar evidencia (bajada / empaque / devolución)": código de un solo uso y abre el bot. */
function pagina_evidencia_enlace(string $metodo): void
{
    if (!usuario()) redirigir('?p=login');
    if ($metodo !== 'POST') redirigir('?p=salidas');
    $etapa = (string)($_POST['etapa'] ?? '');
    $venta = entero($_POST['venta'] ?? 0);
    $dev = entero($_POST['devolucion'] ?? 0);
    $volver = $dev ? "?p=posventa&tab=devoluciones&id=$dev" : "?p=venta&id=$venta";
    try {
        if (!telegram_activo()) throw new RuntimeException('El bot de Telegram no está configurado.');
        if (!isset(ETAPAS_EVIDENCIA[$etapa])) throw new RuntimeException('Etapa no válida.');
        if (!telegram_chat_de((int)usuario()['id'])) throw new RuntimeException('Primero liga tu Telegram en Mi cuenta.');
        if ($etapa === 'devolucion') {
            exigir('posventa');
            $d = fila('SELECT id, venta_id FROM devoluciones_ml WHERE id = ?', [$dev]);
            if (!$d) throw new RuntimeException('Esa devolución no existe.');
            $datos = ['devolucion_id' => (int)$d['id'], 'venta_id' => $d['venta_id'] ? (int)$d['venta_id'] : null, 'etapa' => 'devolucion'];
        } else {
            exigir_ver_ventas();
            if (!valor('SELECT id FROM ventas WHERE id = ?', [$venta])) throw new RuntimeException('Esa venta no existe.');
            $datos = ['venta_id' => $venta, 'etapa' => $etapa];
        }
        $url = telegram_enlace('EV_' . telegram_crear_codigo((int)usuario()['id'], 'evidencia', $datos));
    } catch (Throwable $ex) {
        flash(mensaje_error($ex), 'error');
        redirigir($volver);
    }
    header('Location: ' . $url, true, 303);
    exit;
}
