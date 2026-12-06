<?php
// Procesa la bandeja de entrada (notificaciones de ML, webhooks de Woo). Cada minuto.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/procesar_eventos.php
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('procesar_eventos');
$r = procesar_eventos(200, tiempo_cron() - 10);
// Lo que cambió el apartado se manda en la misma vuelta, sin esperar al cron de stock.
$s = tiempo_cron() > 5 ? sincronizar_stock((int)ajuste_app('stock_lote', 50), tiempo_cron() - 2) : null;
printf("Eventos: %d hechos, %d ignorados, %d con error, %d sin procesador%s\n", $r['hechos'], $r['ignorados'], $r['errores'], $r['sin_procesador'],
    $s ? sprintf(' · stock: %d enviadas', $s['enviadas']) : '');
