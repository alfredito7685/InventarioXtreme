<?php
// Base de las pruebas (sección 8). Scripts PHP sin dependencias; salen con código 1 si algo falla.
// Usan SU PROPIA base: se borra y se vuelve a crear desde sql/schema.sql en cada prueba.
//   1. Crea una base vacía cuyo nombre diga "prueba" o "test" (por ejemplo inventario_pruebas).
//   2. Copia config.example.php como config.pruebas.php con esa base, depurar => true y una llave_cifrado.
//   3. INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la línea de comandos.'); }
if (!getenv('INVENTARIO_CONFIG')) {
    fwrite(STDERR, "Las pruebas borran la base. Córrelas con su propia configuración:\n  INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php\n");
    exit(2);
}
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_DIR . '/controladores.php';
require __DIR__ . '/simuladores/ml_falso.php';
require __DIR__ . '/simuladores/woo_falso.php';
require __DIR__ . '/simuladores/telegram_falso.php';

if (!preg_match('/prueba|test/i', (string)config('db')['name'])) {
    fwrite(STDERR, "La base de config.pruebas.php debe llamarse con \"prueba\" o \"test\" (las pruebas la borran).\n");
    exit(2);
}
$_SESSION = [];

/* ---------- Base de datos ---------- */

/** Borra todas las tablas y carga sql/schema.sql. Deja: admin (1), Integraciones (2), bodega (3), paquetería (4), compras (5). */
function reiniciar_bd(): void
{
    $pdo = db();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) $pdo->exec("DROP TABLE `$t`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $sql = preg_replace('/--[^\n]*/', '', (string)file_get_contents(BASE_DIR . '/sql/schema.sql'));
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) as $st) if (trim($st) !== '') $pdo->exec($st);

    $hash = password_hash('prueba-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT);
    foreach ([[1, 'Admin Prueba', 'admin', 'admin', 1], [2, 'Integraciones (automático)', USUARIO_INTEGRACIONES, 'admin', 0],
              [3, 'Bodega Prueba', 'bodega', 'bodega', 1], [4, 'Paquetería Prueba', 'paqueteria', 'paqueteria', 1],
              [5, 'Compras Prueba', 'compras', 'compras', 1]] as [$id, $nombre, $usuario, $rol, $activo]) {
        q('INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (?,?,?,?,?,?)', [$id, $nombre, $usuario, $hash, $rol, $activo]);
    }
    q("INSERT INTO trabajadores (id, nombre) VALUES (1, 'Vendedor Prueba')");
    q("INSERT INTO paqueterias (id, nombre) VALUES (1, 'Paquetería Prueba') ON DUPLICATE KEY UPDATE nombre = nombre");
    q("INSERT INTO ubicaciones (id, piso, seccion) VALUES (1, 'P1', 'A1')");
    olvidar_caches();
    como('admin');
    $GLOBALS['__transporte_http'] = null;
    $GLOBALS['__sin_esperas'] = true;
}

/** Actúa como un usuario de ese rol (mismo mecanismo que la API: no hace falta sesión). */
function como(string $rol): array
{
    $id = ['admin' => 1, 'integraciones' => 2, 'bodega' => 3, 'paqueteria' => 4, 'compras' => 5][$rol];
    $u = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = ?', [$id]);
    return $GLOBALS['__usuario_api'] = $u;
}

/* ---------- Datos de prueba ---------- */

/** Producto con existencia (entra por un movimiento de entrada, como en la app). */
function producto_prueba(string $sku, int $stock = 0, array $extra = []): int
{
    $d = ['nombre' => $extra['nombre'] ?? "Producto $sku", 'sku' => $sku, 'marca_id' => null, 'color_id' => null, 'tipo_id' => null,
          'ubicacion_id' => 1, 'proveedor_id' => null, 'stock_min' => $extra['stock_min'] ?? null, 'costo' => $extra['costo'] ?? 100.0,
          'precio' => $extra['precio'] ?? 200.0, 'colchon_global' => $extra['colchon_global'] ?? 0, 'es_kit' => !empty($extra['piezas']) ? 1 : 0];
    $id = alta_producto($d, ['upc' => $extra['upc'] ?? '', 'otros' => [], 'interno' => false, 'compartir' => false]);
    foreach ($extra['piezas'] ?? [] as $pieza => $cant) q('INSERT INTO kit_piezas (kit_id, pieza_id, cantidad) VALUES (?,?,?)', [$id, $pieza, $cant]);
    if ($stock > 0) registrar_movimientos([['producto_id' => $id, 'tipo' => 'entrada', 'cantidad' => $stock]], 1);
    return $id;
}

