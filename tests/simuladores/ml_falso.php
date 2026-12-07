<?php
// Simulador de la API de Mercado Libre para pruebas (etapa 9). No sale a internet.
// Uso:
//   require 'tests/simuladores/ml_falso.php';
//   ml_falso_iniciar();                       // estado vacío y transporte simulado
//   ml_falso_item('MLM1', ['seller_sku' => 'ABC', 'available_quantity' => 3]);
//   ml_falso_orden(2000001, [...]);
//   ml_falso_fallar('PUT', '/items/MLM1', 429, 2);  // las 2 siguientes llamadas responden 429
//   …código de la app…
//   $GLOBALS['ml_falso']['llamadas']        // lo que la app pidió, para revisar
// Responde a: POST /oauth/token, GET /users/me, GET /users/{id}/items/search, GET /items?ids=,
//   GET|PUT /items/{id}, PUT /items/{id}/variations/{v}, GET /orders/{id}, GET /orders/{id}/bundle (kits), GET /orders/search,
//   GET /packs/{id} (con lo que haya en ['packs'][id], p. ej. status_detail del split), GET /shipments/{id}, GET /shipments/{id}/sla, GET /users/{id}/stores/search,
//   GET /user-products/{id}/stock y PUT …/stock/type/seller_warehouse (con x-version: 409 si es vieja).
//   Posventa: claims, returns (v2), reasons?flow=seller_return_failed, …/returns/attachments (form-data), return-review y reviews.
//   Como ML México: PUT …/type/selling_address responde 400 y /shipments sin x-format-new: true, 400.
declare(strict_types=1);

function ml_falso_iniciar(int $user_id = 111): void
{
    $GLOBALS['ml_falso'] = ['user_id' => $user_id, 'nickname' => 'VENDEDOR_PRUEBA', 'items' => [], 'ordenes' => [], 'packs' => [], 'bundles' => [],
                            'envios' => [], 'sla' => [], 'stock_up' => [], 'version_up' => [], 'tags' => [], 'depositos' => [],
                            'costos' => [], 'reclamos' => [], 'devoluciones' => [], 'revisiones' => [], 'motivos' => [], 'adjuntos' => [], 'triage' => [], 'preguntas' => [], 'respuestas' => [],
                            'reputacion' => null, 'visitas' => [], 'reposicion' => [], 'perdidas' => [], 'facturas' => [],
                            'fallas' => [], 'llamadas' => [], 'tokens' => 0];
    $GLOBALS['__sin_esperas'] = true;
    usar_transporte('ml_falso_transporte');
}

function ml_falso_item(string $id, array $d = []): void
{
    $GLOBALS['ml_falso']['items'][$id] = $d + ['id' => $id, 'title' => "Publicación $id", 'status' => 'active', 'available_quantity' => 0,
        'seller_sku' => null, 'variations' => [], 'shipping' => ['logistic_type' => 'cross_docking'], 'inventory_id' => null];
}

function ml_falso_orden(int $id, array $d = []): void
{
    $GLOBALS['ml_falso']['ordenes'][$id] = $d + ['id' => $id, 'status' => 'paid', 'pack_id' => null, 'date_created' => gmdate('Y-m-d\TH:i:s.000-00:00'),
        'order_items' => [], 'shipping' => ['id' => null], 'seller' => ['id' => $GLOBALS['ml_falso']['user_id']]];
}

/** Las siguientes $veces llamadas que coincidan responden con $http (429, 500, 401…), después de dejar pasar $saltar. */
function ml_falso_fallar(string $metodo, string $ruta, int $http, int $veces = 1, int $saltar = 0, string $retry_after = '1'): void
{
    $GLOBALS['ml_falso']['fallas'][] = ['metodo' => $metodo, 'ruta' => $ruta, 'http' => $http, 'veces' => $veces, 'saltar' => $saltar, 'retry_after' => $retry_after];
}

