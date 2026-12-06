<?php
// Llena una base LOCAL con datos de prueba (sección 8). Solo desde la línea de comandos y solo en una base
// cuyo nombre diga "prueba", "test", "local" o "dev": nunca en la de Hostinger.
//   php herramientas/datos_prueba.php                       4 trabajadores, 3 canales, 2 cuentas ML, 2 cuentas de pago,
//                                                           200 productos con códigos y ubicación, 1,000 movimientos y 50 ventas
//   php herramientas/datos_prueba.php --movimientos=100000  además, para medir el rendimiento (herramientas/medir_rendimiento.php)
// Todo entra por las mismas funciones que la app (movimientos, ventas), así que las existencias cuadran.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la línea de comandos.'); }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_DIR . '/controladores.php';

$base = (string)config('db')['name'];
if (!preg_match('/prueba|test|local|dev/i', $base)) {
    fwrite(STDERR, "La base \"$base\" no parece de pruebas (su nombre debe decir prueba, test, local o dev). No se toca.\n");
    exit(2);
}
$movs_extra = 0;
foreach ($argv as $a) if (preg_match('/^--movimientos=(\d+)$/', $a, $m)) $movs_extra = (int)$m[1];
mt_srand(42);

// Un administrador para firmar todo (si no hay, se crea con contraseña al azar que se muestra una vez).
$admin = fila("SELECT id, nombre, usuario, email, rol FROM usuarios WHERE rol = 'admin' AND activo = 1 ORDER BY id LIMIT 1");
if (!$admin) {
    $pass = bin2hex(random_bytes(6));
    q("INSERT INTO usuarios (nombre, usuario, pass_hash, rol) VALUES ('Administrador local', 'admin', ?, 'admin')", [password_hash($pass, PASSWORD_DEFAULT)]);
    $admin = fila("SELECT id, nombre, usuario, email, rol FROM usuarios WHERE usuario = 'admin'");
    echo "Administrador creado: usuario admin, contraseña $pass\n";
}
$GLOBALS['__usuario_api'] = $admin;
$uid = (int)$admin['id'];

/** UPC-A válido (12 dígitos) a partir de un número. */
function upc_prueba(int $n): string
{
    $base = '75' . str_pad((string)$n, 9, '0', STR_PAD_LEFT);
    $s = 0;
    foreach (str_split($base) as $i => $d) $s += (int)$d * ($i % 2 === 0 ? 3 : 1);
    return $base . ((10 - $s % 10) % 10);
}

// Listas
foreach (['P1', 'P2', 'P3', 'P4'] as $piso) foreach (['A', 'B', 'C', 'D', 'E'] as $sec) q('INSERT IGNORE INTO ubicaciones (piso, seccion) VALUES (?, ?)', [$piso, $sec]);
$ubicaciones = array_map('intval', array_column(filas('SELECT id FROM ubicaciones WHERE activo = 1'), 'id'));
foreach (['Ana', 'Beto', 'Caro', 'Dani'] as $t) if (!valor('SELECT 1 FROM trabajadores WHERE nombre = ?', [$t])) q('INSERT INTO trabajadores (nombre) VALUES (?)', [$t]);
$trabajadores = array_map('intval', array_column(filas('SELECT id FROM trabajadores WHERE activo = 1'), 'id'));
foreach (['ML Prueba 1', 'ML Prueba 2'] as $c) q('INSERT IGNORE INTO cuentas_ml (alias) VALUES (?)', [$c]);
foreach (['BBVA prueba', 'Mercado Pago prueba'] as $c) q('INSERT IGNORE INTO cuentas_pago (nombre) VALUES (?)', [$c]);
q("INSERT IGNORE INTO paqueterias (nombre) VALUES ('Estafeta prueba')");
$cuentas_ml = array_map('intval', array_column(filas('SELECT id FROM cuentas_ml WHERE activo = 1 ORDER BY id LIMIT 2'), 'id'));
$paqueteria = (int)valor('SELECT id FROM paqueterias WHERE activo = 1 ORDER BY id LIMIT 1');
echo "Listas listas.\n";

// 200 productos con código, ubicación, costo y precio; entran con una entrada inicial.
$productos = [];
for ($i = 1; $i <= 200; $i++) {
    $sku = sprintf('DP-%03d', $i);
    $id = (int)valor('SELECT id FROM productos WHERE sku = ?', [$sku]);
    if (!$id) {
        $costo = mt_rand(50, 900);
        $id = alta_producto(['nombre' => "Producto de prueba $i", 'sku' => $sku, 'marca_id' => null, 'color_id' => null, 'tipo_id' => null,
            'ubicacion_id' => $ubicaciones[$i % count($ubicaciones)], 'proveedor_id' => null, 'stock_min' => mt_rand(0, 3) ?: null,
            'costo' => (float)$costo, 'precio' => (float)round($costo * 1.8), 'colchon_global' => 0, 'es_kit' => 0],
            ['upc' => upc_prueba($i), 'otros' => [], 'interno' => false, 'compartir' => false]);
        registrar_movimientos([['producto_id' => $id, 'tipo' => 'entrada', 'cantidad' => mt_rand(5, 40), 'referencia' => 'Inventario inicial']], $uid);
    }
    $productos[] = $id;
}
echo "200 productos.\n";

