<?php
// Prueba 29 de la sección 8: carga. 500 ventas repartidas en 11 cuentas de ML y 3 tiendas Woo, con existencias
// limitadas, notificaciones repetidas y cancelaciones, procesadas como lo harían los cron (cada "minuto" simulado).
// Al final: verificar_existencias.php sin diferencias, lo publicado igual a lo calculado en todas las vías,
// ninguna venta duplicada y toda sobreventa marcada "Sin stock".
declare(strict_types=1);

prueba('29 · Carga: 500 ventas en 11 cuentas y 3 tiendas con existencias limitadas', function () {
    mt_srand(2026);
    simuladores_limpios();
    $productos = [];
    for ($p = 1; $p <= 30; $p++) $productos[$p] = producto_prueba("C$p", 10);   // 300 piezas para ~750 pedidas: habrá sobreventa
    $cuentas = range(1, 11);
    foreach ($cuentas as $c) {
        cuenta_ml_prueba($c);
        foreach ($productos as $p => $pid) {
            $item = 'MLM' . ($c * 100 + $p);
            ml_falso_item($item, ['seller_sku' => "C$p"]);
            publicacion_ligada('ml', $c, $item, '', $pid);
        }
    }
    $tiendas = [];
    foreach (['Uno', 'Dos', 'Tres'] as $i => $nombre) {
        $t = tienda_woo_prueba("secreto-$i", ['nombre' => $nombre]);
        $tiendas[$t] = "secreto-$i";
        foreach ($productos as $p => $pid) {
            $wid = ($i + 1) * 1000 + $p;
            woo_falso_producto($wid, ['sku' => "C$p"]);
            publicacion_ligada('woo', $t, (string)$wid, '', $pid);
        }
    }
    encolar_stock(array_values($productos), true);
    correr_trabajadores();

    $esperadas = [];   // número de venta → true
    $ini = microtime(true);
    for ($i = 1; $i <= 500; $i++) {
        $p = mt_rand(1, 30);
        $cant = mt_rand(1, 2);
        if (mt_rand(1, 14) <= 11) {
            $c = $cuentas[array_rand($cuentas)];
            $oid = 10000 + $i;
            orden_ml($oid, 'MLM' . ($c * 100 + $p), "C$p", $cant);
            $veces = mt_rand(1, 10) === 1 ? 3 : 1;   // 10 % llegan repetidas
            for ($k = 0; $k < $veces; $k++) notificar_ml($c, 'orders_v2', "/orders/$oid", "n$k");
            $esperadas["ml:$c:$oid"] = $oid;
        } else {
            $t = array_rand($tiendas);
            $oid = 20000 + $i;
            $wid = (array_search($t, array_keys($tiendas), true) + 1) * 1000 + $p;
            $pedido = ['id' => $oid, 'number' => (string)$oid, 'status' => 'processing', 'date_created_gmt' => gmdate('Y-m-d\TH:i:s'),
                       'line_items' => [['product_id' => $wid, 'variation_id' => 0, 'sku' => "C$p", 'quantity' => $cant, 'total' => (string)(150 * $cant), 'total_tax' => '0']]];
            woo_falso_pedido($oid, $pedido);
            [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, $tiendas[$t], "e$oid");
            woo_recibir_webhook($t, $cuerpo, $enc);
            if (mt_rand(1, 10) === 1) woo_recibir_webhook($t, $cuerpo, $enc);   // Woo reintenta
            $esperadas["woo:$t:$oid"] = $oid;
        }
        // Cada 25 pedidos corren los cron (un "minuto"); a veces se cancela una venta pendiente en la plataforma.
        if ($i % 25 === 0) {
            correr_trabajadores();
            $v = fila("SELECT * FROM ventas WHERE estado = 'pendiente_surtir' AND origen = 'api_ml' ORDER BY RAND(" . $i . ') LIMIT 1');
            if ($v) {
                $oid = (int)valor('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ? LIMIT 1', [$v['id']]);
                $GLOBALS['ml_falso']['ordenes'][$oid]['status'] = 'cancelled';
                notificar_ml((int)$v['cuenta_ml_id'], 'orders_v2', "/orders/$oid", "cancel$oid");
            }
            // La bodega surte algunas pendientes que sí tienen piezas.
            foreach (filas("SELECT id FROM ventas WHERE estado = 'pendiente_surtir' AND sin_stock = 0 AND requiere_revision = 0 ORDER BY id LIMIT 3") as $s) {
                try { escanear_todo((int)$s['id']); confirmar_salida_venta((int)$s['id'], como('admin')); } catch (RuntimeException $ex) { /* sin piezas: se queda pendiente */ }
            }
        }
    }
    correr_trabajadores();
    $segundos = microtime(true) - $ini;

    // 1. Ninguna venta duplicada y ninguna perdida.
    igual(count($esperadas), (int)valor('SELECT COUNT(*) FROM ventas'), 'Una venta por pedido');
    igual(0, (int)valor("SELECT COUNT(*) FROM (SELECT canal_id, cuenta_ml_id, tienda_woo_id, numero_venta FROM ventas
                                               GROUP BY canal_id, cuenta_ml_id, tienda_woo_id, numero_venta HAVING COUNT(*) > 1) d"), 'Sin números repetidos');
    igual(0, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE estado IN ('pendiente','procesando','error')"), 'Bandeja vacía');

    // 2. Existencias cuadran con los movimientos y lo apartado con las ventas.
    [$codigo, $texto] = verificar_existencias();
    igual(0, $codigo, "verificar_existencias.php:\n$texto");

    // 3. Lo publicado en las 14 vías es lo calculado.
    $mal = [];
    foreach (filas("SELECT * FROM publicaciones WHERE producto_id IS NOT NULL AND sincroniza = 1") as $pub) {
        $debe = disponible_para($pub);
        $hay = $pub['origen'] === 'ml' ? (int)$GLOBALS['ml_falso']['items'][$pub['externo_id']]['available_quantity']
                                        : (int)$GLOBALS['woo_falso']['productos'][(int)$pub['externo_id']]['stock_quantity'];
        if ($debe !== null && $debe !== $hay) $mal[] = "{$pub['origen']} {$pub['externo_id']}: publica $hay, debe $debe";
    }
    igual([], array_slice($mal, 0, 10), 'Publicaciones con stock distinto (' . count($mal) . ')');

    // 4. Toda sobreventa quedó marcada "Sin stock".
    $sin_marca = filas("SELECT p.id, p.sku, p.stock, p.reservado FROM productos p WHERE p.reservado > p.stock
                          AND NOT EXISTS (SELECT 1 FROM venta_avance a JOIN ventas v ON v.id = a.venta_id
                                           WHERE a.producto_id = p.id AND v.estado = 'pendiente_surtir' AND v.sin_stock = 1)");
    igual([], $sin_marca, 'Productos sobrevendidos sin ninguna venta marcada');
    afirmar((int)valor('SELECT COUNT(*) FROM ventas WHERE sin_stock = 1') > 0, 'La prueba sí provocó sobreventas');
    printf("      (%d ventas, %d sin stock, %.1f s)\n", count($esperadas), (int)valor('SELECT COUNT(*) FROM ventas WHERE sin_stock = 1'), $segundos);
});
