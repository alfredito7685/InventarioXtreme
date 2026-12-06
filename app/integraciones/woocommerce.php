<?php
declare(strict_types=1);

/* ---------- WooCommerce: 1 a 3 tiendas (7.6) ----------
   API REST wc/v3 de cada tienda, con su consumer key y secret (cifrados en tiendas_woo).
   - woo_api(): única puerta a la API. Autenticación Basic sobre https; si el hosting de la tienda quita el
     encabezado Authorization (pasa en algunos Apache), se reintenta una vez con las llaves en la URL
     (también https; el log las guarda tapadas).
   - Importación de productos y variaciones a publicaciones (eventos encadenados, una página por evento).
   - Procesadores de la bandeja: order.created / order.updated / order.deleted / order.restored → ventas,
     product.* → vuelve a leer el producto, importar_productos → una página de la importación.
   - enviar_stock_woo(): batch por tienda (products/batch y products/{id}/variations/batch, hasta 100 por llamada).
   - woo_reconciliar_stock(): compara lo publicado contra disponible_para() (de noche).
   Nunca se confía en el webhook: siempre se vuelve a leer el pedido o el producto con las llaves de la tienda. */

const WOO_INTENTOS = 3;
const WOO_LOTE = 100;   // máximo de la API batch de WooCommerce
const WOO_AVISO_INVENTARIO = 'En WooCommerce falta activar "Gestionar inventario" en este producto: el stock que mandamos no se aplica.';

function woo_tienda(int $id): ?array
{
    return fila('SELECT * FROM tiendas_woo WHERE id = ?', [$id]) ?: null;
}

/**
 * Llamada a la API de una tienda. $ruta relativa a /wp-json/wc/v3/ (por ejemplo "orders/15").
 * Reintenta 429, 5xx y sin conexión. Regresa ['http', 'datos', 'error', 'encabezados'].
 */
function woo_api(int $tienda_id, string $metodo, string $ruta, ?array $cuerpo = null, array $query = []): array
{
    $t = woo_tienda($tienda_id);
    if (!$t) return ['http' => 0, 'datos' => null, 'error' => 'La tienda ya no existe.', 'encabezados' => []];
    try {
        $ck = descifrar($t['consumer_key_cifrado']);
        $cs = descifrar($t['consumer_secret_cifrado']);
    } catch (Throwable $ex) {
        return ['http' => 0, 'datos' => null, 'error' => 'No se pudieron leer las llaves de la tienda: vuelve a capturarlas.', 'encabezados' => []];
    }
    $base = rtrim((string)$t['url_base'], '/') . '/wp-json/wc/v3/' . ltrim($ruta, '/');
    $por_url = $GLOBALS['__woo_por_url'][$tienda_id] ??= (bool)ajuste_app("woo_{$tienda_id}_llaves_en_url", '');
    for ($intento = 1; ; $intento++) {
        $q = $query + ($por_url ? ['consumer_key' => $ck, 'consumer_secret' => $cs] : []);
        $url = $base . ($q ? '?' . http_build_query($q) : '');
        $enc = ['Accept: application/json'];
        if (!$por_url) $enc[] = 'Authorization: Basic ' . base64_encode("$ck:$cs");
        if ($cuerpo !== null) $enc[] = 'Content-Type: application/json';
        $ini = microtime(true);
        $r = http_externo($metodo, $url, $enc, $cuerpo !== null ? json_encode($cuerpo, JSON_UNESCAPED_UNICODE) : null, 25);
        $ms = (int)round((microtime(true) - $ini) * 1000);
        $datos = $r['cuerpo'] !== '' ? json_decode((string)$r['cuerpo'], true) : null;
        $err = $r['error'] ?? null;
        if ($err === null && ($r['http'] < 200 || $r['http'] >= 300) && is_array($datos)) $err = mb_substr((string)($datos['message'] ?? $datos['code'] ?? ''), 0, 300) ?: null;
        log_llamada('woo', null, $tienda_id, $metodo, $url, $r['http'] ?: null, $ms, $err);

        // El hosting quitó el encabezado Authorization: se prueba una vez con las llaves en la URL y, si funciona, se recuerda.
        if ($r['http'] === 401 && !$por_url && str_starts_with((string)$t['url_base'], 'https://')) {
            $por_url = true;
            $prueba = woo_api_sin_reintento($base, $query + ['consumer_key' => $ck, 'consumer_secret' => $cs], $metodo, $cuerpo, $tienda_id);
            if ($prueba['http'] !== 401) {
                guardar_ajuste("woo_{$tienda_id}_llaves_en_url", '1');
                $GLOBALS['__woo_por_url'][$tienda_id] = true;
                return $prueba;
            }
            return ['http' => 401, 'datos' => $datos, 'error' => $err, 'encabezados' => $r['encabezados'] ?? []];
        }
        $reintentable = $r['http'] === 429 || $r['http'] >= 500 || $r['http'] === 0;
        if (!$reintentable || $intento >= WOO_INTENTOS) {
            return ['http' => (int)$r['http'], 'datos' => $datos, 'error' => $err, 'encabezados' => $r['encabezados'] ?? []];
        }
        dormir(espera_reintento($intento, $r['encabezados']['retry-after'] ?? null));
    }
}

