<?php
// Mercado Libre Full: lee las recepciones de los envíos en tránsito, el stock en Full de cada publicación,
// marca los envíos con diferencias y evalúa las alertas de Full. Cada hora.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/stock_full.php   5 * * * *
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('stock_full');
$rec = ml_leer_recepciones_full(15.0);
$st = ml_actualizar_stock_full(max(5.0, tiempo_cron() - 12));
$dif = revisar_diferencias_full();
evaluar_alertas_full();
notificar_alertas_pendientes();
printf("Recepciones: %d (%d pz, %d sin asignar) · stock leído: %d publicaciones, %d errores · envíos con diferencias: %d\n",
    $rec['operaciones'], $rec['piezas'], $rec['sin_asignar'], $st['leidas'], $st['errores'], $dif);
