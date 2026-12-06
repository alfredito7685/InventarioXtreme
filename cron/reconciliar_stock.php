<?php
// Compara el stock publicado (ML y tiendas WooCommerce) contra el disponible del inventario y reencola lo que no cuadre.
// Corre de noche en varias vueltas: cada vuelta revisa lo que no se ha revisado en 20 horas.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/reconciliar_stock.php   */10 8-11 * * *  (2:00 a 5:59 a.m. Chihuahua)
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('reconciliar_stock');
$r = ml_reconciliar_stock(max(5.0, tiempo_cron() / 2 - 2));
$w = function_exists('woo_reconciliar_stock') ? woo_reconciliar_stock(tiempo_cron() - 3) : null;
printf("ML: %d revisadas, %d distintas, %d errores%s\n", $r['revisadas'], $r['diferentes'], $r['errores'],
    $w ? sprintf(' · Woo: %d revisadas, %d distintas', $w['revisadas'], $w['diferentes']) : '');
