<?php
declare(strict_types=1);

/* ---------- Transporte HTTP ----------
   Toda llamada a Mercado Libre o a WooCommerce pasa por http_externo(). En las pruebas se reemplaza
   por un simulador (tests/simuladores/) con usar_transporte(): así se prueba todo sin tocar
   las cuentas reales. Los conectores (ml_cliente.php, woo_cliente.php) nunca usan cURL directo. */

/**
 * Cambia el transporte. $fn recibe (metodo, url, encabezados, cuerpo) y regresa
 * ['http' => int, 'cuerpo' => string, 'encabezados' => [nombre en minúsculas => valor]].
 * null = volver al transporte real (cURL).
 */
function usar_transporte(?callable $fn): void
{
    $GLOBALS['__transporte_http'] = $fn;
}

/**
 * Hace la petición. $cuerpo: string (ya codificado) o null. Timeout de 15 s.
 * Regresa ['http' => 0 si no hubo respuesta, 'cuerpo', 'encabezados', 'error' => texto o null].
 */
function http_externo(string $metodo, string $url, array $encabezados = [], ?string $cuerpo = null, int $timeout = 15): array
{
    $fn = $GLOBALS['__transporte_http'] ?? null;
    if ($fn) return $fn($metodo, $url, $encabezados, $cuerpo) + ['encabezados' => [], 'error' => null];
    if (!function_exists('curl_init')) return ['http' => 0, 'cuerpo' => '', 'encabezados' => [], 'error' => 'Falta la extensión curl de PHP.'];

    $resp_enc = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => $encabezados,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_HEADERFUNCTION => function ($c, $linea) use (&$resp_enc) {
            $partes = explode(':', $linea, 2);
            if (count($partes) === 2) $resp_enc[strtolower(trim($partes[0]))] = trim($partes[1]);
            return strlen($linea);
        },
    ]);
    if ($cuerpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo);
    $r = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = $r === false ? curl_error($ch) : null;
    curl_close($ch);
    return ['http' => $http, 'cuerpo' => $r === false ? '' : (string)$r, 'encabezados' => $resp_enc, 'error' => $error];
}

/**
 * Escribe una llamada en log_integracion. La ruta se guarda SIN parámetros secretos
 * (access_token, consumer_key, consumer_secret, client_secret, code, refresh_token).
 */
function log_llamada(string $origen, ?int $cuenta_ml_id, ?int $tienda_woo_id, string $metodo, string $ruta, ?int $http, int $ms, ?string $error): void
{
    try {
        q('INSERT INTO log_integracion (origen, cuenta_ml_id, tienda_woo_id, metodo, ruta, http, ms, error) VALUES (?,?,?,?,?,?,?,?)',
            [$origen, $cuenta_ml_id, $tienda_woo_id, $metodo, mb_substr(ruta_sin_secretos($ruta), 0, 255), $http ?: null, $ms, $error !== null ? mb_substr($error, 0, 500) : null]);
    } catch (Throwable $ex) {
        error_log('log_integracion: ' . $ex->getMessage());
    }
}

/** Quita de una URL o ruta los parámetros que nunca deben quedar escritos. */
function ruta_sin_secretos(string $ruta): string
{
    $ruta = preg_replace('#^https?://[^/]+#i', '', $ruta);
    return preg_replace('/([?&](?:access_token|consumer_key|consumer_secret|client_secret|code|refresh_token)=)[^&]*/i', '$1***', $ruta);
}

/** Espera antes de reintentar: 1 s, 2 s, 4 s… con variación aleatoria; respeta Retry-After (máx. 30 s). */
function espera_reintento(int $intento, ?string $retry_after = null): float
{
    if ($retry_after !== null && is_numeric($retry_after)) return min(30.0, max(0.0, (float)$retry_after));
    return min(30.0, (2 ** max(0, $intento - 1)) * (0.75 + mt_rand() / mt_getrandmax() * 0.5));
}

/**
 * Duerme. En pruebas ($GLOBALS['__sin_esperas'] = true) no duerme: adelanta un reloj virtual (ml_ahora()),
 * así el freno de llamadas se puede probar sin esperar de verdad.
 */
function dormir(float $segundos): void
{
    if ($segundos <= 0) return;
    if (!empty($GLOBALS['__sin_esperas'])) { $GLOBALS['__reloj_virtual'] = ($GLOBALS['__reloj_virtual'] ?? 0.0) + $segundos; return; }
    usleep((int)($segundos * 1_000_000));
}

/** La hora (Unix, con fracción) para el freno de llamadas: la real, más lo que se "durmió" en pruebas. */
function ml_ahora(): float
{
    return microtime(true) + (float)($GLOBALS['__reloj_virtual'] ?? 0.0);
}
