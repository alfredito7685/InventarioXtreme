<?php
declare(strict_types=1);

define('APP_DIR', __DIR__);
define('BASE_DIR', dirname(__DIR__));

// Solo en línea de comandos (pruebas): INVENTARIO_CONFIG=config.pruebas.php usa otra configuración y otra base.
$archivo_config = BASE_DIR . '/config.php';
if (PHP_SAPI === 'cli' && ($otro = getenv('INVENTARIO_CONFIG'))) $archivo_config = str_starts_with($otro, '/') ? $otro : BASE_DIR . '/' . $otro;
if (!is_file($archivo_config)) {
    http_response_code(500);
    exit('Falta config.php. Copia config.example.php como config.php y llena tus datos.');
}
$CONFIG = require $archivo_config;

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
require APP_DIR . '/paginacion.php';
require APP_DIR . '/seguridad.php';
require APP_DIR . '/configuracion.php';
require APP_DIR . '/catalogos.php';
require APP_DIR . '/inventario.php';
require APP_DIR . '/ventas.php';
require APP_DIR . '/notas.php';
require APP_DIR . '/compras.php';
require APP_DIR . '/conteo.php';
require APP_DIR . '/full.php';
require APP_DIR . '/dashboard.php';
require APP_DIR . '/alertas.php';
require APP_DIR . '/navegacion.php';
require APP_DIR . '/reportes.php';
// Integraciones (Mercado Libre y WooCommerce): cifrado, transporte HTTP, bandeja de entrada y cola de stock.
foreach (['cifrado', 'transporte', 'eventos', 'stock_publicado', 'publicaciones', 'mercadolibre', 'ventas_externas', 'ml_ventas', 'ml_split', 'ml_kits', 'ml_stock', 'ml_full', 'ml_despacho', 'ml_posventa', 'ml_metricas', 'woocommerce', 'telegram', 'telegram_evidencias'] as $modulo) require APP_DIR . "/integraciones/$modulo.php";
require APP_DIR . '/api.php';   // llaves de la API interna (api.php en la raíz atiende las peticiones)

function config(string $clave, $defecto = null)
{
    global $CONFIG;
    return $CONFIG[$clave] ?? $defecto;
}

/**
 * Abre la sesión de PHP y valida la sesión registrada (5.11).
 * $cuenta_como_uso = false para el fetch periódico de contadores: no debe mantener viva una pantalla olvidada.
 */
function iniciar_sesion(bool $cuenta_como_uso = true): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $segura = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // PHP no debe borrar el archivo de sesión antes de que venza la inactividad configurada.
    ini_set('session.gc_maxlifetime', (string)(sesion_inactividad_min() * 60 + 300));
    session_name('invxc');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $segura,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    validar_sesion_registrada($cuenta_como_uso);
}
