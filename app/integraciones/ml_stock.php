<?php
declare(strict_types=1);

/* ---------- Mercado Libre: envío del disponible (7.7, corregido en 009) y reconciliación de stock ----------
   enviar_stock_ml() lo llama sincronizar_stock() (stock_publicado.php) con un grupo de publicaciones que
   cambiaron. $destino es el item ("MLM123") o, en cuentas con User Products, "up:{UP}". Regresa
   [pub_id => null (bien) | texto del error]. Según el modo de la cuenta (ml_modo_stock_de):
   - items: una llamada por item. Sin variaciones: available_quantity. Con variaciones: se leen primero las
     variaciones VIGENTES y se mandan TODAS (las que no cambian, solo con su id), porque en ML un PUT con
     "variations" incompleto borra las que faltan.
   - user_products (sin multiorigen): PUT /items a UNA publicación del User Product; ML copia el stock a las
     demás publicaciones del mismo UP. Una sola llamada por UP.
   - multiorigen: PUT /user-products/{UP}/stock/type/seller_warehouse al depósito de la bodega
     (store_id + network_node_id de la cuenta), con el x-version que regresa el GET. Si responde 409 (la
     versión cambió), se vuelve a leer y se reintenta. selling_address solo vale en Argentina y Chile.
   Mandar 0 pausa la publicación por falta de stock; mandar más de 0 la reactiva. */

const ML_REINTENTOS_VERSION = 2;

function enviar_stock_ml(int $cuenta_id, string $destino, array $lista): array
{
    $ids = array_map(fn($x) => (int)$x[0]['id'], $lista);
    $c = fila('SELECT modo_stock, ml_store_id, ml_network_node_id FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$c) return array_fill_keys($ids, 'La cuenta ya no existe.');
    if (str_starts_with($destino, 'up:')) {
        $up = substr($destino, 3);
        $valor = min(array_map(fn($x) => (int)$x[1], $lista));
        if ($c['modo_stock'] === 'multiorigen') return array_fill_keys($ids, ml_stock_multiorigen($cuenta_id, $c, $up, $valor));
        // User Products sin multiorigen: a una publicación (la primera); ML sincroniza las demás del mismo UP.
        $rep = $lista[0][0];
        $res = ml_stock_items($cuenta_id, (string)$rep['externo_id'], [[$rep, $valor]]);
        return array_fill_keys($ids, $res[(int)$rep['id']] ?? null);
    }
    if ($c['modo_stock'] === 'multiorigen') {
        return array_fill_keys($ids, 'La publicación no tiene User Product: vuelve a importar las publicaciones de la cuenta.');
    }
    return ml_stock_items($cuenta_id, $destino, $lista);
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

/**
 * Multiorigen: manda $valor al depósito de la bodega. null si quedó; si no, el error legible.
 * CONFIRMAR la forma del cuerpo con una cuenta real: {"locations": [{store_id, network_node_id, quantity}]}.
 */
function ml_stock_multiorigen(int $cuenta_id, array $cuenta, string $up, int $valor): ?string
{
    if ((string)$cuenta['ml_store_id'] === '' || (string)$cuenta['ml_network_node_id'] === '') {
        return 'Falta elegir el depósito de la bodega en Integraciones → cuenta → Modo de stock.';
    }
    $ruta = '/user-products/' . rawurlencode($up) . '/stock';
    for ($intento = 0; ; $intento++) {
        $g = ml_api($cuenta_id, 'GET', $ruta);
        if ($g['http'] !== 200) return ml_error_de($g) ?? 'No se pudo leer el stock del User Product';
        $version = (string)($g['encabezados']['x-version'] ?? '');
        $r = ml_api($cuenta_id, 'PUT', $ruta . '/type/seller_warehouse',
            ['locations' => [['store_id' => (string)$cuenta['ml_store_id'], 'network_node_id' => (string)$cuenta['ml_network_node_id'], 'quantity' => $valor]]],
            $version !== '' ? ['x-version: ' . $version] : []);
        // 409: alguien cambió el stock entre la lectura y el envío (versión vieja): se vuelve a leer.
        if ($r['http'] !== 409 || $intento >= ML_REINTENTOS_VERSION) return ml_error_de($r);
    }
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
    $cuentas = filas("SELECT id, alias, modo_stock, ml_store_id FROM cuentas_ml WHERE activo = 1 AND estado_conexion = 'conectada' AND sincronizar_stock = 1$w");
    foreach ($cuentas as $c) {
        while (microtime(true) < $limite) {
            $pubs = filas("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND producto_id IS NOT NULL AND sincroniza = 1 AND kit_ml = 0
                             AND COALESCE(logistica, '') <> 'fulfillment' AND (revisado IS NULL OR revisado < NOW() - INTERVAL 20 HOUR)
                           ORDER BY revisado IS NOT NULL, revisado, externo_id LIMIT 60", [(int)$c['id']]);
            if (!$pubs) break;
            try {
                $externo = $c['modo_stock'] === 'multiorigen' ? ml_stock_publicado_up((int)$c['id'], $pubs) : ml_stock_publicado_items((int)$c['id'], $pubs);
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

/** [pub_id => cantidad en el depósito de la bodega] para cuentas multiorigen (una lectura por User Product). */
function ml_stock_publicado_up(int $cuenta_id, array $pubs): array
{
    $store = (string)valor('SELECT ml_store_id FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    $out = [];
    $leidos = [];
    foreach ($pubs as $p) {
        $up = (string)($p['user_product_id'] ?? '');
        if ($up === '') continue;
        if (!array_key_exists($up, $leidos)) {
            $d = ml_api_ok($cuenta_id, 'GET', '/user-products/' . rawurlencode($up) . '/stock');
            $n = 0;
            foreach ((array)($d['locations'] ?? []) as $l) {
                if (($l['type'] ?? '') !== 'seller_warehouse') continue;
                if ($store !== '' && isset($l['store_id']) && (string)$l['store_id'] !== $store) continue;
                $n += (int)($l['quantity'] ?? 0);
            }
            $leidos[$up] = $n;
        }
        $out[(int)$p['id']] = $leidos[$up];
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
