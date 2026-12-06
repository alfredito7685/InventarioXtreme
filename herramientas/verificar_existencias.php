<?php
// Prueba de consistencia (regla de oro 0.1): productos.stock debe ser igual a SUM(movimientos.cantidad).
// Solo se corre desde la línea de comandos:   php herramientas/verificar_existencias.php
// Reporta las diferencias y sale con código 1 si hay alguna. NUNCA corrige nada:
// una diferencia se investiga y se arregla con una Corrección.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

// Los productos que se importaron con stock antes de tener movimientos no cuadran por diseño:
// su existencia inicial no tiene renglón. Se reportan aparte para no esconder diferencias reales.
$sql = "SELECT p.id, p.sku, p.nombre, p.stock, COALESCE(s.suma, 0) suma, COALESCE(s.n, 0) n
          FROM productos p
          LEFT JOIN (SELECT producto_id, SUM(cantidad) suma, COUNT(*) n FROM movimientos GROUP BY producto_id) s
                 ON s.producto_id = p.id
         WHERE p.es_kit = 0 AND p.stock <> COALESCE(s.suma, 0)
         ORDER BY p.id";
$difs = filas($sql);
$negativos = (int)valor('SELECT COUNT(*) FROM productos WHERE stock < 0');
$total = (int)valor('SELECT COUNT(*) FROM productos WHERE es_kit = 0');

// Encadenado: cada movimiento debe empezar donde terminó el anterior del mismo producto.
$saltos = (int)valor(
    'SELECT COUNT(*) FROM (
       SELECT stock_antes, LAG(stock_despues) OVER (PARTITION BY producto_id ORDER BY id) previo
         FROM movimientos) t
      WHERE previo IS NOT NULL AND stock_antes <> previo'
);

echo "Productos revisados: $total\n";
echo "Con existencia negativa: $negativos\n";
echo "Movimientos que no empiezan donde terminó el anterior: $saltos\n";
echo 'Diferencias stock vs. suma de movimientos: ' . count($difs) . "\n";
foreach ($difs as $d) {
    $nota = (int)$d['n'] === 0 ? '  (sin movimientos: existencia importada)' : '';
    printf("  #%d %s %s · stock %d · suma %d · diferencia %+d%s\n",
        $d['id'], $d['sku'] ?? '(sin SKU)', $d['nombre'], $d['stock'], $d['suma'], (int)$d['stock'] - (int)$d['suma'], $nota);
}
// Apartado: reservado de cada producto = lo que piden sus ventas pendientes de surtir
// + lo de los envíos a Full que se están preparando (por pieza si es kit).
$debe = [];
foreach (filas("SELECT va.producto_id, SUM(va.requeridas) n FROM venta_avance va
                  JOIN ventas v ON v.id = va.venta_id AND v.estado = 'pendiente_surtir' GROUP BY va.producto_id") as $r) {
    $debe[(int)$r['producto_id']] = (int)$r['n'];
}
foreach (filas("SELECT id FROM envios_full WHERE estado = 'preparando'") as $e) {
    $cant = [];
    foreach (filas('SELECT producto_id, cantidad FROM envio_full_partidas WHERE envio_full_id = ?', [(int)$e['id']]) as $pa) $cant[(int)$pa['producto_id']] = (int)$pa['cantidad'];
    foreach (piezas_envio($cant) as $pid => $n) $debe[(int)$pid] = ($debe[(int)$pid] ?? 0) + (int)$n;
}
$apartado = [];
foreach (filas('SELECT id, nombre, reservado FROM productos WHERE reservado <> 0' . ($debe ? ' OR id IN (' . implode(',', array_keys($debe)) . ')' : '')) as $p) {
    if ((int)$p['reservado'] !== ($debe[(int)$p['id']] ?? 0)) $apartado[] = $p + ['debe' => $debe[(int)$p['id']] ?? 0];
}
echo 'Apartado que no cuadra con las ventas pendientes y los envíos a Full en preparación: ' . count($apartado) . "\n";
foreach ($apartado as $a) {
    printf("  #%d %s · reservado %d · deberían estar apartadas %d\n", $a['id'], $a['nombre'], $a['reservado'], $a['debe']);
}
exit($difs || $negativos || $apartado ? 1 : 0);
