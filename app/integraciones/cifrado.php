<?php
declare(strict_types=1);

/* ---------- Secretos cifrados (tokens de ML, llaves de Woo) ----------
   sodium_crypto_secretbox con una llave maestra de 32 bytes que vive SOLO en config.php
   ('llave_cifrado', en base64). Nunca en la base, nunca en GitHub, nunca en logs.
   Formato guardado: "v1:" + base64(nonce + texto cifrado). */

const PREFIJO_CIFRADO = 'v1:';

/** La llave maestra, o una excepción clara si falta o está mal. */
function llave_cifrado(): string
{
    static $llave = null;
    if ($llave !== null) return $llave;
    if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException('Falta la extensión sodium de PHP: actívala en Hostinger (Avanzado → Configuración de PHP).');
    $b64 = (string)config('llave_cifrado', '');
    $bin = $b64 !== '' ? base64_decode($b64, true) : false;
    if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Falta "llave_cifrado" en config.php o no mide 32 bytes. Genérala con: php -r "echo base64_encode(random_bytes(32));"');
    }
    return $llave = $bin;
}

function cifrar(string $texto): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return PREFIJO_CIFRADO . base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, llave_cifrado()));
}

function descifrar(string $guardado): string
{
    if (!str_starts_with($guardado, PREFIJO_CIFRADO)) throw new RuntimeException('Secreto con formato desconocido.');
    $bin = base64_decode(substr($guardado, strlen(PREFIJO_CIFRADO)), true);
    if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('Secreto dañado.');
    $nonce = substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $texto = sodium_crypto_secretbox_open(substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, llave_cifrado());
    // Si cambió la llave de config.php, los secretos viejos ya no abren: hay que volver a conectar.
    if ($texto === false) throw new RuntimeException('No se pudo descifrar un secreto: ¿cambió la llave_cifrado de config.php? Vuelve a conectar la cuenta o la tienda.');
    return $texto;
}

/**
 * Requisitos de las integraciones (7.10): extensiones de PHP y llave de cifrado.
 * Regresa la lista de problemas (vacía = todo bien). La app sigue funcionando sin ellos;
 * solo las integraciones y sus cron se niegan a correr.
 */
function problemas_integraciones(): array
{
    $p = [];
    foreach (['curl' => 'curl', 'sodium' => 'sodium', 'pdo_mysql' => 'pdo_mysql', 'mbstring' => 'mbstring'] as $ext => $nombre) {
        if (!extension_loaded($ext)) $p[] = "Falta la extensión $nombre de PHP.";
    }
    if (extension_loaded('sodium')) {
        try { llave_cifrado(); } catch (Throwable $ex) { $p[] = $ex->getMessage(); }
    }
    return $p;
}

/** Texto para mostrar un secreto sin revelarlo: "••••••a1b2". */
function enmascarar(string $secreto): string
{
    return $secreto === '' ? '' : str_repeat('•', 6) . substr($secreto, -4);
}
