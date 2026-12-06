<?php
// Corre todas las pruebas (tests/prueba_*.php) con la base de pruebas. Sale con 1 si alguna falla.
//   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php            todas
//   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php woo        solo las que tengan "woo" en el nombre
//   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php --sin-carga  sin la prueba de carga (la más lenta)
declare(strict_types=1);
require __DIR__ . '/_comun.php';

$args = array_slice($argv, 1);
$sin_carga = in_array('--sin-carga', $args, true);
$filtro = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')))[0] ?? null;
foreach (glob(__DIR__ . '/prueba_*.php') as $archivo) {
    if ($sin_carga && str_ends_with($archivo, 'prueba_carga.php')) continue;
    require $archivo;
}
$total = count($GLOBALS['__pruebas'] ?? []);
echo "Pruebas: $total\n";
$fallas = correr_pruebas($filtro);
echo $fallas ? "\n$fallas prueba(s) fallaron.\n" : "\nTodas pasaron.\n";
exit($fallas ? 1 : 0);
