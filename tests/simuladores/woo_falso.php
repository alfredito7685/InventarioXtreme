<?php
// Simulador de la API REST de WooCommerce (wc/v3) para pruebas (etapa 9). No sale a internet.
// Uso:
//   woo_falso_iniciar();
//   woo_falso_producto(88, ['sku' => 'ABC', 'stock_quantity' => 2]);
//   woo_falso_pedido(501, ['status' => 'processing', 'line_items' => [...]]);
//   [$cuerpo, $encabezados] = woo_falso_webhook('order.created', $pedido, 'secreto');  // firmado como Woo
// Responde a: GET system_status, GET products (paginado, include), GET products/{id}, GET products/{id}/variations
//   (paginado, include), POST products/batch, POST products/{id}/variations/batch, GET orders y GET orders/{id}.
// Variaciones: woo_falso_producto(90, ['variaciones' => [91 => ['sku' => 'X-R', 'stock_quantity' => 1]]]).
declare(strict_types=1);

function woo_falso_iniciar(): void
{
    $GLOBALS['woo_falso'] = ['productos' => [], 'pedidos' => [], 'fallas' => [], 'llamadas' => []];
    $GLOBALS['__sin_esperas'] = true;
    usar_transporte('woo_falso_transporte');
}

function woo_falso_producto(int $id, array $d = []): void
{
    $GLOBALS['woo_falso']['productos'][$id] = $d + ['id' => $id, 'name' => "Producto $id", 'sku' => '', 'status' => 'publish',
        'manage_stock' => true, 'stock_quantity' => 0, 'type' => empty($d['variaciones']) ? 'simple' : 'variable', 'variaciones' => []];
    foreach ($GLOBALS['woo_falso']['productos'][$id]['variaciones'] as $vid => $v) {
        $GLOBALS['woo_falso']['productos'][$id]['variaciones'][$vid] = $v + ['id' => $vid, 'sku' => '', 'status' => 'publish', 'manage_stock' => true,
            'stock_quantity' => 0, 'attributes' => [['name' => 'Color', 'option' => "Opción $vid"]]];
    }
}

function woo_falso_pedido(int $id, array $d = []): void
{
    $GLOBALS['woo_falso']['pedidos'][$id] = $d + ['id' => $id, 'number' => (string)$id, 'status' => 'processing',
        'date_created_gmt' => gmdate('Y-m-d\TH:i:s'), 'line_items' => [], 'total' => '0.00'];
}

function woo_falso_fallar(string $metodo, string $ruta, int $http, int $veces = 1): void
{
    $GLOBALS['woo_falso']['fallas'][] = ['metodo' => $metodo, 'ruta' => $ruta, 'http' => $http, 'veces' => $veces];
}

/** Arma un webhook como lo manda Woo: firma base64(HMAC-SHA256(cuerpo crudo, secreto)). */
function woo_falso_webhook(string $tema, array $recurso, string $secreto, ?string $entrega = null): array
{
    $cuerpo = json_encode($recurso);
    return [$cuerpo, [
        'HTTP_X_WC_WEBHOOK_TOPIC' => $tema,
        'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $cuerpo, $secreto, true)),
        'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => $entrega ?? (string)random_int(1000, 999999),
        'HTTP_X_WC_WEBHOOK_RESOURCE_ID' => (string)($recurso['id'] ?? ''),
    ]];
}

