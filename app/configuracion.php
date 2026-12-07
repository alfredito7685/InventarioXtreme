<?php
declare(strict_types=1);

/**
 * Configuración de la empresa (3.7 y 5.12): nombre, logo y colores. Vive en `ajustes_app`.
 * Los colores solo sobrescriben variables CSS del diseño (--marca, --marca-texto, --fondo).
 */

const COLORES_ORIGINALES = [
    'color_principal' => '#c2177a',
    'color_texto_principal' => '#ffffff',
    'color_fondo' => '#f5f4f1',
];

// Opciones sugeridas en la pantalla (todas con buen contraste con su texto sugerido).
const COLORES_SUGERIDOS = [
    'color_principal' => ['#c2177a', '#d9480f', '#1c6dd0', '#1f8a4c', '#6741d9', '#c92a2a', '#1f2328'],
    'color_texto_principal' => ['#ffffff', '#1f2328'],
    'color_fondo' => ['#f5f4f1', '#ffffff', '#f1f3f5', '#eef3f8', '#f4f1ea'],
];

const CARPETA_SUBIDAS = 'assets/subidas';
const LOGO_MAX_BYTES = 1048576; // 1 MB
const LOGO_TIPOS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

/** Guarda (o crea) un ajuste. */
function guardar_ajuste(string $clave, string $valor): void
{
    q('INSERT INTO ajustes_app (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)', [$clave, mb_substr($valor, 0, 255)]);
    if (isset($GLOBALS['__cache_ajustes'])) $GLOBALS['__cache_ajustes'][$clave] = mb_substr($valor, 0, 255);
}

/** Lee un ajuste directo de la base, sin la caché (lo pudo cambiar otro proceso, como un cron). */
function ajuste_app_fresco(string $clave): string
{
    return (string)(valor('SELECT valor FROM ajustes_app WHERE clave = ?', [$clave]) ?? '');
}

function color_valido(string $c): bool
{
    return (bool)preg_match('/^#[0-9A-Fa-f]{6}$/', $c);
}

/** Color guardado o el original. */
function color_empresa(string $clave): string
{
    $c = (string)ajuste_app($clave, '');
    return color_valido($c) ? strtolower($c) : COLORES_ORIGINALES[$clave];
}

/** Ruta del logo subido, solo si es un archivo de assets/subidas/ que existe. '' = logo original. */
function logo_empresa(): string
{
    $r = (string)ajuste_app('logo_ruta', '');
    if (!preg_match('#^' . CARPETA_SUBIDAS . '/logo-[a-f0-9]{24}\.(png|jpg|webp)$#', $r)) return '';
    return is_file(BASE_DIR . '/' . $r) ? $r : '';
}

/** Datos de la empresa que se imprimen en la nota de venta (Configuración → Nota de venta). */
function datos_empresa_nota(): array
{
    return [
        'direccion' => (string)ajuste_app('empresa_direccion', ''),
        'telefono' => (string)ajuste_app('empresa_telefono', ''),
        'rfc' => (string)ajuste_app('empresa_rfc', ''),
        'leyenda' => (string)ajuste_app('nota_leyenda', ''),
    ];
}

function empresa_nombre(): string
{
    return (string)ajuste_app('empresa_nombre', 'Xtremechiwas') ?: 'Xtremechiwas';
}

function sistema_nombre(): string
{
    return (string)ajuste_app('sistema_nombre', 'Inventario') ?: 'Inventario';
}

/** Iniciales para el logo original ("Xtremechiwas" → "XC" se conserva como marca de siempre). */
function iniciales_empresa(): string
{
    $n = empresa_nombre();
    if (mb_strtolower($n) === 'xtremechiwas' || mb_strtolower($n) === 'xtreme chiwas') return 'XC';
    $palabras = preg_split('/\s+/u', trim($n)) ?: [];
    $ini = '';
    foreach (array_slice($palabras, 0, 2) as $p) $ini .= mb_strtoupper(mb_substr($p, 0, 1));
    return $ini !== '' ? $ini : 'XC';
}