function woo_api_sin_reintento(string $base, array $q, string $metodo, ?array $cuerpo, int $tienda_id): array
{
    $url = $base . '?' . http_build_query($q);
    $enc = ['Accept: application/json'];
    if ($cuerpo !== null) $enc[] = 'Content-Type: application/json';
    $ini = microtime(true);
    $r = http_externo($metodo, $url, $enc, $cuerpo !== null ? json_encode($cuerpo, JSON_UNESCAPED_UNICODE) : null, 25);
    $datos = $r['cuerpo'] !== '' ? json_decode((string)$r['cuerpo'], true) : null;
    $err = $r['error'] ?? null;
    if ($err === null && ($r['http'] < 200 || $r['http'] >= 300) && is_array($datos)) $err = mb_substr((string)($datos['message'] ?? $datos['code'] ?? ''), 0, 300) ?: null;
    log_llamada('woo', null, $tienda_id, $metodo, $url, $r['http'] ?: null, (int)round((microtime(true) - $ini) * 1000), $err);
    return ['http' => (int)$r['http'], 'datos' => $datos, 'error' => $err, 'encabezados' => $r['encabezados'] ?? []];
}

/** woo_api() que lanza excepción si no es 2xx. */
function woo_api_ok(int $tienda_id, string $metodo, string $ruta, ?array $cuerpo = null, array $query = []): array
{
    $r = woo_api($tienda_id, $metodo, $ruta, $cuerpo, $query);
    if ($r['http'] < 200 || $r['http'] >= 300) throw new RuntimeException(woo_error_de($r) ?? 'WooCommerce no respondió.');
    return is_array($r['datos']) ? $r['datos'] : [];
}

function woo_error_de(array $r): ?string
{
    if ($r['http'] >= 200 && $r['http'] < 300) return null;
    $texto = match (true) {
        $r['http'] === 401 => 'las llaves no sirven o no tienen permiso de lectura y escritura',
        $r['http'] === 404 => 'no existe (¿la dirección de la tienda es correcta?)',
        default => (string)($r['error'] ?? ''),
    };
    return mb_substr('WooCommerce respondió ' . ($r['http'] ?: 'sin conexión') . ($texto !== '' ? ": $texto" : ''), 0, 500);
}

/** "Probar conexión": lee system_status. Regresa [ok, mensaje]. Guarda o limpia el último error. */
function woo_probar_conexion(int $tienda_id): array
{
    $r = woo_api($tienda_id, 'GET', 'system_status');
    if ($r['http'] === 200 && is_array($r['datos'])) {
        $v = (string)($r['datos']['environment']['version'] ?? '');
        q('UPDATE tiendas_woo SET ultimo_error = NULL WHERE id = ?', [$tienda_id]);
        return [true, 'Conexión correcta' . ($v !== '' ? " (WooCommerce $v)" : '') . '.'];
    }
    $msg = woo_error_de($r) ?? 'Sin respuesta';
    q('UPDATE tiendas_woo SET ultimo_error = ? WHERE id = ?', [mb_substr($msg, 0, 500), $tienda_id]);
    return [false, $msg];
}

