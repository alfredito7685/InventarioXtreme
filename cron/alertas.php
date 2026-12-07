<?php
// Revisión de alertas y envío de correos. Correr cada hora.
//  - Con SSH / cron de Hostinger:  php /home/USUARIO/domains/.../inventario/cron/alertas.php
//  - Sin SSH: https://inventario.xtremechiwas.com/cron/alertas.php?llave=TU_CRON_LLAVE
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    $llave = (string)($_GET['llave'] ?? '');
    $esperada = (string)config('cron_llave', '');
    if ($esperada === '' || str_starts_with($esperada, 'CAMBIAR') || !hash_equals($esperada, $llave)) {
        http_response_code(403);
        exit('Llave inválida');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

@set_time_limit(300);
$inicio = microtime(true);
$r = evaluar_todas_las_alertas();
$enviadas = notificar_alertas_pendientes();
// Una vez al día: pedidos entregados ayer sin las 6 fotos de evidencia (solo con el bot de Telegram configurado).
try { avisar_evidencia_incompleta(); } catch (Throwable $ex) { error_log('Aviso de evidencias: ' . $ex->getMessage()); }
q('DELETE FROM intentos_login WHERE creado < NOW() - INTERVAL 1 DAY');
printf("Alertas revisadas: %d · notificadas por correo: %d · %.1f s\n", $r['revisadas'], $enviadas, microtime(true) - $inicio);