/** Movimientos al azar que nunca dejan existencia negativa. */
function movimientos_al_azar(int $n, array $productos, int $uid): void
{
    $hechos = 0;
    while ($hechos < $n) {
        $ops = [];
        foreach ((array)array_rand(array_flip($productos), min(50, $n - $hechos, count($productos))) as $pid) {
            $stock = (int)valor('SELECT stock - reservado FROM productos WHERE id = ?', [$pid]);
            $r = mt_rand(1, 10);
            if ($r <= 4 || $stock < 2) $ops[] = ['producto_id' => $pid, 'tipo' => 'entrada', 'cantidad' => mt_rand(1, 10)];
            elseif ($r <= 8) $ops[] = ['producto_id' => $pid, 'tipo' => 'salida', 'cantidad' => mt_rand(1, min(3, $stock))];
            elseif ($r === 9) $ops[] = ['producto_id' => $pid, 'tipo' => 'devolucion', 'cantidad' => 1];
            else $ops[] = ['producto_id' => $pid, 'tipo' => 'danado', 'cantidad' => 1, 'motivo' => 'Golpeado'];
        }
        registrar_movimientos($ops, $uid);
        $hechos += count($ops);
    }
}
movimientos_al_azar(800, $productos, $uid);   // + 200 entradas iniciales = 1,000
echo "1,000 movimientos.\n";

// 50 ventas en todos los estados (10 de cada uno).
$canales = filas('SELECT * FROM canales_venta WHERE activo = 1 ORDER BY id LIMIT 3');
for ($i = 1; $i <= 50; $i++) {
    $canal = $canales[$i % count($canales)];
    $d = ['vendedor_id' => $trabajadores[$i % count($trabajadores)], 'surtidor_id' => null, 'fecha_venta' => date('Y-m-d', strtotime('-' . mt_rand(0, 20) . ' days')),
          'canal_id' => (int)$canal['id'], 'cuenta_ml_id' => $canal['pide_cuenta_ml'] ? $cuentas_ml[$i % count($cuentas_ml)] : null,
          'numero_venta' => $canal['pide_numero_venta'] ? 'DP-' . date('ymd') . "-$i" : null, 'telefono' => $canal['pide_telefono'] ? '614' . mt_rand(1000000, 9999999) : null,
          'cuenta_pago_id' => null, 'nota' => null];
    $partidas = [];
    foreach ((array)array_rand(array_flip($productos), mt_rand(1, 3)) as $pid) $partidas[(int)$pid] = 1;
    try {
        $v = registrar_venta($d, $partidas, $uid);
    } catch (RuntimeException $ex) {
        continue;   // número repetido si se corre dos veces el mismo día
    }
    $estado = ['pendiente_surtir', 'surtida', 'empacada', 'despachada', 'cancelada'][$i % 5];
    if ($estado === 'pendiente_surtir') continue;
    if ($estado === 'cancelada') { cancelar_venta($v, $admin, 'Datos de prueba'); continue; }
    foreach (filas('SELECT a.producto_id, a.requeridas, p.sku FROM venta_avance a JOIN productos p ON p.id = a.producto_id WHERE a.venta_id = ?', [$v]) as $a) {
        for ($k = 0; $k < (int)$a['requeridas']; $k++) escanear_en_venta($v, (string)$a['sku'], (int)$a['producto_id'], $uid);
    }
    try { confirmar_salida_venta($v, $admin); } catch (RuntimeException $ex) { continue; }
    if ($estado === 'surtida') continue;
    marcar_empacada($v, $admin);
    if ($estado === 'despachada') marcar_despachada($v, $admin, $paqueteria, 'GUIA-' . $v);
}
echo "50 ventas.\n";

if ($movs_extra > 0) {
    $ini = microtime(true);
    for ($hechos = 0; $hechos < $movs_extra; $hechos += 1000) {
        movimientos_al_azar(min(1000, $movs_extra - $hechos), $productos, $uid);
        printf("\r  %s movimientos extra…", number_format(min($movs_extra, $hechos + 1000)));
    }
    printf("\n%s movimientos extra en %.0f s.\n", number_format($movs_extra), microtime(true) - $ini);
}
echo "Listo. Revisa con: php herramientas/verificar_existencias.php\n";
