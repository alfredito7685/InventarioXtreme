<?php
// Receptor de webhooks de WooCommerce (7.6): .../integraciones/woo_webhook.php?tienda=<id>
//   1. Lee el cuerpo CRUDO.  2. Firma = base64(HMAC-SHA256(cuerpo, secreto)) contra X-WC-Webhook-Signature con hash_equals.
//   3. Firma inválida: 401 y bitácora. El "ping" de activación no viene firmado: 200 sin procesar.
//   4. Guarda en eventos_entrantes (la clave incluye X-WC-Webhook-Delivery-ID) y responde 200.
// El id de la tienda en la URL no es secreto: la seguridad la da la firma. La lógica está en woo_recibir_webhook().
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(200); exit('ok'); }

$crudo = (string)file_get_contents('php://input', false, null, 0, 2097152);
try {
    [$http, $id_evento] = woo_recibir_webhook((int)($_GET['tienda'] ?? 0), $crudo, $_SERVER);
} catch (Throwable $ex) {
    error_log('woo_webhook: ' . $ex->getMessage());
    http_response_code(500);
    exit('error');
}
http_response_code($http);
echo $http === 200 ? 'ok' : 'firma invalida';
if ($id_evento && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    procesar_al_recibir();
}
