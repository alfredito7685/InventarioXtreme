<?php
declare(strict_types=1);

/* ---------- Publicaciones externas y su liga con el inventario (7.4, 7.6) ----------
   Los importadores de ML y Woo (etapas 10 y 13) solo traducen y llaman a guardar_publicacion().
   Reglas de liga:
     - Si el SKU de la publicación es el SKU de un producto: se liga solo.
     - Si coincide con un código de barras: se SUGIERE (sugerido_id), no se liga solo.
     - Si no coincide nada: queda en "Publicaciones sin ligar".
   Una liga hecha a mano nunca la cambia una importación posterior. */

/**
 * Inserta o actualiza una publicación. $d: origen, cuenta_ml_id|tienda_woo_id, externo_id, variacion_id,
 * sku_externo, titulo, estado_externo, logistica, user_product_id, inventory_id, kit_ml (kit virtual de ML).
 * Regresa ['id', 'nueva' => bool, 'ligada' => bool].
 */
function guardar_publicacion(array $d): array
{
    $origen = $d['origen'];
    $cuenta = (int)($d['cuenta_ml_id'] ?? 0);
    $tienda = (int)($d['tienda_woo_id'] ?? 0);
    $externo = (string)$d['externo_id'];
    $variacion = (string)($d['variacion_id'] ?? '');
    $sku = ($s = trim((string)($d['sku_externo'] ?? ''))) !== '' ? mb_substr($s, 0, 80) : null;
    $full = ($d['logistica'] ?? '') === 'fulfillment';
    $kit_ml = !empty($d['kit_ml']);   // kit virtual de ML: su stock lo calcula ML (nunca se manda)

    $actual = fila('SELECT * FROM publicaciones WHERE origen = ? AND cuenta_ml_id = ? AND tienda_woo_id = ? AND externo_id = ? AND variacion_id = ?',
        [$origen, $cuenta, $tienda, $externo, $variacion]);
    $campos = [
        'sku_externo' => $sku,
        'titulo' => isset($d['titulo']) ? mb_substr((string)$d['titulo'], 0, 255) : null,
        'estado_externo' => isset($d['estado_externo']) ? mb_substr((string)$d['estado_externo'], 0, 30) : null,
        'logistica' => isset($d['logistica']) ? mb_substr((string)$d['logistica'], 0, 30) : null,
        'user_product_id' => $d['user_product_id'] ?? null,
        'inventory_id' => $d['inventory_id'] ?? null,
        'kit_ml' => $kit_ml ? 1 : 0,
    ];
    if (!$actual) {
        [$producto, $sugerido] = liga_por_sku($sku);
        q('INSERT INTO publicaciones (origen, cuenta_ml_id, tienda_woo_id, externo_id, variacion_id, sku_externo, titulo, estado_externo, logistica,
                                      user_product_id, inventory_id, producto_id, sugerido_id, sincroniza, kit_ml, ligado)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$origen, $cuenta, $tienda, $externo, $variacion, $campos['sku_externo'], $campos['titulo'], $campos['estado_externo'], $campos['logistica'],
             $campos['user_product_id'], $campos['inventory_id'], $producto, $sugerido, $full || $kit_ml ? 0 : 1, $campos['kit_ml'], $producto ? date('Y-m-d H:i:s') : null]);
        $id = (int)db()->lastInsertId();
        if ($producto) encolar_stock([$producto], true);
        return ['id' => $id, 'nueva' => true, 'ligada' => (bool)$producto];
    }
    $id = (int)$actual['id'];
    $sets = $campos;
    // En Full no se manda stock nunca; al salir de Full vuelve a sincronizar.
    // Igual con los kits virtuales de ML.
    if ($full || $kit_ml) $sets['sincroniza'] = 0;
    elseif (($actual['logistica'] ?? '') === 'fulfillment' || !empty($actual['kit_ml'])) $sets['sincroniza'] = 1;
    // Cambió el SKU y la liga fue automática (no a mano): se revisa la liga.
    if ((string)$actual['sku_externo'] !== (string)$sku && !$actual['ligado_por']) {
        [$producto, $sugerido] = liga_por_sku($sku);
        $sets['producto_id'] = $producto;
        $sets['sugerido_id'] = $sugerido;
        $sets['ligado'] = $producto ? date('Y-m-d H:i:s') : null;
    }
    q('UPDATE publicaciones SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($sets))) . ' WHERE id = ?', array_merge(array_values($sets), [$id]));
    $ligado = array_key_exists('producto_id', $sets) ? $sets['producto_id'] : $actual['producto_id'];
    if ($ligado) encolar_stock([(int)$ligado], true);
    return ['id' => $id, 'nueva' => false, 'ligada' => (bool)$ligado];
}

