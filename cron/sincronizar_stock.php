<?php
// Manda el disponible a las publicaciones de ML y a las tiendas Woo (cola_stock). Cada minuto.
// Empieza 20 s después para no arrancar junto con procesar_eventos.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/sincronizar_stock.php
declare(strict_types=1);
require __DIR__ . '/_comun.php';

if (PHP_SAPI === 'cli') sleep(20);
iniciar_cron('sincronizar_stock');
$t = ['productos' => 0, 'enviadas' => 0, 'sin_cambio' => 0, 'errores' => 0];
// Vueltas hasta vaciar lo que toca o acabar el tiempo.
while (tiempo_cron() > 5) {
    $r = sincronizar_stock((int)ajuste_app('stock_lote', 50), tiempo_cron() - 3);
    foreach ($t as $k => $_) $t[$k] += $r[$k];
    if ($r['productos'] === 0 || $r['errores'] > 0) break;
}
printf("Stock: %d productos, %d enviadas, %d sin cambio, %d con error\n", $t['productos'], $t['enviadas'], $t['sin_cambio'], $t['errores']);
