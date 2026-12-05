<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

// Cabeceras de seguridad
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Permissions-Policy: camera=(self)");

iniciar_sesion();

$p = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'));
$metodo = $_SERVER['REQUEST_METHOD'];
if ($metodo === 'POST') validar_csrf();

// Primera vez: si no hay usuarios, se crea el administrador.
if ((int)valor('SELECT COUNT(*) FROM usuarios') === 0 && $p !== 'primer_admin') redirigir('?p=primer_admin');

$publicas = ['login', 'primer_admin'];
if (!in_array($p, $publicas, true) && !usuario()) redirigir('?p=login');

require APP_DIR . '/controladores.php';

$fn = 'pagina_' . $p;
if (!function_exists($fn)) {
    http_response_code(404);
    vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Esa página no existe.']);
    exit;
}
$fn($metodo);