/** Tienda lista para procesar eventos; si está inactiva el evento se ignora. */
function woo_tienda_para_procesar(int $tienda_id): ?array
{
    $t = woo_tienda($tienda_id);
    return $t && $t['activo'] ? $t : null;
}

/** Fecha de Woo a la hora local (usa la GMT si viene). */
function woo_fecha_local(array $x, string $campo, string $formato = 'Y-m-d H:i:s'): ?string
{
    if (!empty($x[$campo . '_gmt'])) return ml_fecha_local(rtrim((string)$x[$campo . '_gmt'], 'Z') . '+00:00', $formato);
    return !empty($x[$campo]) ? ml_fecha_local((string)$x[$campo], $formato) : null;
}

/* ---------- Webhook ---------- */

/**
 * Valida y guarda un webhook (lo usa integraciones/woo_webhook.php). $server: los encabezados como en $_SERVER.
 * Regresa [http, id del evento o null]. 401 si la firma no coincide (queda en la bitácora).
 */
function woo_recibir_webhook(int $tienda_id, string $crudo, array $server): array
{
    $firma = (string)($server['HTTP_X_WC_WEBHOOK_SIGNATURE'] ?? '');
    $tema = (string)($server['HTTP_X_WC_WEBHOOK_TOPIC'] ?? '');
    $entrega = (string)($server['HTTP_X_WC_WEBHOOK_DELIVERY_ID'] ?? '');
    $recurso_id = (string)($server['HTTP_X_WC_WEBHOOK_RESOURCE_ID'] ?? '');

    // Ping de activación: Woo manda "webhook_id=N" sin tema ni firma.
    if ($firma === '' && $tema === '' && preg_match('/^webhook_id=\d+$/', trim($crudo))) return [200, null];

    $tienda = fila('SELECT id, nombre, webhook_secret_cifrado FROM tiendas_woo WHERE id = ? AND activo = 1', [$tienda_id]);
    $valida = false;
    if ($tienda && $firma !== '') {
        $esperada = base64_encode(hash_hmac('sha256', $crudo, descifrar($tienda['webhook_secret_cifrado']), true));
        $valida = hash_equals($esperada, $firma);
    }
    if (!$valida) {
        bitacora('integracion', 'Webhook de WooCommerce rechazado: firma inválida' . ($tienda ? ' (tienda ' . $tienda['nombre'] . ')' : ' (tienda desconocida)'),
            'tienda_woo', $tienda ? (int)$tienda['id'] : null);
        return [401, null];
    }
    $datos = json_decode($crudo, true);
    if ($recurso_id === '' && is_array($datos) && isset($datos['id'])) $recurso_id = (string)$datos['id'];
    $id = guardar_evento('woo', null, (int)$tienda['id'], $tema !== '' ? $tema : 'desconocido', $recurso_id, $crudo, $entrega !== '' ? $entrega : hash('sha256', $crudo));
    q('UPDATE tiendas_woo SET ultimo_webhook = NOW() WHERE id = ?', [(int)$tienda['id']]);
    return [200, $id];
}

/* ---------- Importación de productos ---------- */

function woo_iniciar_importacion(int $tienda_id): ?int
{
    if (valor("SELECT 1 FROM eventos_entrantes WHERE origen = 'woo' AND tienda_woo_id = ? AND tema = 'importar_productos' AND estado IN ('pendiente','procesando') LIMIT 1", [$tienda_id])) return null;
    $corrida = date('YmdHis');
    guardar_ajuste("woo_importacion_{$tienda_id}_inicio", date('Y-m-d H:i:s'));
    guardar_ajuste("woo_importacion_{$tienda_id}_cuenta", '0');
    return guardar_evento('woo', null, $tienda_id, 'importar_productos', 'pagina:1', json_encode(['corrida' => $corrida, 'pagina' => 1]), $corrida);
}

