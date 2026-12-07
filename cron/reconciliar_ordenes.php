<?php
// Revisa las órdenes de las últimas 48 horas de cada cuenta de ML y los pedidos de cada tienda WooCommerce: las pagadas sin venta y las canceladas
// con venta activa se mandan a la bandeja de eventos. Una notificación perdida no se vuelve una venta perdida.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/reconciliar_ordenes.php   */15 * * * *
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('reconciliar_ordenes');
$r = ml_reconciliar_ordenes(tiempo_cron() - 5);
printf("Cuentas: %d · órdenes revisadas: %d · encoladas: %d · errores: %d\n", $r['cuentas'], $r['revisadas'], $r['encoladas'], $r['errores']);
$w = woo_reconciliar_pedidos();
printf("WooCommerce: pedidos revisados: %d · encolados: %d · errores: %d\n", $w['revisados'], $w['encolados'], $w['errores']);
// Fase B y F: avisos de despacho (por vencer y atrasados) y notificaciones que ML no pudo entregar.
if (tiempo_cron() > 8) {
    $a = ml_revisar_atrasos(min(10.0, tiempo_cron() - 6));
    printf("Despacho: %d por vencer · %d atrasados\n", $a['por_vencer'], $a['atrasados']);
    // 012: paquetes divididos por ML que siguen sin sus envíos nuevos después de 24 horas.
    printf("Divisiones sin envíos nuevos: %d avisos\n", ml_revisar_divisiones());
}
if (tiempo_cron() > 6) {
    $mf = ml_leer_notificaciones_perdidas(min(10.0, tiempo_cron() - 4));
    printf("Notificaciones perdidas: %d leídas · %d nuevas a la bandeja\n", $mf['leidas'], $mf['nuevas']);
}
