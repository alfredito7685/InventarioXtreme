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
        http_response_code(419);
        exit('La sesión expiró. Recarga la página e intenta de nuevo.');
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