function woo_falso_transporte(string $metodo, string $url, array $enc, ?string $cuerpo): array
{
    $s = &$GLOBALS['woo_falso'];
    $partes = parse_url($url);
    $ruta = preg_replace('#^.*/wp-json/wc/v3/#', '', $partes['path'] ?? '');
    parse_str($partes['query'] ?? '', $qs);
    $s['llamadas'][] = ['metodo' => $metodo, 'ruta' => $ruta, 'query' => $qs, 'cuerpo' => $cuerpo];
    $res = fn(int $http, $datos, array $h = []) => ['http' => $http, 'cuerpo' => json_encode($datos), 'encabezados' => $h, 'error' => null];

    foreach ($s['fallas'] as &$f) {
        if ($f['veces'] > 0 && $f['metodo'] === $metodo && $f['ruta'] === $ruta) { $f['veces']--; return $res($f['http'], ['code' => 'simulada', 'message' => 'falla simulada']); }
    }
    unset($f);
    if (!preg_match('/^Authorization: Basic .+/im', implode("\n", $enc))) return $res(401, ['code' => 'woocommerce_rest_cannot_view', 'message' => 'sin llaves']);
    $datos = $cuerpo !== null ? (json_decode($cuerpo, true) ?? []) : [];

    if ($metodo === 'GET' && $ruta === 'system_status') return $res(200, ['environment' => ['version' => '9.0.0', 'site_url' => 'https://tienda.prueba']]);
    if ($metodo === 'GET' && $ruta === 'products') {
        $por = max(1, min(100, (int)($qs['per_page'] ?? 10)));
        $pag = max(1, (int)($qs['page'] ?? 1));
        $todos = array_values($s['productos']);
        if (!empty($qs['include'])) $todos = array_values(array_filter($todos, fn($p) => in_array((int)$p['id'], array_map('intval', explode(',', $qs['include'])), true)));
        $out = array_map(fn($p) => array_diff_key($p, ['variaciones' => 1]) + ['variations' => array_keys($p['variaciones'])], array_slice($todos, ($pag - 1) * $por, $por));
        return $res(200, $out, ['x-wp-total' => (string)count($todos), 'x-wp-totalpages' => (string)max(1, (int)ceil(count($todos) / $por))]);
    }
    if ($metodo === 'GET' && preg_match('#^products/(\d+)$#', $ruta, $m)) {
        return isset($s['productos'][(int)$m[1]]) ? $res(200, array_diff_key($s['productos'][(int)$m[1]], ['variaciones' => 1]) + ['variations' => array_keys($s['productos'][(int)$m[1]]['variaciones'])])
                                                   : $res(404, ['code' => 'woocommerce_rest_product_invalid_id']);
    }
    if ($metodo === 'GET' && preg_match('#^products/(\d+)/variations$#', $ruta, $m)) {
        if (!isset($s['productos'][(int)$m[1]])) return $res(404, ['code' => 'woocommerce_rest_product_invalid_id']);
        $vars = array_values($s['productos'][(int)$m[1]]['variaciones']);
        if (!empty($qs['include'])) $vars = array_values(array_filter($vars, fn($v) => in_array((int)$v['id'], array_map('intval', explode(',', $qs['include'])), true)));
        $por = max(1, min(100, (int)($qs['per_page'] ?? 10)));
        $pag = max(1, (int)($qs['page'] ?? 1));
        return $res(200, array_slice($vars, ($pag - 1) * $por, $por), ['x-wp-totalpages' => (string)max(1, (int)ceil(count($vars) / $por))]);
    }
    if ($metodo === 'GET' && $ruta === 'orders') {
        $todos = array_values($s['pedidos']);
        return $res(200, $todos, ['x-wp-totalpages' => '1']);
    }
    if ($metodo === 'POST' && $ruta === 'products/batch') {
        $upd = [];
        foreach ($datos['update'] ?? [] as $u) {
            if (!isset($s['productos'][(int)$u['id']])) { $upd[] = ['id' => (int)$u['id'], 'error' => ['code' => 'woocommerce_rest_product_invalid_id', 'message' => 'no existe']]; continue; }
            if (isset($u['stock_quantity'])) $s['productos'][(int)$u['id']]['stock_quantity'] = (int)$u['stock_quantity'];
            $upd[] = array_diff_key($s['productos'][(int)$u['id']], ['variaciones' => 1]);
        }
        return $res(200, ['update' => $upd]);
    }
    if ($metodo === 'POST' && preg_match('#^products/(\d+)/variations/batch$#', $ruta, $m)) {
        $upd = [];
        foreach ($datos['update'] ?? [] as $u) {
            if (!isset($s['productos'][(int)$m[1]]['variaciones'][(int)$u['id']])) { $upd[] = ['id' => (int)$u['id'], 'error' => ['code' => 'woocommerce_rest_invalid_id', 'message' => 'no existe']]; continue; }
            $v = &$s['productos'][(int)$m[1]]['variaciones'][(int)$u['id']];
            if (isset($u['stock_quantity'])) $v['stock_quantity'] = (int)$u['stock_quantity'];
            $upd[] = $v;
            unset($v);
        }
        return $res(200, ['update' => $upd]);
    }
    if ($metodo === 'GET' && preg_match('#^orders/(\d+)$#', $ruta, $m)) {
        return isset($s['pedidos'][(int)$m[1]]) ? $res(200, $s['pedidos'][(int)$m[1]]) : $res(404, ['code' => 'woocommerce_rest_shop_order_invalid_id']);
    }
    return $res(404, ['code' => 'rest_no_route', 'message' => "ruta simulada no existe: $metodo $ruta"]);
}