/** Venta manual por WhatsApp (o por el canal que se pida) con sus partidas [producto_id => cantidad]. */
function venta_prueba(array $partidas, array $extra = []): int
{
    $d = ['vendedor_id' => 1, 'surtidor_id' => null, 'fecha_venta' => date('Y-m-d'), 'canal_id' => $extra['canal_id'] ?? 2, 'cuenta_ml_id' => $extra['cuenta_ml_id'] ?? null,
          'numero_venta' => $extra['numero_venta'] ?? null, 'telefono' => ($extra['canal_id'] ?? 2) === 2 ? '6141234567' : null, 'cuenta_pago_id' => null, 'nota' => null];
    return registrar_venta($d, $partidas, 1, $extra['id_cliente'] ?? null);
}

/** Escanea todo lo que pide la venta (por SKU). */
function escanear_todo(int $venta_id): void
{
    foreach (filas('SELECT a.producto_id, a.requeridas, a.escaneadas, p.sku FROM venta_avance a JOIN productos p ON p.id = a.producto_id WHERE a.venta_id = ?', [$venta_id]) as $a) {
        for ($i = (int)$a['escaneadas']; $i < (int)$a['requeridas']; $i++) escanear_en_venta($venta_id, (string)$a['sku'], (int)$a['producto_id'], 1);
    }
}

function stock_de(int $pid): array
{
    return fila('SELECT stock, reservado FROM productos WHERE id = ?', [$pid]);
}

/** Cuenta de ML conectada (tokens falsos cifrados) en modo real, lista para el simulador. */
function cuenta_ml_prueba(int $id = 1, array $extra = []): int
{
    q('INSERT INTO cuentas_ml (id, alias) VALUES (?, ?) ON DUPLICATE KEY UPDATE alias = alias', [$id, "Cuenta $id"]);
    q("UPDATE cuentas_ml SET ml_user_id = ?, nickname = ?, estado_conexion = 'conectada', access_token_cifrado = ?, refresh_token_cifrado = ?,
                             token_expira = NOW() + INTERVAL 5 HOUR, modo_ventas = ?, sincronizar_stock = ? WHERE id = ?",
        [110 + $id, "VENDEDOR_$id", cifrar('APP_USR-inicial'), cifrar('TG-inicial'), $extra['modo_ventas'] ?? 'real', $extra['sincronizar_stock'] ?? 1, $id]);
    return $id;
}

/** Tienda Woo de prueba con llaves y secreto cifrados. */
function tienda_woo_prueba(string $secreto = 'secreto-webhook', array $extra = []): int
{
    $nombre = $extra['nombre'] ?? 'Prueba';
    q("INSERT INTO canales_venta (nombre, pide_numero_venta, orden) VALUES (?, 1, 9)", ["Página: $nombre"]);
    $canal = (int)db()->lastInsertId();
    q('INSERT INTO tiendas_woo (nombre, url_base, canal_id, consumer_key_cifrado, consumer_secret_cifrado, webhook_secret_cifrado, estados_que_crean_venta, sincronizar_stock)
       VALUES (?,?,?,?,?,?,?,?)', [$nombre, 'https://tienda.prueba', $canal, cifrar('ck_prueba'), cifrar('cs_prueba'), cifrar($secreto), $extra['estados'] ?? 'processing', $extra['sincronizar_stock'] ?? 1]);
    return (int)db()->lastInsertId();
}

/** Un solo transporte para los dos simuladores (ML por su dominio; todo lo demás es Woo). */
function transporte_simulado(): void
{
    $ml = $GLOBALS['ml_falso'] ?? null;
    $woo = $GLOBALS['woo_falso'] ?? null;
    if ($ml === null) ml_falso_iniciar();
    if ($woo === null) woo_falso_iniciar();
    usar_transporte(fn($m, $url, $enc, $cuerpo) => str_contains($url, 'mercadolibre.com') ? ml_falso_transporte($m, $url, $enc, $cuerpo) : woo_falso_transporte($m, $url, $enc, $cuerpo));
}

function simuladores_limpios(int $ml_user = 111): void
{
    ml_falso_iniciar($ml_user);
    woo_falso_iniciar();
    transporte_simulado();
}

/** Liga una publicación a un producto como lo haría una persona. */
function publicacion_ligada(string $origen, int $destino, string $externo, string $variacion, int $producto_id, array $extra = []): int
{
    $res = guardar_publicacion(['origen' => $origen, $origen === 'ml' ? 'cuenta_ml_id' : 'tienda_woo_id' => $destino, 'externo_id' => $externo,
                                'variacion_id' => $variacion, 'sku_externo' => $extra['sku'] ?? null, 'titulo' => 'Prueba ' . $externo,
                                'estado_externo' => $extra['estado'] ?? ($origen === 'ml' ? 'active' : 'publish'), 'logistica' => $extra['logistica'] ?? null,
                                'inventory_id' => $extra['inventory_id'] ?? null, 'user_product_id' => $extra['up'] ?? null, 'kit_ml' => $extra['kit_ml'] ?? false]);
    q('UPDATE publicaciones SET producto_id = ?, ligado_por = 1, ligado = NOW() WHERE id = ?', [$producto_id, $res['id']]);
    return $res['id'];
}

/** Procesa la bandeja y la cola de stock hasta vaciarlas (como lo harían los cron). */
function correr_trabajadores(): void
{
    for ($i = 0; $i < 20; $i++) {
        q("UPDATE eventos_entrantes SET siguiente_intento = NOW() WHERE estado = 'pendiente'");
        q('UPDATE cola_stock SET siguiente_intento = NOW()');
        $e = procesar_eventos(500, 60);
        $s = sincronizar_stock(500, 60);
        if (!$e['hechos'] && !$e['ignorados'] && !$e['errores'] && !$s['productos']) return;
    }
}

/** Corre herramientas/verificar_existencias.php y regresa su código de salida y lo que imprimió. */
function verificar_existencias(): array
{
    $salida = [];
    $codigo = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_DIR . '/herramientas/verificar_existencias.php') . ' 2>&1', $salida, $codigo);
    return [$codigo, implode("\n", $salida)];
}

