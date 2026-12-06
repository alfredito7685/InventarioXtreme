<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config('db');
    $dsn = "mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function fila(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function filas(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function valor(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

function ajuste_app(string $clave, $defecto = null)
{
    // Caché por petición (en $GLOBALS para que las pruebas puedan vaciarla con olvidar_caches()).
    $cache = &$GLOBALS['__cache_ajustes'];
    if ($cache === null) {
        $cache = [];
        foreach (filas('SELECT clave, valor FROM ajustes_app') as $r) $cache[$r['clave']] = $r['valor'];
    }
    return $cache[$clave] ?? $defecto;
}

/** Vacía las cachés por petición (ajustes, reglas, publicaciones ligadas). La usan las pruebas y los procesos largos. */
function olvidar_caches(): void
{
    unset($GLOBALS['__cache_ajustes'], $GLOBALS['__cache_reglas'], $GLOBALS['__cache_hay_ligadas']);
}
