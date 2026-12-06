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

/**
 * Vista parcial reutilizable (app/views/_<nombre>.php). No usa la plantilla.
 * Ejemplo: parcial('paginacion', ['pg' => $pg]);
 */
function parcial(string $nombre, array $datos = []): void
{
    extract($datos, EXTR_SKIP);
    require APP_DIR . '/views/_' . preg_replace('/[^a-z_]/', '', $nombre) . '.php';
}

// Fecha AAAA-MM-DD válida o el valor por defecto (para filtros que llegan por GET).
function fecha_get(string $clave, string $defecto): string
{
    $v = (string)($_GET[$clave] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        [$a, $m, $d] = array_map('intval', explode('-', $v));
        if (checkdate($m, $d, $a)) return $v;
    }
    return $defecto;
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
        // Las llamadas por fetch reciben JSON; si la sesión ya no existe, app.js manda a la entrada.
        if (str_starts_with((string)($_GET['p'] ?? ''), 'api_')) {
            json_respuesta(['error' => 'La sesión expiró. Recarga la página e intenta de nuevo.'] + (usuario() ? [] : ['sesion' => 'cerrada']), 419);
        }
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

/**
 * Empieza una descarga CSV para Excel: UTF-8 con BOM y separador de coma (5.16).
 * Regresa el recurso para fputcsv(); quien llama termina con exit.
 */
function csv_descarga(string $nombre_archivo, array $encabezados)
{
    $nombre_archivo = preg_replace('/[^A-Za-z0-9._-]/', '-', $nombre_archivo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombre_archivo . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $encabezados);
    return $out;
}

/** Celda segura para CSV: evita que Excel interprete =, +, -, @ al inicio como fórmula. */
function celda_csv($v): string
{
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) ? "'" . $v : $v;
}

/** UUID v4 para formularios sin JS (id_cliente: un doble envío no duplica). */
function uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/* ---------- Mayúsculas ----------
   Todo lo que se escribe a mano se guarda en mayúsculas, para que "Rojo", "rojo" y "ROJO" sean lo mismo.
   Se aplica al recibir el formulario (index.php) y el cuerpo de la API (api_cuerpo), solo a estos campos
   de texto libre. Nunca a correos, usuarios de acceso, contraseñas, llaves, URLs ni a los valores de los
   selects que el código compara (estado, tipo, accion…). Lo ya guardado lo convirtió la migración 007. */
const CAMPOS_MAYUSCULAS = [
    'nombre', 'sku', 'valor', 'piso', 'seccion', 'nota', 'notas', 'motivo', 'motivo_forzar', 'detalle', 'referencia',
    'guia', 'numero_venta', 'codigo', 'upc', 'otros', 'codigos', 'pieza', 'alias', 'inbound_ml', 'alcance_valor',
    'contacto', 'rfc', 'direccion', 'direccion_envio', 'condiciones', 'envio_via',
    'empresa_direccion', 'empresa_telefono', 'empresa_rfc', 'nota_leyenda',
    'cliente',   // cliente nuevo desde la nota: cliente[nombre], cliente[rfc]… (el correo lo vuelve a minúsculas su validación)
];

function mayus(?string $t): ?string
{
    return $t === null ? null : mb_strtoupper($t, 'UTF-8');
}

/** Pasa a mayúsculas los campos de CAMPOS_MAYUSCULAS (también dentro de listas, como otros[] o codigos{upc, otros[]}). */
function normalizar_mayusculas(array $datos): array
{
    $todo = function ($v) use (&$todo) {
        if (is_string($v)) return mayus($v);
        if (is_array($v)) return array_map($todo, $v);
        return $v;
    };
    foreach ($datos as $k => $v) {
        if (is_string($k) && in_array($k, CAMPOS_MAYUSCULAS, true)) $datos[$k] = $todo($v);
    }
    return $datos;
}