/** Corre varias acciones de tests/_ayudante.php al mismo tiempo, cada una en su proceso. Regresa lo que imprimió cada una. */
function en_paralelo(array $lista_args): array
{
    $procs = [];
    foreach ($lista_args as $i => $args) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_ayudante.php') . ' ' . implode(' ', array_map('escapeshellarg', array_map('strval', $args)));
        $procs[$i] = [proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos), $tubos];
    }
    $out = [];
    foreach ($procs as $i => [$p, $tubos]) {
        $out[$i] = trim((string)stream_get_contents($tubos[1]));
        $err = trim((string)stream_get_contents($tubos[2]));
        fclose($tubos[1]);
        fclose($tubos[2]);
        proc_close($p);
        if ($err !== '') $out[$i] .= " [stderr: $err]";
    }
    return $out;
}

/** Actúa como una llave de la API con estos permisos (ver PERMISOS_API). */
function como_api(array $permisos_api): void
{
    $permisos = [];
    foreach ($permisos_api as $p) foreach (PERMISOS_API[$p][1] as $x) $permisos[$x] = true;
    $GLOBALS['__usuario_api'] = ['id' => 2, 'nombre' => 'API "prueba"', 'usuario' => USUARIO_INTEGRACIONES, 'email' => null,
                                 'rol' => isset($permisos['ventas_cancelar']) ? 'admin' : 'api', 'permisos' => array_keys($permisos)];
}

/* ---------- Afirmaciones ---------- */

final class FalloPrueba extends RuntimeException {}

function afirmar(bool $cond, string $msg): void
{
    if (!$cond) throw new FalloPrueba($msg);
}

function igual($esperado, $real, string $msg): void
{
    if ($esperado !== $real) throw new FalloPrueba($msg . ' · esperado ' . var_export($esperado, true) . ', salió ' . var_export($real, true));
}

/** Afirma que $fn lanza una excepción (opcionalmente con un texto). Regresa el mensaje. */
function falla(callable $fn, string $msg, ?string $contiene = null): string
{
    try {
        $fn();
    } catch (FalloPrueba $ex) {
        throw $ex;
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        if ($contiene !== null) afirmar(str_contains($ex->getMessage(), $contiene), "$msg · el error fue: " . $ex->getMessage());
        return $ex->getMessage();
    }
    throw new FalloPrueba("$msg · no lanzó error");
}

/* ---------- Registro y ejecución ---------- */

function prueba(string $nombre, callable $fn): void
{
    $GLOBALS['__pruebas'][] = [$nombre, $fn];
}

/** Corre las pruebas registradas (cada una con la base limpia). Regresa cuántas fallaron. */
function correr_pruebas(?string $filtro = null): int
{
    $fallas = 0;
    foreach ($GLOBALS['__pruebas'] ?? [] as [$nombre, $fn]) {
        if ($filtro !== null && !str_contains(mb_strtolower($nombre), mb_strtolower($filtro))) continue;
        $ini = microtime(true);
        try {
            reiniciar_bd();
            $fn();
            printf("  ✓ %s (%.1f s)\n", $nombre, microtime(true) - $ini);
        } catch (Throwable $ex) {
            if (db()->inTransaction()) db()->rollBack();
            $fallas++;
            printf("  ✗ %s\n      %s%s\n", $nombre, $ex->getMessage(), $ex instanceof FalloPrueba ? '' : ' (' . basename($ex->getFile()) . ':' . $ex->getLine() . ')');
        }
    }
    return $fallas;
}