/** Procesador: una página de 50 productos (con sus variaciones). */
function woo_procesar_pagina_importacion(array $e): string
{
    $tid = (int)$e['tienda_woo_id'];
    if (!woo_tienda_para_procesar($tid)) return 'ignorado';
    $estado = json_decode((string)$e['cuerpo'], true) ?: [];
    $pagina = max(1, (int)($estado['pagina'] ?? 1));
    $r = woo_api($tid, 'GET', 'products', null, ['per_page' => 50, 'page' => $pagina, 'orderby' => 'id', 'order' => 'asc']);
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException(woo_error_de($r) ?? 'No se pudieron leer los productos');
    $n = 0;
    foreach ($r['datos'] as $p) $n += woo_guardar_producto($tid, $p);
    guardar_ajuste("woo_importacion_{$tid}_cuenta", (string)((int)ajuste_app_fresco("woo_importacion_{$tid}_cuenta") + $n));
    $paginas = (int)($r['encabezados']['x-wp-totalpages'] ?? 1);
    if ($pagina < $paginas && $r['datos']) {
        guardar_evento('woo', null, $tid, 'importar_productos', 'pagina:' . ($pagina + 1), json_encode(['corrida' => $estado['corrida'] ?? '', 'pagina' => $pagina + 1]), ($estado['corrida'] ?? '') . ':' . ($pagina + 1));
    } else {
        guardar_ajuste("woo_importacion_{$tid}_fin", date('Y-m-d H:i:s'));
    }
    return 'hecho';
}


/**
 * Guarda un producto de Woo como publicaciones: uno simple = una fila; uno variable = una fila por variación
 * (el producto padre no se guarda: el stock vive en cada variación). Agrupados y externos no llevan stock.
 * Regresa cuántas filas guardó.
 */
function woo_guardar_producto(int $tid, array $p): int
{
    $tipo = (string)($p['type'] ?? 'simple');
    if (in_array($tipo, ['grouped', 'external'], true)) return 0;
    $base = ['origen' => 'woo', 'tienda_woo_id' => $tid, 'externo_id' => (string)$p['id']];
    if ($tipo !== 'variable') {
        $res = guardar_publicacion($base + ['variacion_id' => '', 'sku_externo' => $p['sku'] ?? null, 'titulo' => (string)($p['name'] ?? ''), 'estado_externo' => (string)($p['status'] ?? '')]);
        woo_marcar_inventario($res['id'], $p['manage_stock'] ?? false);
        return 1;
    }
    $n = 0;
    for ($pag = 1; $pag <= 20; $pag++) {
        $v = woo_api($tid, 'GET', 'products/' . (int)$p['id'] . '/variations', null, ['per_page' => 100, 'page' => $pag]);
        if ($v['http'] !== 200 || !is_array($v['datos'])) throw new RuntimeException(woo_error_de($v) ?? 'No se pudieron leer las variaciones');
        foreach ($v['datos'] as $var) {
            $opciones = implode(' / ', array_filter(array_map(fn($a) => (string)($a['option'] ?? ''), (array)($var['attributes'] ?? []))));
            $estado_padre = (string)($p['status'] ?? 'publish');
            $res = guardar_publicacion($base + [
                'variacion_id' => (string)$var['id'],
                'sku_externo' => $var['sku'] ?? null,
                'titulo' => trim((string)($p['name'] ?? '') . ($opciones !== '' ? " — $opciones" : '')),
                'estado_externo' => $estado_padre !== 'publish' ? $estado_padre : (string)($var['status'] ?? 'publish'),
            ]);
            woo_marcar_inventario($res['id'], $var['manage_stock'] ?? false);
            $n++;
        }
        if ($pag >= (int)($v['encabezados']['x-wp-totalpages'] ?? 1) || !$v['datos']) break;
    }
    return $n;
}

