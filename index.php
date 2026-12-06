<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

// Cabeceras de seguridad
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Permissions-Policy: camera=(self)");

$p = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'));
$es_api = str_starts_with($p, 'api_');

// El fetch periódico de contadores no cuenta como uso de la pantalla (si no, nunca se cerraría por inactividad).
iniciar_sesion($p !== 'api_contadores');

$metodo = $_SERVER['REQUEST_METHOD'];
if ($metodo === 'POST') {
    validar_csrf();
    $_POST = normalizar_mayusculas($_POST);   // todo el texto libre se guarda en mayúsculas (helpers.php)
}

// Primera vez: si no hay usuarios, se crea el administrador.
if ((int)valor('SELECT COUNT(*) FROM usuarios') === 0 && $p !== 'primer_admin') redirigir('?p=primer_admin');

$publicas = ['login', 'primer_admin'];
if (!in_array($p, $publicas, true) && !usuario()) {
    // Las pantallas que llaman por fetch reciben JSON y mandan a la entrada (app.js).
    if ($es_api) json_respuesta(['sesion' => 'cerrada', 'error' => 'Tu sesión se cerró. Vuelve a entrar.'], 401);
    redirigir('?p=login');
}

require APP_DIR . '/controladores.php';

$fn = 'pagina_' . $p;
if (!function_exists($fn)) {
    http_response_code(404);
    vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Esa página no existe.']);
    exit;
}
$fn($metodo);
