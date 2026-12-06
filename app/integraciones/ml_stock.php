<?php
declare(strict_types=1);

/* ---------- Mercado Libre: envío del disponible (7.7) y reconciliación de stock ----------
   enviar_stock_ml() lo llama sincronizar_stock() (stock_publicado.php) con todas las publicaciones de UN item
   que cambiaron. Regresa [pub_id => null (bien) | texto del error].
   - Cuenta "items": una llamada por item. Sin variaciones: available_quantity. Con variaciones: se leen
     primero las variaciones VIGENTES del item y se mandan TODAS (las que no cambian, solo con su id), porque
     en ML un PUT con "variations" incompleto borra las que faltan.
   - Cuenta "user_products" (multiorigen): una llamada por User Product al depósito del vendedor
     (selling_address), con el x-version que pide ML. CONFIRMAR rutas y encabezado en la documentación vigente.
   Mandar 0 pausa la publicación por falta de stock; mandar más de 0 la reactiva. */

function enviar_stock_ml(int $cuenta_id, string $item_id, array $lista): array
{
    $c = fila('SELECT modo_stock FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$c) return array_fill_keys(array_map(fn($x) => (int)$x[0]['id'], $lista), 'La cuenta ya no existe.');
    return $c['modo_stock'] === 'user_products' ? ml_stock_user_products($cuenta_id, $lista) : ml_stock_items($cuenta_id, $item_id, $lista);
}

function ml_stock_items(int $cuenta_id, string $item_id, array $lista): array
{
    $ids = array_map(fn($x) => (int)$x[0]['id'], $lista);
    $con_variacion = array_filter($lista, fn($x) => (string)$x[0]['variacion_id'] !== '');
    if (!$con_variacion) {
        $valor = (int)$lista[0][1];
        $r = ml_api($cuenta_id, 'PUT', '/items/' . rawurlencode($item_id), ['available_quantity' => $valor]);
        return array_fill_keys($ids, ml_error_de($r));
    }
    // Variaciones vigentes en ML (si hubiera una nueva que no conocemos, no se borra).
    $actual = ml_api($cuenta_id, 'GET', '/items/' . rawurlencode($item_id) . '?attributes=id,variations');
    if ($actual['http'] !== 200 || !is_array($actual['datos'])) return array_fill_keys($ids, ml_error_de($actual) ?? 'No se pudieron leer las variaciones');
    $vigentes = array_map(fn($v) => (string)$v['id'], (array)($actual['datos']['variations'] ?? []));
    $out = [];
    $nuevas = [];
    foreach ($lista as [$pub, $valor]) {
        if (!in_array((string)$pub['variacion_id'], $vigentes, true)) { $out[(int)$pub['id']] = 'La variación ya no existe en Mercado Libre'; continue; }
        $nuevas[(string)$pub['variacion_id']] = (int)$valor;
    }
    if (!$nuevas) return $out;
    $variaciones = array_map(fn($vid) => isset($nuevas[$vid]) ? ['id' => is_numeric($vid) ? (int)$vid : $vid, 'available_quantity' => $nuevas[$vid]] : ['id' => is_numeric($vid) ? (int)$vid : $vid], $vigentes);
    $r = ml_api($cuenta_id, 'PUT', '/items/' . rawurlencode($item_id), ['variations' => $variaciones]);
    $err = ml_error_de($r);
    foreach ($lista as [$pub]) $out[(int)$pub['id']] ??= $err;
    return $out;
}

function ml_stock_user_products(int $cuenta_id, array $lista): array
{
    $out = [];
    foreach ($lista as [$pub, $valor]) {
        $up = (string)($pub['user_product_id'] ?? '');
        if ($up === '') { $out[(int)$pub['id']] = 'La publicación no tiene User Product: vuelve a importar las publicaciones de la cuenta.'; continue; }
        $g = ml_api($cuenta_id, 'GET', '/user-products/' . rawurlencode($up) . '/stock');
        if ($g['http'] !== 200) { $out[(int)$pub['id']] = ml_error_de($g) ?? 'No se pudo leer el stock del User Product'; continue; }
        $version = (string)($g['encabezados']['x-version'] ?? '');
        $r = ml_api($cuenta_id, 'PUT', '/user-products/' . rawurlencode($up) . '/stock/type/selling_address', ['quantity' => (int)$valor],
            $version !== '' ? ['x-version: ' . $version] : []);
        $out[(int)$pub['id']] = ml_error_de($r);
    }
    return $out;
}

/** null si la respuesta es 2xx; si no, el error legible. */
function ml_error_de(array $r): ?string
{
    if ($r['http'] >= 200 && $r['http'] < 300) return null;
    $msg = is_array($r['datos']) ? (string)($r['datos']['message'] ?? $r['datos']['error'] ?? '') : '';
    return mb_substr('Mercado Libre respondió ' . ($r['http'] ?: 'sin conexión') . ($msg !== '' ? ": $msg" : '') . ($r['error'] ? ' (' . $r['error'] . ')' : ''), 0, 500);
}

/* ---------- Reconciliación de stock (cada noche, en varias vueltas) ----------
   Lee el stock publicado de cada publicación ligada (multiget de 20 en 20) y lo compara contra disponible_para().
   Si no cuadra: lo reencola (se vuelve a mandar) y lo anota en "Diferencias de stock". Si la misma publicación
   no cuadra 3 noches seguidas, aviso: probablemente alguien la cambia a mano en ML.
   Cada vuelta toma las publicaciones que no se han revisado en 20 horas, así la noche se reparte en varias vueltas. */

function ml_reconciliar_stock(float $segundos = 40.0, ?int $solo_cuenta = null): array
{
    $r = ['revisadas' => 0, 'diferentes' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $w = $solo_cuenta ? ' AND id = ' . (int)$solo_cuenta : '';
    $cuentas = filas("SELECT id, alias, modo_stock FROM cuentas_ml WHERE activo = 1 AND estado_conexion = 'conectada' AND sincronizar_stock = 1$w");
    foreach ($cuentas as $c) {
        while (microtime(true) < $limite) {
            $pubs = filas("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND producto_id IS NOT NULL AND sincroniza = 1
                             AND COALESCE(logistica, '') <> 'fulfillment' AND (revisado IS NULL OR revisado < NOW() - INTERVAL 20 HOUR)
                           ORDER BY revisado IS NOT NULL, revisado, externo_id LIMIT 60", [(int)$c['id']]);
            if (!$pubs) break;
            try {
                $externo = $c['modo_stock'] === 'user_products' ? ml_stock_publicado_up((int)$c['id'], $pubs) : ml_stock_publicado_items((int)$c['id'], $pubs);
            } catch (Throwable $ex) {
                $r['errores']++;
                q('UPDATE cuentas_ml SET ultimo_error = ? WHERE id = ?', [mb_substr('Reconciliar stock: ' . $ex->getMessage(), 0, 500), (int)$c['id']]);
                break;
            }
            foreach ($pubs as $pub) {
                $r['revisadas']++;
                $tiene = $externo[(int)$pub['id']] ?? null;
                if (anotar_revision_stock($pub, $tiene)) $r['diferentes']++;
            }
        }
        q('UPDATE cuentas_ml SET ultima_reconciliacion = NOW() WHERE id = ?', [(int)$c['id']]);
    }
    return $r;
}

/** [pub_id => cantidad publicada] con multiget de 20 items por llamada. */
function ml_stock_publicado_items(int $cuenta_id, array $pubs): array
{
    $por_item = [];
    foreach ($pubs as $p) $por_item[(string)$p['externo_id']][] = $p;
    $out = [];
    foreach (array_chunk(array_keys($por_item), 20) as $grupo) {
        $multi = ml_api_ok($cuenta_id, 'GET', '/items?' . http_build_query(['ids' => implode(',', $grupo), 'attributes' => 'id,status,sub_status,available_quantity,variations']));
        foreach ($multi as $m) {
            $b = $m['body'] ?? null;
            if ((int)($m['code'] ?? 0) !== 200 || !is_array($b)) continue;
            $vars = [];
            foreach ((array)($b['variations'] ?? []) as $v) $vars[(string)$v['id']] = (int)($v['available_quantity'] ?? 0);
            foreach ($por_item[(string)$b['id']] ?? [] as $p) {
                $out[(int)$p['id']] = (string)$p['variacion_id'] === '' ? (int)($b['available_quantity'] ?? 0) : ($vars[(string)$p['variacion_id']] ?? null);
            }
        }
    }
    return $out;
}

/** [pub_id => cantidad en el depósito del vendedor] para cuentas multiorigen. */
function ml_stock_publicado_up(int $cuenta_id, array $pubs): array
{
    $out = [];
    foreach ($pubs as $p) {
        if (!$p['user_product_id']) continue;
        $d = ml_api_ok($cuenta_id, 'GET', '/user-products/' . rawurlencode((string)$p['user_product_id']) . '/stock');
        $n = 0;
        foreach ((array)($d['locations'] ?? []) as $l) if (($l['type'] ?? '') === 'selling_address') $n += (int)($l['quantity'] ?? 0);
        $out[(int)$p['id']] = $n;
    }
    return $out;
}

/**
 * Guarda lo que dice la plataforma y lo compara con lo que debería decir. Regresa true si no cuadra.
 * (La usan ML y WooCommerce.)
 */
function anotar_revision_stock(array $pub, ?int $tiene): bool
{
    $deberia = disponible_para($pub);
    if ($tiene === null || $deberia === null) {
        q('UPDATE publicaciones SET revisado = NOW() WHERE id = ?', [(int)$pub['id']]);
        return false;
    }
    // Si hay un envío pendiente en la cola, la diferencia es esperada: no se cuenta.
    $en_cola = (bool)valor('SELECT 1 FROM cola_stock WHERE producto_id = ?', [(int)$pub['producto_id']]);
    if ($tiene === $deberia || $en_cola) {
        q('UPDATE publicaciones SET stock_externo = ?, revisado = NOW(), diferencias_seguidas = IF(? = ?, 0, diferencias_seguidas) WHERE id = ?',
            [$tiene, $tiene, $deberia, (int)$pub['id']]);
        return false;
    }
    q('UPDATE publicaciones SET stock_externo = ?, revisado = NOW(), diferencias_seguidas = LEAST(255, diferencias_seguidas + 1), ultimo_enviado = NULL WHERE id = ?',
        [$tiene, (int)$pub['id']]);
    encolar_stock([(int)$pub['producto_id']], true);
    if ((int)$pub['diferencias_seguidas'] + 1 === 3) {
        crear_aviso('stock_diferente', 'pub:' . $pub['id'] . ':' . date('Y-m-d'),
            'La publicación ' . texto_publicacion($pub) . " lleva 3 noches con un stock distinto al del inventario (dice $tiene, debería decir $deberia). Probablemente alguien la cambia a mano en la plataforma.",
            false, null, $pub['origen'] === 'ml' ? (int)$pub['cuenta_ml_id'] : null, $pub['origen'] === 'woo' ? (int)$pub['tienda_woo_id'] : null);
    }
    return true;
}