/** Si "Gestionar inventario" está apagado en Woo, lo deja escrito en la publicación (se ve como error). */
function woo_marcar_inventario(int $pub_id, $manage_stock): void
{
    if ($manage_stock === true) q('UPDATE publicaciones SET error = NULL WHERE id = ? AND error = ?', [$pub_id, WOO_AVISO_INVENTARIO]);
    else q('UPDATE publicaciones SET error = ? WHERE id = ?', [WOO_AVISO_INVENTARIO, $pub_id]);
}

/** Procesador de product.created / product.updated / product.restored / product.deleted. */
function woo_procesar_producto(array $e): string
{
    $tid = (int)$e['tienda_woo_id'];
    if (!woo_tienda_para_procesar($tid) || !preg_match('#(\d+)$#', (string)$e['recurso'], $m)) return 'ignorado';
    $r = woo_api($tid, 'GET', 'products/' . $m[1]);
    if ($r['http'] === 404 || ($r['http'] === 200 && ($r['datos']['status'] ?? '') === 'trash')) {
        q("UPDATE publicaciones SET estado_externo = 'trash' WHERE origen = 'woo' AND tienda_woo_id = ? AND externo_id = ?", [$tid, $m[1]]);
        return 'hecho';
    }
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException(woo_error_de($r) ?? 'No se pudo leer el producto');
    woo_guardar_producto($tid, $r['datos']);
    return 'hecho';
}

/* ---------- Pedidos → ventas ---------- */

/** Producto de un renglón del pedido: por publicación ligada (producto + variación); si no, por SKU. */
function woo_ligar_renglon(int $tid, array $li): array
{
    $prod = (string)(int)($li['product_id'] ?? 0);
    $var = (int)($li['variation_id'] ?? 0) ? (string)(int)$li['variation_id'] : '';
    $sku = trim((string)($li['sku'] ?? '')) ?: null;
    $pub = fila("SELECT id, producto_id, sku_externo FROM publicaciones WHERE origen = 'woo' AND cuenta_ml_id = 0 AND tienda_woo_id = ? AND externo_id = ? AND variacion_id = ?",
        [$tid, $prod, $var]);
    $producto = $pub && $pub['producto_id'] ? (int)$pub['producto_id'] : null;
    if (!$producto && $sku !== null) $producto = (int)valor('SELECT id FROM productos WHERE sku = ? AND activo = 1', [$sku]) ?: null;
    $cant = max(1, (int)($li['quantity'] ?? 1));
    // Lo que pagó el cliente por pieza: total del renglón (ya con descuentos) + su impuesto.
    $precio = isset($li['total']) ? round(((float)$li['total'] + (float)($li['total_tax'] ?? 0)) / $cant, 2) : (isset($li['price']) ? (float)$li['price'] : null);
    return [
        'producto_id' => $producto,
        'publicacion_id' => $pub ? (int)$pub['id'] : null,
        'sku_externo' => $sku ?? ($pub['sku_externo'] ?? null) ?? "#$prod" . ($var !== '' ? "/$var" : ''),
        'cantidad' => $cant,
        'precio_unitario' => $precio,
    ];
}

/** Estados de Woo que cancelan la venta. */
const WOO_ESTADOS_CANCELAN = ['cancelled', 'refunded', 'failed', 'trash'];