function ml_falso_transporte(string $metodo, string $url, array $enc, ?string $cuerpo): array
{
    $s = &$GLOBALS['ml_falso'];
    $partes = parse_url($url);
    $ruta = $partes['path'] ?? '/';
    parse_str($partes['query'] ?? '', $qs);
    $s['llamadas'][] = ['metodo' => $metodo, 'ruta' => $ruta, 'query' => $qs, 'cuerpo' => $cuerpo, 'enc' => $enc];
    $encabezado = function (string $nombre) use ($enc): ?string {
        foreach ($enc as $h) if (stripos($h, "$nombre:") === 0) return trim(substr($h, strlen($nombre) + 1));
        return null;
    };
    $res = fn(int $http, $datos, array $h = []) => ['http' => $http, 'cuerpo' => json_encode($datos), 'encabezados' => $h, 'error' => null];

    foreach ($s['fallas'] as $i => &$f) {
        if ($f['veces'] > 0 && $f['metodo'] === $metodo && $f['ruta'] === $ruta) {
            if (($f['saltar'] ?? 0) > 0) { $f['saltar']--; continue; }
            $f['veces']--;
            return $res($f['http'], ['message' => 'falla simulada', 'error' => $f['http'] === 401 ? 'invalid_token' : 'simulada'], $f['http'] === 429 ? ['retry-after' => $f['retry_after'] ?? '1'] : []);
        }
    }
    unset($f);
    $datos = $cuerpo !== null ? (json_decode($cuerpo, true) ?? []) : [];
    if (!str_starts_with($ruta, '/oauth') && !preg_match('/^Authorization: Bearer .+/i', implode("\n", $enc))) return $res(401, ['message' => 'sin token']);

    if ($metodo === 'POST' && $ruta === '/oauth/token') {
        parse_str((string)$cuerpo, $form);
        if (($form['refresh_token'] ?? '') === 'revocado') return $res(400, ['error' => 'invalid_grant']);
        $s['tokens']++;
        return $res(200, ['access_token' => 'APP_USR-falso-' . $s['tokens'], 'refresh_token' => 'TG-falso-' . $s['tokens'], 'expires_in' => 21600, 'user_id' => $s['user_id']]);
    }
    if ($metodo === 'GET' && $ruta === '/users/me') return $res(200, ['id' => $s['user_id'], 'nickname' => $s['nickname'], 'site_id' => 'MLM', 'tags' => $s['tags']]);
    if ($metodo === 'GET' && preg_match('#^/users/\d+/stores/search$#', $ruta)) return $res(200, ['results' => $s['depositos']]);
    if ($metodo === 'GET' && preg_match('#^/users/(\d+)$#', $ruta)) return $res(200, ['id' => $s['user_id'], 'seller_reputation' => $s['reputacion']]);
    if ($metodo === 'GET' && preg_match('#^/users/\d+/questions/response_time$#', $ruta)) return $res(200, ['total' => ['response_time' => 45]]);
    if ($metodo === 'GET' && preg_match('#^/users/\d+/invoices/orders/(\d+)$#', $ruta, $m)) {
        return isset($s['facturas'][$m[1]]) ? $res(200, ['id' => $s['facturas'][$m[1]]]) : $res(404, ['message' => 'invoice not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/users/\d+/invoices/documents/(pdf|xml)/(\w+)$#', $ruta, $m)) {
        return ['http' => 200, 'cuerpo' => $m[1] === 'pdf' ? "%PDF-1.4 factura {$m[2]}" : "<cfdi id=\"{$m[2]}\"/>", 'encabezados' => [], 'error' => null];
    }
    if ($metodo === 'GET' && $ruta === '/shipment_labels') {
        return ['http' => 200, 'cuerpo' => ($qs['response_type'] ?? '') === 'zpl2' ? '^XA ' . ($qs['shipment_ids'] ?? '') . ' ^XZ' : '%PDF-1.4 guias ' . ($qs['shipment_ids'] ?? ''), 'encabezados' => [], 'error' => null];
    }
    if ($metodo === 'GET' && preg_match('#^/post-purchase/v1/claims/(\d+)$#', $ruta, $m)) {
        return isset($s['reclamos'][$m[1]]) ? $res(200, $s['reclamos'][$m[1]]) : $res(404, ['message' => 'claim not found']);
    }
    if ($metodo === 'GET' && $ruta === '/post-purchase/v1/claims/search') {
        return $res(200, ['data' => array_values(array_filter($s['reclamos'], fn($c) => ($c['status'] ?? '') === 'opened'))]);
    }
    if ($metodo === 'GET' && preg_match('#^/post-purchase/v2/claims/(\d+)/returns$#', $ruta, $m)) {
        return isset($s['devoluciones'][$m[1]]) ? $res(200, $s['devoluciones'][$m[1]]) : $res(404, ['message' => 'return not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/post-purchase/v1/claims/(\d+)/charges/return-cost$#', $ruta)) return $res(200, ['amount' => 99.5, 'currency_id' => 'MXN']);
    if ($metodo === 'POST' && preg_match('#^/post-purchase/v1/returns/(\d+)/return-review$#', $ruta, $m)) {
        // Guarda cada revisión: 'cuerpo' es null si se mandó sin cuerpo (revisión OK).
        $s['revisiones'][$m[1]][] = ['cuerpo' => $cuerpo === null ? null : $datos];
        return $res(200, ['ok' => true]);
    }
    if ($metodo === 'GET' && $ruta === '/post-purchase/v1/returns/reasons') {
        if (($qs['flow'] ?? '') !== 'seller_return_failed') return $res(400, ['message' => 'invalid flow']);
        return $res(200, $s['motivos'][(string)($qs['claim_id'] ?? '')] ?? []);
    }
    if ($metodo === 'POST' && preg_match('#^/post-purchase/v1/claims/(\d+)/returns/attachments$#', $ruta, $m)) {
        if (!preg_match('#^multipart/form-data; boundary=#', (string)$encabezado('Content-Type'))
            || !preg_match('/name="file"; filename="([^"]+)"/', (string)$cuerpo, $f)) return $res(400, ['message' => 'file is required']);
        $nombre = 'ml-' . (count($s['adjuntos']) + 1) . '-' . $f[1];
        $s['adjuntos'][] = $nombre;
        return $res(200, ['file_name' => $nombre]);
    }
    if ($metodo === 'GET' && preg_match('#^/post-purchase/v1/returns/(\d+)/reviews$#', $ruta, $m)) {
        return isset($s['triage'][$m[1]]) ? $res(200, $s['triage'][$m[1]]) : $res(404, ['message' => 'reviews not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/questions/(\d+)$#', $ruta, $m)) {
        return isset($s['preguntas'][$m[1]]) ? $res(200, $s['preguntas'][$m[1]]) : $res(404, ['message' => 'question not found']);
    }
    if ($metodo === 'GET' && $ruta === '/questions/search') {
        $sin = array_values(array_filter($s['preguntas'], fn($p) => $p['status'] === 'UNANSWERED'));
        return $res(200, ['questions' => $sin, 'total' => count($sin)]);
    }
    if ($metodo === 'POST' && $ruta === '/answers') {
        $qid = (string)($datos['question_id'] ?? '');
        if (!isset($s['preguntas'][$qid])) return $res(404, ['message' => 'question not found']);
        $s['preguntas'][$qid]['status'] = 'ANSWERED';
        $s['respuestas'][$qid] = (string)($datos['text'] ?? '');
        return $res(200, ['question_id' => (int)$qid]);
    }
    if ($metodo === 'GET' && $ruta === '/items/visits') {
        return $res(200, array_map(fn($id) => ['item_id' => $id, 'total_visits' => $s['visitas'][$id] ?? 0], explode(',', (string)($qs['ids'] ?? ''))));
    }
    if ($metodo === 'GET' && preg_match('#^/marketplace/fbm/sellers/\d+/user-products/replenishment$#', $ruta)) return $res(200, ['results' => $s['reposicion']]);
    if ($metodo === 'GET' && $ruta === '/missed_feeds') {
        $lista = array_values(array_filter($s['perdidas'], fn($n) => !isset($qs['topic']) || $n['topic'] === $qs['topic']));
        if (isset($qs['topic']) && $qs['topic'] === 'items' && ($qs['site_id'] ?? '') !== 'MLM') return $res(400, ['message' => 'site_id is required for items']);
        return $res(200, ['messages' => array_slice($lista, (int)($qs['offset'] ?? 0), (int)($qs['limit'] ?? 100)), 'total' => count($lista)]);
    }
    if ($metodo === 'GET' && preg_match('#^/users/\d+/items/search$#', $ruta)) {
        $ids = array_keys($s['items']);
        $ini = (int)($qs['offset'] ?? 0);
        $lim = (int)($qs['limit'] ?? 50);
        if (isset($qs['scroll_id'])) $ini = (int)$qs['scroll_id'];
        $pag = array_slice($ids, $ini, $lim);
        return $res(200, ['results' => $pag, 'scroll_id' => $pag ? (string)($ini + count($pag)) : null, 'paging' => ['total' => count($ids)]]);
    }
    if ($metodo === 'GET' && $ruta === '/items') {
        $out = [];
        foreach (explode(',', (string)($qs['ids'] ?? '')) as $id) {
            $out[] = isset($s['items'][$id]) ? ['code' => 200, 'body' => ml_falso_item_json($s['items'][$id])] : ['code' => 404, 'body' => ['message' => 'not found']];
        }
        return $res(200, $out);
    }
    if (preg_match('#^/items/([A-Z0-9]+)(?:/variations/(\d+))?$#', $ruta, $m)) {
        if (!isset($s['items'][$m[1]])) return $res(404, ['message' => 'item not found']);
        $it = &$s['items'][$m[1]];
        if ($metodo === 'GET') return $res(200, ml_falso_item_json($it));
        if ($metodo === 'PUT') {
            if (($it['shipping']['logistic_type'] ?? '') === 'fulfillment') return $res(400, ['message' => 'item in fulfillment']);
            $una_variacion = isset($m[2]);
            if ($una_variacion) $datos = ['variations' => [['id' => $m[2]] + $datos]];
            if (isset($datos['available_quantity'])) $it['available_quantity'] = (int)$datos['available_quantity'];
            if (isset($datos['variations'])) {
                $mandadas = array_map(fn($v) => (string)$v['id'], $datos['variations']);
                // Como ML: en PUT /items con "variations", las que NO vienen se ELIMINAN.
                if (!$una_variacion) {
                    $antes = count($it['variations']);
                    $it['variations'] = array_values(array_filter($it['variations'], fn($vv) => in_array((string)$vv['id'], $mandadas, true)));
                    $s['variaciones_borradas'] = ($s['variaciones_borradas'] ?? 0) + $antes - count($it['variations']);
                }
                foreach ($datos['variations'] as $v) {
                    foreach ($it['variations'] as &$vv) if ((string)$vv['id'] === (string)$v['id'] && isset($v['available_quantity'])) $vv['available_quantity'] = (int)$v['available_quantity'];
                    unset($vv);
                }
            }
            // Como ML: con 0 se pausa por falta de stock; con más de 0 se reactiva.
            $total = $it['variations'] ? array_sum(array_column($it['variations'], 'available_quantity')) : (int)$it['available_quantity'];
            if ($total === 0 && $it['status'] === 'active') { $it['status'] = 'paused'; $it['sub_status'] = ['out_of_stock']; }
            elseif ($total > 0 && $it['status'] === 'paused' && in_array('out_of_stock', $it['sub_status'] ?? [], true)) { $it['status'] = 'active'; $it['sub_status'] = []; }
            return $res(200, ml_falso_item_json($it));
        }
    }
    if ($metodo === 'GET' && $ruta === '/orders/search') {
        return $res(200, ['results' => array_values($s['ordenes']), 'paging' => ['total' => count($s['ordenes'])]]);
    }
    if ($metodo === 'GET' && preg_match('#^/orders/(\d+)/bundle$#', $ruta, $m)) {
        // Kit virtual: ['bundles'][order_id] = respuesta (la misma para cada orden del kit). CONFIRMAR la forma real.
        return isset($s['bundles'][$m[1]]) ? $res(200, $s['bundles'][$m[1]]) : $res(404, ['message' => 'bundle not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/orders/(\d+)$#', $ruta, $m)) {
        return isset($s['ordenes'][(int)$m[1]]) ? $res(200, $s['ordenes'][(int)$m[1]]) : $res(404, ['message' => 'order not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/packs/(\d+)$#', $ruta, $m)) {
        $ords = array_values(array_filter($s['ordenes'], fn($o) => (string)$o['pack_id'] === $m[1]));
        return $ords ? $res(200, ($s['packs'][$m[1]] ?? []) + ['id' => (int)$m[1], 'status' => 'released', 'orders' => array_map(fn($o) => ['id' => $o['id']], $ords), 'shipment' => ['id' => $ords[0]['shipping']['id'] ?? null]])
                     : $res(404, ['message' => 'pack not found']);
    }
    if (str_starts_with($ruta, '/shipments') && $encabezado('x-format-new') !== 'true') return $res(400, ['message' => 'x-format-new header is required']);
    if ($metodo === 'GET' && preg_match('#^/shipments/(\d+)/costs$#', $ruta, $m)) {
        return isset($s['costos'][$m[1]]) ? $res(200, ['senders' => [['user_id' => $s['user_id'], 'cost' => $s['costos'][$m[1]]]], 'receiver' => ['cost' => 0]]) : $res(404, ['message' => 'costs not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/shipments/(\d+)/delays$#', $ruta)) return $res(200, ['delays' => [['type' => 'handling_delayed']]]);
    if ($metodo === 'GET' && preg_match('#^/shipments/(\d+)/sla$#', $ruta, $m)) {
        return isset($s['sla'][$m[1]]) ? $res(200, ['status' => 'on_time', 'expected_date' => $s['sla'][$m[1]]]) : $res(404, ['message' => 'sla not found']);
    }
    if ($metodo === 'GET' && preg_match('#^/shipments/(\d+)$#', $ruta, $m)) {
        return isset($s['envios'][$m[1]]) ? $res(200, $s['envios'][$m[1]]) : $res(404, ['message' => 'shipment not found']);
    }
    if (preg_match('#^/user-products/([A-Z0-9]+)/stock(?:/type/([a-z_]+))?$#', $ruta, $m)) {
        $up = $m[1];
        $version = $s['version_up'][$up] ?? 1;
        $ubicaciones = fn() => ['user_product_id' => $up, 'locations' => array_merge(
            [['type' => 'seller_warehouse', 'store_id' => 'S1', 'network_node_id' => 'N1', 'quantity' => $s['stock_up'][$up] ?? 0]],
            [['type' => 'meli_facility', 'quantity' => 4]])];
        if ($metodo === 'GET' && !isset($m[2])) return $res(200, $ubicaciones(), ['x-version' => (string)$version]);
        if ($metodo === 'PUT' && ($m[2] ?? '') === 'selling_address') return $res(400, ['message' => 'selling_address is not editable in MLM']);
        if ($metodo === 'PUT' && ($m[2] ?? '') === 'seller_warehouse') {
            if ($encabezado('x-version') !== (string)$version) return $res(409, ['message' => 'version conflict']);
            foreach ((array)($datos['locations'] ?? []) as $l) {
                if (($l['store_id'] ?? '') !== 'S1' || ($l['network_node_id'] ?? '') !== 'N1') return $res(400, ['message' => 'unknown store']);
                $s['stock_up'][$up] = (int)$l['quantity'];
            }
            $s['version_up'][$up] = $version + 1;
            return $res(200, $ubicaciones(), ['x-version' => (string)($version + 1)]);
        }
    }
    return $res(404, ['message' => "ruta simulada no existe: $metodo $ruta"]);
}

/** Forma del item como lo regresa ML: el SKU va en el atributo SELLER_SKU. */
function ml_falso_item_json(array $it): array
{
    $attr = fn(?string $sku) => $sku !== null ? [['id' => 'SELLER_SKU', 'value_name' => $sku]] : [];
    return [
        'id' => $it['id'], 'title' => $it['title'], 'status' => $it['status'], 'tags' => $it['tags'] ?? [], 'sub_status' => $it['sub_status'] ?? [], 'available_quantity' => $it['available_quantity'],
        'attributes' => $attr($it['seller_sku']), 'seller_custom_field' => $it['seller_custom_field'] ?? null,
        'shipping' => $it['shipping'], 'inventory_id' => $it['inventory_id'], 'user_product_id' => $it['user_product_id'] ?? null,
        'variations' => array_map(fn($v) => ['id' => $v['id'], 'available_quantity' => $v['available_quantity'] ?? 0,
            'attributes' => $attr($v['seller_sku'] ?? null), 'user_product_id' => $v['user_product_id'] ?? null], $it['variations']),
    ];
}
