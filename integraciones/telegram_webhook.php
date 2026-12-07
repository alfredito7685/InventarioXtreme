<?php
// Receptor del bot de Telegram (011). Igual de mínimo que ml_notificaciones.php:
//   1. Valida el encabezado X-Telegram-Bot-Api-Secret-Token (telegram_webhook_secret de config.php); si no coincide: 403.
//   2. Guarda el update en eventos_entrantes (origen telegram; la clave única es el update_id: no se duplica).
//   3. Responde 200 de inmediato y, si se puede, lo procesa después de responder.
// Si algo falla ANTES de guardar responde 500 para que Telegram reintente. Sin sesión ni CSRF.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(200); exit('ok'); }

$crudo = (string)file_get_contents('php://input', false, null, 0, 262144);
try {
    $codigo = recibir_webhook_telegram($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null, $crudo);
} catch (Throwable $ex) {
    error_log('telegram_webhook: ' . $ex->getMessage());
    http_response_code(500);
    exit('error');
}
http_response_code($codigo);
echo $codigo === 200 ? 'ok' : 'no';
if ($codigo === 200 && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    procesar_al_recibir();
}
