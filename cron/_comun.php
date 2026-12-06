<?php
// Arranque común de los cron de integraciones (7.10).
//  - Corren por línea de comandos (cron de Hostinger, tipo PHP) o por URL con ?llave=TU_CRON_LLAVE.
//  - Toman un candado (GET_LOCK) para no encimarse con otra ejecución del mismo cron.
//  - Escriben un "latido" en ajustes_app (cron_<nombre>_ultimo): Integraciones avisa si se detiene.
//  - Terminan antes de 50 segundos para no traslaparse con la siguiente vuelta.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

/** Prepara el cron. Regresa los segundos que le quedan para trabajar. */
function iniciar_cron(string $nombre, bool $requiere_integraciones = true): float
{
    if (PHP_SAPI !== 'cli') {
        $llave = (string)($_GET['llave'] ?? '');
        $esperada = (string)config('cron_llave', '');
        if ($esperada === '' || str_starts_with($esperada, 'CAMBIAR') || !hash_equals($esperada, $llave)) {
            http_response_code(403);
            exit('Llave inválida');
        }
        header('Content-Type: text/plain; charset=utf-8');
        ignore_user_abort(true);
    }
    @set_time_limit(58);
    $GLOBALS['__cron_inicio'] = microtime(true);
    if ($requiere_integraciones && ($p = problemas_integraciones())) {
        // Sin requisitos no se trabaja, pero sí se late: Integraciones muestra el problema.
        guardar_ajuste("cron_{$nombre}_ultimo", date('Y-m-d H:i:s'));
        exit('No corre: ' . implode(' ', $p) . "\n");
    }
    if ((int)valor('SELECT GET_LOCK(?, 0)', ["inventario_cron_$nombre"]) !== 1) exit("Otro $nombre sigue corriendo.\n");
    register_shutdown_function(function () use ($nombre) {
        try { valor('SELECT RELEASE_LOCK(?)', ["inventario_cron_$nombre"]); } catch (Throwable $ex) {}
    });
    guardar_ajuste("cron_{$nombre}_ultimo", date('Y-m-d H:i:s'));
    return 50.0;
}

/** Segundos que le quedan al cron (de 50). */
function tiempo_cron(): float
{
    return max(0.0, 50.0 - (microtime(true) - ($GLOBALS['__cron_inicio'] ?? microtime(true))));
}
