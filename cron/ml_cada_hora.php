<?php
// Mercado Libre, cada hora (Fases C y E): reclamos abiertos, preguntas sin responder, reputación de cada
// cuenta, visitas de 30 días por publicación y la reposición de Full que sugiere ML.
// Cada parte se reparte el tiempo; lo que no alcance sigue en la próxima vuelta.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/ml_cada_hora.php   20 * * * *
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('ml_cada_hora');
$rc = ml_reconciliar_reclamos(min(8.0, tiempo_cron() - 30));
$pr = ml_reconciliar_preguntas(min(8.0, tiempo_cron() - 22));
$me = ml_leer_metricas_cuentas(min(6.0, tiempo_cron() - 16));
$vi = ml_leer_visitas(min(8.0, tiempo_cron() - 8));
$rp = ['cuentas' => 0, 'sugerencias' => 0];
if (ajuste_app_fresco('ml_reposicion_ultimo') < date('Y-m-d H:i:s', strtotime('-6 hours')) && tiempo_cron() > 6) {
    $rp = ml_leer_reposicion_full(tiempo_cron() - 3);
    guardar_ajuste('ml_reposicion_ultimo', date('Y-m-d H:i:s'));
}
printf("Reclamos: %d · preguntas sin responder: %d · métricas: %d cuentas · visitas: %d publicaciones · reposición Full: %d sugerencias\n",
    $rc['reclamos'], $pr['preguntas'], $me['cuentas'], $vi['items'], $rp['sugerencias']);
