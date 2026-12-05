<?php
declare(strict_types=1);

define('APP_DIR', __DIR__);
define('BASE_DIR', dirname(__DIR__));

if (!is_file(BASE_DIR . '/config.php')) {
    http_response_code(500);
    exit('Falta config.php. Copia config.example.php como config.php y llena tus datos.');
}
$CONFIG = require BASE_DIR . '/config.php';

date_default_timezone_set($CONFIG['zona_horaria'] ?? 'America/Chihuahua');
if (!empty($CONFIG['depurar'])) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

require APP_DIR . '/db.php';
require APP_DIR . '/permisos.php';
require APP_DIR . '/helpers.php';
require APP_DIR . '/inventario.php';
require APP_DIR . '/alertas.php';

function config(string $clave, $defecto = null)
{
    global $CONFIG;
    return $CONFIG[$clave] ?? $defecto;
}

function iniciar_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $segura = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('invxc');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $segura,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    // Cierra la sesión tras 12 horas sin uso (un turno).
    $ahora = time();
    if (isset($_SESSION['ultimo_uso']) && $ahora - $_SESSION['ultimo_uso'] > 12 * 3600) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['ultimo_uso'] = $ahora;
}