/** <style> con las variables CSS de la empresa; vacío si todo es original. */
function estilo_empresa(): string
{
    $vars = [];
    foreach (['color_principal' => '--marca', 'color_texto_principal' => '--marca-texto', 'color_fondo' => '--fondo'] as $clave => $var) {
        $c = color_empresa($clave);
        if ($c !== COLORES_ORIGINALES[$clave]) $vars[] = "$var: $c";
    }
    return $vars ? '<style>:root { ' . implode('; ', $vars) . '; }</style>' : '';
}

/** Luminancia relativa (WCAG) de un color #rrggbb. */
function luminancia(string $hex): float
{
    $canal = function (int $v): float {
        $s = $v / 255;
        return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    };
    [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));
    return 0.2126 * $canal((int)$r) + 0.7152 * $canal((int)$g) + 0.0722 * $canal((int)$b);
}

/** Contraste WCAG entre dos colores (1 a 21). Texto normal legible: 4.5 o más. */
function contraste(string $a, string $b): float
{
    $l1 = luminancia($a);
    $l2 = luminancia($b);
    return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
}

/**
 * Valida y guarda un logo subido. Regresa la ruta nueva y borra el anterior.
 * Tipo real con finfo, tamaño máximo y nombre aleatorio; la carpeta tiene un .htaccess que no ejecuta nada.
 */
function guardar_logo(array $archivo): string
{
    if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(($archivo['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($archivo['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
            ? 'El logo pesa más de 1 MB.' : 'No se recibió el archivo. Intenta de nuevo.');
    }
    if (!is_uploaded_file($archivo['tmp_name'])) throw new RuntimeException('Archivo no válido.');
    if ((int)$archivo['size'] > LOGO_MAX_BYTES) throw new RuntimeException('El logo pesa más de 1 MB.');
    $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
    if (!isset(LOGO_TIPOS[$tipo])) throw new RuntimeException('El logo debe ser PNG, JPG o WEBP.');
    if (@getimagesize($archivo['tmp_name']) === false) throw new RuntimeException('El archivo no es una imagen válida.');

    $carpeta = BASE_DIR . '/' . CARPETA_SUBIDAS;
    if (!is_dir($carpeta) && !mkdir($carpeta, 0755, true)) throw new RuntimeException('No se pudo crear la carpeta de subidas.');
    asegurar_htaccess_subidas($carpeta);
    $ruta = CARPETA_SUBIDAS . '/logo-' . bin2hex(random_bytes(12)) . '.' . LOGO_TIPOS[$tipo];
    if (!move_uploaded_file($archivo['tmp_name'], BASE_DIR . '/' . $ruta)) throw new RuntimeException('No se pudo guardar el logo.');
    @chmod(BASE_DIR . '/' . $ruta, 0644);

    $anterior = logo_empresa();
    guardar_ajuste('logo_ruta', $ruta);
    if ($anterior !== '') @unlink(BASE_DIR . '/' . $anterior);
    return $ruta;
}

/** Vuelve al logo original y borra el archivo subido. */
function quitar_logo(): void
{
    $anterior = logo_empresa();
    guardar_ajuste('logo_ruta', '');
    if ($anterior !== '') @unlink(BASE_DIR . '/' . $anterior);
}

/** .htaccess de assets/subidas: solo imágenes, nada se ejecuta. */
function asegurar_htaccess_subidas(string $carpeta): void
{
    $f = $carpeta . '/.htaccess';
    if (is_file($f)) return;
    file_put_contents($f, "# Solo imágenes; aquí nunca se ejecuta código.\n"
        . "Options -Indexes -ExecCGI\n"
        . "<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n"
        . "RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n"
        . "RemoveType .php .phtml .phar\n"
        . "<FilesMatch \"(?i)\\.(php\\d?|phtml|phar|pl|py|cgi|sh|html?|svg|js)$\">\n  Require all denied\n</FilesMatch>\n"
        . "<IfModule mod_headers.c>\n  Header set X-Content-Type-Options nosniff\n</IfModule>\n");
}