function woo_procesar_pedido(array $e): string
{
    $tid = (int)$e['tienda_woo_id'];
    $t = woo_tienda_para_procesar($tid);
    if (!$t || !preg_match('#(\d+)$#', (string)$e['recurso'], $m)) return 'ignorado';
    $r = woo_api($tid, 'GET', 'orders/' . $m[1]);
    $borrado = $r['http'] === 404 || $r['http'] === 410;
    if (!$borrado && ($r['http'] !== 200 || !is_array($r['datos']))) throw new RuntimeException(woo_error_de($r) ?? 'No se pudo leer el pedido');
    $o = $borrado ? ['id' => (int)$m[1], 'status' => 'trash'] : $r['datos'];
    if ($borrado) {
        // Del pedido borrado ya no se puede leer el número: se usa el del webhook (si venía) o el id.
        $cuerpo = json_decode((string)$e['cuerpo'], true);
        $o['number'] = is_array($cuerpo) && !empty($cuerpo['number']) ? (string)$cuerpo['number'] : (string)$m[1];
    }
    $estado = (string)($o['status'] ?? '');
    $numero = (string)($o['number'] ?? $o['id']);
    $d = [
        'origen' => 'woo', 'canal_id' => (int)$t['canal_id'], 'cuenta_ml_id' => null, 'tienda_woo_id' => $tid,
        'numero_venta' => $numero, 'estado_externo' => $estado,
        'fecha_venta' => woo_fecha_local($o, 'date_created', 'Y-m-d') ?? date('Y-m-d'),
        'es_full' => false,
    ];
    $existente = venta_externa_existente($d);
    $donde = 'WooCommerce (' . $t['nombre'] . ')';

    if (in_array($estado, WOO_ESTADOS_CANCELAN, true)) {
        if (!$existente) return 'ignorado';
        q('UPDATE ventas SET estado_externo = ? WHERE id = ?', [$estado, (int)$existente['id']]);
        $motivo = ['cancelled' => 'Cancelado', 'refunded' => 'Reembolsado', 'failed' => 'Pago fallido', 'trash' => 'Borrado'][$estado] . " en $donde";
        cancelar_venta_externa((int)$existente['id'], $motivo, $donde);
        return 'hecho';
    }

    $crean = array_filter(explode(',', (string)$t['estados_que_crean_venta']));
    // "Completado" implica pagado: si la tienda crea ventas con "processing" y nos perdimos ese aviso, también la crea.
    $crea = in_array($estado, $crean, true) || ($estado === 'completed' && in_array('processing', $crean, true));
    if (!$crea) {
        if (!$existente) return 'ignorado';   // pago pendiente: llegará otro webhook al pagarse
        q('UPDATE ventas SET estado_externo = ? WHERE id = ?', [mb_substr($estado, 0, 40), (int)$existente['id']]);
        return 'hecho';
    }
    if ($existente) {
        completar_venta_externa((int)$existente['id'], $d);
        if (!empty($o['refunds']) && $existente['origen'] === 'woo') {
            crear_aviso('reembolso_parcial', "venta:{$existente['id']}:" . count((array)$o['refunds']),
                "El pedido $numero de {$donde} tiene un reembolso parcial. Revisa si hay que quitar algo de la venta {$existente['folio']}.",
                false, (int)$existente['id'], null, $tid);
        }
        return 'hecho';
    }
    $renglones = [];
    foreach ((array)($o['line_items'] ?? []) as $li) $renglones[] = woo_ligar_renglon($tid, $li);
    if (!$renglones) return 'ignorado';
    registrar_venta_externa($d, $renglones);
    return 'hecho';
}

/* ---------- Stock por batch ---------- */

/**
 * Manda el disponible a una tienda. $lista: [[pub, valor], …]. Simples: products/batch.
 * Variaciones: products/{padre}/variations/batch. Regresa [pub_id => null | error].
 */
function enviar_stock_woo(int $tienda_id, array $lista): array
{
    $simples = [];
    $por_padre = [];
    foreach ($lista as [$pub, $valor]) {
        if ((string)$pub['variacion_id'] === '') $simples[(int)$pub['externo_id']] = [$pub, (int)$valor];
        else $por_padre[(string)$pub['externo_id']][(int)$pub['variacion_id']] = [$pub, (int)$valor];
    }
    $out = [];
    foreach (array_chunk($simples, WOO_LOTE, true) as $grupo) $out += woo_batch($tienda_id, 'products/batch', $grupo);
    foreach ($por_padre as $padre => $vars) {
        foreach (array_chunk($vars, WOO_LOTE, true) as $grupo) $out += woo_batch($tienda_id, 'products/' . (int)$padre . '/variations/batch', $grupo);
    }
    return $out;
}

