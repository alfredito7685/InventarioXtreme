<?php
// Mide lo que más pesa en la app con los datos que haya (sección 5: el panel debe cargar en menos de 1 s con
// 100,000 movimientos). Solo desde la línea de comandos. No escribe nada.
//   php herramientas/datos_prueba.php --movimientos=100000     (en una base local)
//   php herramientas/medir_rendimiento.php
// Sale con 1 si algo tarda más de 1 segundo.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la línea de comandos.'); }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_DIR . '/controladores.php';
$GLOBALS['__usuario_api'] = fila("SELECT id, nombre, usuario, email, rol FROM usuarios WHERE rol = 'admin' AND activo = 1 ORDER BY id LIMIT 1");

$medir = function (string $nombre, callable $fn) use (&$lentas): void {
    $ini = microtime(true);
    $fn();
    $ms = (microtime(true) - $ini) * 1000;
    printf("  %-46s %7.0f ms%s\n", $nombre, $ms, $ms > 1000 ? '  ← LENTO' : '');
    if ($ms > 1000) $lentas++;
};
$lentas = 0;
printf("Movimientos: %s · productos: %s · ventas: %s\n\n", number_format((int)valor('SELECT COUNT(*) FROM movimientos')),
    number_format((int)valor('SELECT COUNT(*) FROM productos')), number_format((int)valor('SELECT COUNT(*) FROM ventas')));

foreach (['dia', 'semana', 'mes'] as $per) {
    $r = rango_periodo($per, date('Y-m-d'));
    $medir("Panel ($per): métricas + comparación + gráfica", function () use ($r) {
        metricas_periodo($r['inicio'], $r['fin']);
        metricas_periodo($r['ant_inicio'], $r['ant_fin']);
        serie_periodo($r);
        pedidos_por_etapa($r['inicio'], $r['fin']);
        productividad_periodo($r['inicio'], $r['fin']);
        ventas_por_canal($r['inicio'], $r['fin']);
        top_productos_periodo($r['inicio'], $r['fin']);
    });
}
$medir('Historial: primera página (25)', fn() => paginar('SELECT COUNT(*) FROM movimientos m', sql_movimientos() . ' ORDER BY m.id DESC', [], 25));
$medir('Historial de un producto', fn() => filas(sql_movimientos() . ' WHERE m.producto_id = ? ORDER BY m.id DESC LIMIT 50', [(int)valor('SELECT producto_id FROM movimientos ORDER BY id DESC LIMIT 1')]));
$medir('Búsqueda de productos', fn() => buscar_productos('prueba 1', 20));
$medir('Por resurtir', fn() => contar_resurtir());
$medir('Contadores del menú', fn() => contadores_menu());
$medir('Ritmo de venta de 50 productos', function () {
    foreach (array_column(filas('SELECT id, stock FROM productos WHERE es_kit = 0 LIMIT 50'), 'stock', 'id') as $id => $stock) ritmo_venta((int)$id, (int)$stock);
});
$medir('Cobertura en Full', fn() => cobertura_full());

echo $lentas ? "\n$lentas consulta(s) tardaron más de 1 s: revisa índices o una tabla de resumen diario.\n" : "\nTodo por debajo de 1 s.\n";
exit($lentas ? 1 : 0);