/** [producto_id ligado por SKU, producto sugerido por código de barras]. */
function liga_por_sku(?string $sku): array
{
    if ($sku === null || $sku === '') return [null, null];
    $p = valor('SELECT id FROM productos WHERE sku = ? AND activo = 1', [$sku]);
    if ($p) return [(int)$p, null];
    $sug = buscar_por_codigo($sku);
    return [null, count($sug) === 1 ? (int)$sug[0]['id'] : null];
}

/** Liga (o desliga, con $producto_id null) una publicación a mano. Queda en la bitácora. */
function ligar_publicacion(int $publicacion_id, ?int $producto_id, array $usuario): void
{
    $pub = fila('SELECT * FROM publicaciones WHERE id = ?', [$publicacion_id]);
    if (!$pub) throw new RuntimeException('Esa publicación no existe.');
    $p = null;
    if ($producto_id !== null) {
        $p = fila('SELECT id, nombre, activo FROM productos WHERE id = ?', [$producto_id]);
        if (!$p || !$p['activo']) throw new RuntimeException('Elige un producto activo.');
    }
    $antes = $pub['producto_id'] ? (int)$pub['producto_id'] : null;
    if ($antes === $producto_id) return;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        q('UPDATE publicaciones SET producto_id = ?, sugerido_id = NULL, ligado_por = ?, ligado = ?, ultimo_enviado = NULL WHERE id = ?',
            [$producto_id, $usuario['id'], $producto_id ? date('Y-m-d H:i:s') : null, $publicacion_id]);
        $nombre_antes = $antes ? (string)valor('SELECT nombre FROM productos WHERE id = ?', [$antes]) : null;
        bitacora('publicacion', $usuario['nombre'] . ' ' . ($producto_id ? 'ligó' : 'desligó') . ' la publicación ' . texto_publicacion($pub)
            . ($producto_id ? ' con "' . $p['nombre'] . '"' : '') . ($nombre_antes ? " (antes: \"$nombre_antes\")" : ''), 'publicacion', $publicacion_id);
        encolar_stock(array_filter([$producto_id, $antes]), true);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Liga en bloque las publicaciones elegidas con su producto sugerido. Regresa cuántas ligó. */
function ligar_por_sugerido(array $ids, array $usuario): int
{
    $n = 0;
    foreach (array_map('intval', $ids) as $id) {
        $sug = valor('SELECT sugerido_id FROM publicaciones WHERE id = ? AND producto_id IS NULL AND sugerido_id IS NOT NULL', [$id]);
        if (!$sug) continue;
        ligar_publicacion($id, (int)$sug, $usuario);
        $n++;
    }
    return $n;
}

/** "MLM123 (variación 456) · cuenta X" o "#88 · tienda Y". */
function texto_publicacion(array $pub): string
{
    $t = $pub['externo_id'] . ($pub['variacion_id'] !== '' ? ' (variación ' . $pub['variacion_id'] . ')' : '');
    if ($pub['origen'] === 'ml') return $t . ' · cuenta ' . (string)valor('SELECT alias FROM cuentas_ml WHERE id = ?', [(int)$pub['cuenta_ml_id']]);
    return '#' . $t . ' · tienda ' . (string)valor('SELECT nombre FROM tiendas_woo WHERE id = ?', [(int)$pub['tienda_woo_id']]);
}

/** Publicaciones ACTIVAS sin ligar de una cuenta o tienda (bloquean encender la sincronización). */
function sin_ligar_activas(string $origen, int $id): int
{
    $col = $origen === 'ml' ? 'cuenta_ml_id' : 'tienda_woo_id';
    $activos = $origen === 'ml' ? "('active','paused_sin_stock')" : "('publish')";
    return (int)valor("SELECT COUNT(*) FROM publicaciones WHERE origen = ? AND $col = ? AND producto_id IS NULL
                         AND estado_externo IN $activos AND kit_ml = 0 AND COALESCE(logistica, '') <> 'fulfillment'", [$origen, $id]);
}