/** $grupo: [id en Woo => [pub, valor]]. */
function woo_batch(int $tienda_id, string $ruta, array $grupo): array
{
    $update = [];
    foreach ($grupo as $wid => [, $valor]) $update[] = ['id' => (int)$wid, 'stock_quantity' => max(0, (int)$valor)];
    $r = woo_api($tienda_id, 'POST', $ruta, ['update' => $update]);
    $out = [];
    if ($r['http'] < 200 || $r['http'] >= 300 || !is_array($r['datos'])) {
        $err = woo_error_de($r) ?? 'WooCommerce no respondió';
        foreach ($grupo as [$pub]) $out[(int)$pub['id']] = $err;
        return $out;
    }
    $resp = [];
    foreach ((array)($r['datos']['update'] ?? []) as $x) $resp[(int)($x['id'] ?? 0)] = $x;
    foreach ($grupo as $wid => [$pub]) {
        $x = $resp[(int)$wid] ?? null;
        if ($x === null) $out[(int)$pub['id']] = 'WooCommerce no confirmó el cambio';
        elseif (!empty($x['error'])) $out[(int)$pub['id']] = mb_substr('WooCommerce: ' . ($x['error']['message'] ?? $x['error']['code'] ?? 'error'), 0, 500);
        elseif (array_key_exists('manage_stock', $x) && $x['manage_stock'] !== true) $out[(int)$pub['id']] = WOO_AVISO_INVENTARIO;
        else $out[(int)$pub['id']] = null;
    }
    return $out;
}

/* ---------- Reconciliación de stock ---------- */

