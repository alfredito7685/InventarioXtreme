<?php
declare(strict_types=1);

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirigir(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function vista(string $nombre, array $datos = []): void
{
    extract($datos, EXTR_SKIP);
    $vista = APP_DIR . "/views/$nombre.php";
    ob_start();
    require $vista;
    $contenido = ob_get_clean();
    if (!empty($sin_plantilla)) {
        echo $contenido;
        return;
    }
    require APP_DIR . '/views/_plantilla.php';
}

function token_csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function campo_csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . e(token_csrf()) . '">';
}

function validar_csrf(): void
{
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($t) || !hash_equals(token_csrf(), $t)) {
        $msg = 'La sesión expiró o la página llevaba mucho tiempo abierta. Recarga e intenta de nuevo; no se guardó nada.';
        if (isset($_SERVER['HTTP_X_CSRF'])) json_respuesta(['error' => $msg], 419);
        http_response_code(419);
        vista('error', ['titulo' => 'No se guardó', 'mensaje' => $msg, 'sin_menu' => true]);
        exit;
    }
}

function json_respuesta(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function flash(?string $mensaje = null, string $tipo = 'ok')
{
    if ($mensaje !== null) {
        $_SESSION['flash'][] = [$tipo, $mensaje];
        return null;
    }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function entero($v, int $defecto = 0): int
{
    if ($v === null || $v === '') return $defecto;
    $v = str_replace([',', ' '], '', (string)$v);
    return is_numeric($v) ? (int)round((float)$v) : $defecto;
}

// Limpia un código escaneado o capturado: quita espacios y caracteres invisibles.
function limpiar_codigo(?string $c): string
{
    $c = (string)$c;
    $c = preg_replace('/[\x00-\x1F\x7F]/u', '', $c);
    $c = trim($c, " \t\n\r\0\x0B/");
    return mb_substr($c, 0, 64);
}

// UPC/EAN: solo dígitos. Un UPC de 11 dígitos perdió el cero inicial al pasar por una hoja de cálculo.
function normalizar_upc(?string $c): string
{
    $c = limpiar_codigo($c);
    if ($c === '') return '';
    if (preg_match('/^[0-9\s\-]+$/', $c)) {
        $c = preg_replace('/\D/', '', $c);
        if (strlen($c) === 11) $c = '0' . $c;
    }
    return $c;
}

function fecha_corta(?string $f): string
{
    if (!$f) return '';
    return date('d/m/y H:i', strtotime($f));
}

function url_pagina(array $cambios = []): string
{
    $q = array_merge($_GET, $cambios);
    foreach ($q as $k => $v) if ($v === null || $v === '') unset($q[$k]);
    return '?' . http_build_query($q);
}

function ip_cliente(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

/**
 * Íconos de línea (trazo 1.8, 24×24). Se dibujan con el color del texto.
 */
function icono(string $n, string $clase = 'ico'): string
{
    static $p = [
        'inicio' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h5v-6h4v6h5V9.5"/>',
        'escanear' => '<path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 8v8M10.5 8v8M14 8v8M17 8v8"/>',
        'inventario' => '<path d="M21 8 12 3 3 8v8l9 5 9-5V8Z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
        'alertas' => '<path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
        'sugeridos' => '<path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/>',
        'historial' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>',
        'importar' => '<path d="M12 15V3M7 8l5-5 5 5"/><path d="M5 15v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>',
        'usuarios' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M16 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
        'reglas' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'cuenta' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'salir' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'sol' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'luna' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>',
        'camara' => '<path d="M14.5 4h-5L8 6H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-3Z"/><circle cx="12" cy="13" r="3.5"/>',
        'mas' => '<path d="M12 5v14M5 12h14"/>',
        'menos' => '<path d="M5 12h14"/>',
        'buscar' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'descargar' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 21h14"/>',
        'deshacer' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
        'ok' => '<path d="M20 6 9 17l-5-5"/>',
        'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
        'aviso' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h0"/>',
        'imprimir' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/>',
        'flecha' => '<path d="m9 18 6-6-6-6"/>',
        'atras' => '<path d="m15 18-6-6 6-6"/>',
        'puntos' => '<circle cx="5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="19" cy="12" r="1.2"/>',
        'entrada' => '<path d="M12 4v12M7 11l5 5 5-5"/><path d="M4 20h16"/>',
        'salida' => '<path d="M12 20V8M7 13l5-5 5 5"/><path d="M4 4h16"/>',
        'devolucion' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
        'ajuste' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'chequeo' => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        'kit' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'codigo' => '<path d="M4 6v12M8 6v12M11 6v12M15 6v12M18 6v12M21 6v12"/>',
    ];
    $d = $p[$n] ?? '';
    return '<svg class="' . $clase . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

function saludo(): string
{
    $h = (int)date('G');
    return $h < 12 ? 'Buenos días' : ($h < 19 ? 'Buenas tardes' : 'Buenas noches');
}
