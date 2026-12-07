<?php
// Limpieza nocturna: borra el registro de llamadas de más de 30 días, el conteo por minuto de la API de más de 1 día y el cupo de llamadas a ML de más de 1 hora. Cada noche (2:00 a.m. Chihuahua = 8:00 UTC).
// Los eventos recibidos NO se borran: son la constancia de cada venta que llegó.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/purgar_logs.php
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('purgar_logs', false);
$n = 0;
do {
    $borrados = q('DELETE FROM log_integracion WHERE creado < NOW() - INTERVAL 30 DAY LIMIT 5000')->rowCount();
    $n += $borrados;
} while ($borrados > 0 && tiempo_cron() > 3);
printf("Registro de llamadas: %d renglones borrados\n", $n);
// Conteo por minuto de la API: solo sirve para el límite de 60 por minuto.
$m = q('DELETE FROM api_uso WHERE minuto < NOW() - INTERVAL 1 DAY')->rowCount();
printf("Uso de la API: %d renglones borrados\n", $m);
// Freno de llamadas a ML (012): solo cuenta el segundo en curso; lo de más de 1 hora sobra.
printf("Cupo de llamadas a ML: %d renglones borrados\n", ml_purgar_cupo());
// Copias locales de las fotos de evidencia de más de N días (Ajustes → Telegram), códigos y sesiones vencidas del bot.
printf("Copias locales de evidencias borradas: %d\n", purgar_copias_evidencias());
