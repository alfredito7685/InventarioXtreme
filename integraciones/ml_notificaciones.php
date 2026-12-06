<?php
// Receptor de notificaciones de Mercado Libre (7.5). Punto público, mínimo, sin lógica de negocio:
//   1. Lee el JSON.  2. Busca la cuenta por user_id (si no existe: 200 y se ignora).
//   3. Guarda en eventos_entrantes (la clave única evita duplicados).  4. Responde 200 de inmediato.
// ML exige responder en menos de 500 ms. Si algo falla ANTES de guardar, responde 500 para que ML reintente.
// Sin sesión ni CSRF. Nunca se confía en el contenido: el procesador vuelve a consultar el recurso.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(200); exit('ok'); }

$crudo = (string)file_get_contents('php://input', false, null, 0, 65536);
$n = json_decode($crudo, true);
if (!is_array($n) || empty($n['user_id']) || empty($n['topic']) || empty($n['resource'])) { http_response_code(200); exit('ok'); }

$id_evento = null;
try {
    $cuenta = fila('SELECT id FROM cuentas_ml WHERE ml_user_id = ?', [(string)$n['user_id']]);
    if (!$cuenta) { http_response_code(200); exit('ok'); }
    $cuenta_id = (int)$cuenta['id'];
    // La misma orden puede notificarse varias veces con cambios reales: "sent" distingue cada aviso;
    // si ML reintenta el MISMO aviso, sent es igual y no se duplica.
    $id_evento = guardar_evento('ml', $cuenta_id, null, (string)$n['topic'], (string)$n['resource'], $crudo, (string)($n['sent'] ?? $n['_id'] ?? ''));
    q('UPDATE cuentas_ml SET ultima_notificacion = NOW() WHERE id = ?', [$cuenta_id]);
} catch (Throwable $ex) {
    error_log('ml_notificaciones: ' . $ex->getMessage());
    http_response_code(500);
    exit('error');
}

http_response_code(200);
echo 'ok';
// Respuesta enviada: ahora, si se puede, se procesa al momento. El cron lo hace de todos modos si falla.
if ($id_evento && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    procesar_al_recibir();
}