/** Revisa las publicaciones de Woo no revisadas en 20 horas (de 100 en 100) y anota las diferencias. */
function woo_reconciliar_stock(float $segundos = 40.0, ?int $solo_tienda = null): array
{
    $r = ['revisadas' => 0, 'diferentes' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $w = $solo_tienda ? ' AND id = ' . (int)$solo_tienda : '';
    foreach (filas("SELECT id, nombre FROM tiendas_woo WHERE activo = 1 AND sincronizar_stock = 1$w") as $t) {
        $tid = (int)$t['id'];
        while (microtime(true) < $limite) {
            $pubs = filas("SELECT * FROM publicaciones WHERE origen = 'woo' AND tienda_woo_id = ? AND producto_id IS NOT NULL AND sincroniza = 1
                             AND (revisado IS NULL OR revisado < NOW() - INTERVAL 20 HOUR)
                           ORDER BY revisado IS NOT NULL, revisado, externo_id LIMIT 100", [$tid]);
            if (!$pubs) break;
            try {
                $tiene = woo_stock_publicado($tid, $pubs);
            } catch (Throwable $ex) {
                $r['errores']++;
                q('UPDATE tiendas_woo SET ultimo_error = ? WHERE id = ?', [mb_substr('Reconciliar stock: ' . $ex->getMessage(), 0, 500), $tid]);
                break;
            }
            foreach ($pubs as $pub) {
                $r['revisadas']++;
                if (anotar_revision_stock($pub, $tiene[(int)$pub['id']] ?? null)) $r['diferentes']++;
            }
        }
        q('UPDATE tiendas_woo SET ultima_reconciliacion = NOW() WHERE id = ?', [$tid]);
    }
    return $r;
}

/** [pub_id => stock_quantity en Woo] (null si Woo no gestiona su inventario). */
function woo_stock_publicado(int $tid, array $pubs): array
{
    $simples = [];
    $por_padre = [];
    foreach ($pubs as $p) {
        if ((string)$p['variacion_id'] === '') $simples[(int)$p['externo_id']][] = $p;
        else $por_padre[(int)$p['externo_id']][(int)$p['variacion_id']] = $p;
    }
    $out = [];
    $leer = fn(array $x) => ($x['manage_stock'] ?? false) === true && ($x['stock_quantity'] ?? null) !== null ? (int)$x['stock_quantity'] : null;
    foreach (array_chunk(array_keys($simples), 100) as $ids) {
        $lista = woo_api_ok($tid, 'GET', 'products', null, ['include' => implode(',', $ids), 'per_page' => 100]);
        foreach ($lista as $x) foreach ($simples[(int)$x['id']] ?? [] as $p) $out[(int)$p['id']] = $leer($x);
    }
    foreach ($por_padre as $padre => $vars) {
        $lista = woo_api_ok($tid, 'GET', "products/$padre/variations", null, ['include' => implode(',', array_keys($vars)), 'per_page' => 100]);
        foreach ($lista as $x) if (isset($vars[(int)$x['id']])) $out[(int)$vars[(int)$x['id']]['id']] = $leer($x);
    }
    return $out;
}

/* ---------- Reconciliación de pedidos (por si se perdió un webhook) ---------- */

/** Lee los pedidos de las últimas 48 h de cada tienda activa y encola los que no son venta todavía. */
function woo_reconciliar_pedidos(): array
{
    $r = ['revisados' => 0, 'encolados' => 0, 'errores' => 0];
    foreach (filas('SELECT id, estados_que_crean_venta FROM tiendas_woo WHERE activo = 1') as $t) {
        $tid = (int)$t['id'];
        $desde = gmdate('Y-m-d\TH:i:s', time() - 48 * 3600);
        try {
            for ($pag = 1; $pag <= 10; $pag++) {
                $res = woo_api($tid, 'GET', 'orders', null, ['modified_after' => $desde, 'dates_are_gmt' => 'true', 'per_page' => 100, 'page' => $pag]);
                if ($res['http'] !== 200 || !is_array($res['datos'])) throw new RuntimeException(woo_error_de($res) ?? 'Sin respuesta');
                foreach ($res['datos'] as $o) {
                    $r['revisados']++;
                    $numero = (string)($o['number'] ?? $o['id']);
                    $v = fila('SELECT estado, estado_externo FROM ventas WHERE tienda_woo_id = ? AND numero_venta = ?', [$tid, $numero]);
                    $estado = (string)($o['status'] ?? '');
                    $hace_falta = $v ? ($v['estado_externo'] !== $estado && ($v['estado'] !== 'cancelada' || !in_array($estado, WOO_ESTADOS_CANCELAN, true)))
                                     : !in_array($estado, WOO_ESTADOS_CANCELAN, true);
                    if ($hace_falta && guardar_evento('woo', null, $tid, 'order.updated', (string)$o['id'], json_encode(['id' => (int)$o['id'], 'number' => $numero]), 'reconciliar:' . $estado . ':' . ($o['date_modified_gmt'] ?? ''))) $r['encolados']++;
                }
                if ($pag >= (int)($res['encabezados']['x-wp-totalpages'] ?? 1) || !$res['datos']) break;
            }
        } catch (Throwable $ex) {
            $r['errores']++;
            q('UPDATE tiendas_woo SET ultimo_error = ? WHERE id = ?', [mb_substr('Reconciliar pedidos: ' . $ex->getMessage(), 0, 500), $tid]);
        }
    }
    return $r;
}

registrar_procesador('woo', 'order.created', 'woo_procesar_pedido');
registrar_procesador('woo', 'order.updated', 'woo_procesar_pedido');
registrar_procesador('woo', 'order.deleted', 'woo_procesar_pedido');
registrar_procesador('woo', 'order.restored', 'woo_procesar_pedido');
registrar_procesador('woo', 'product.created', 'woo_procesar_producto');
registrar_procesador('woo', 'product.updated', 'woo_procesar_producto');
registrar_procesador('woo', 'product.deleted', 'woo_procesar_producto');
registrar_procesador('woo', 'product.restored', 'woo_procesar_producto');
registrar_procesador('woo', 'importar_productos', 'woo_procesar_pagina_importacion');
// Cualquier otro tema que manden las tiendas (cupones, clientes…) no nos sirve: se ignora en lugar de quedarse pendiente.
registrar_procesador('woo', '*', fn(array $e) => 'ignorado');
