<?php
declare(strict_types=1);

/* ---------- Mercado Libre: ventas entrando solas (7.5) ----------
   Procesadores de la bandeja de eventos:
     orders_v2  → orden/carrito pagado = una venta (un pack = un envío = un paquete); cancelada → cancelar.
     shipments  → guía, logística y fecha límite; "enviado" → despachada (o aviso si bodega no terminó).
     items      → vuelve a leer la publicación (estado, SKU, variaciones, logística).
   Nunca se confía en la notificación: siempre se consulta el recurso con el token de esa cuenta.
   Modo sombra (cuentas_ml.modo_ventas = 'sombra'): la orden NO crea venta; se anota en ml_sombra y se compara
   contra la venta que la bodega capturó a mano. */

/** Canal de venta de Mercado Libre (el que pide cuenta de ML). */
function canal_ml_id(): int
{
    static $id = null;
    if ($id === null) $id = (int)valor('SELECT id FROM canales_venta WHERE pide_cuenta_ml = 1 ORDER BY activo DESC, id LIMIT 1');
    if (!$id) throw new RuntimeException('No hay un canal de venta que pida cuenta de Mercado Libre (Listas → Canales de venta).');
    return $id;
}

/** Fecha ISO de ML (con zona) a la hora local de la app. */
function ml_fecha_local(?string $iso, string $formato = 'Y-m-d H:i:s'): ?string
{
    if (!$iso) return null;
    try {
        return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format($formato);
    } catch (Throwable $ex) {
        return null;
    }
}

/** Cuenta lista para consultar ML; si necesita reautorizarse, lanza excepción (el evento se reintenta). */
function ml_cuenta_para_procesar(int $cuenta_id): array
{
    $c = fila('SELECT * FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$c) throw new RuntimeException('La cuenta ya no existe.');
    if (!in_array($c['estado_conexion'], ['conectada', 'pausada'], true)) throw new RuntimeException('La cuenta ' . $c['alias'] . ' no está conectada (' . $c['estado_conexion'] . ').');
    return $c;
}

/** Producto de un renglón de la orden: por publicación ligada (item + variación); si no, por SKU. */
function ml_ligar_renglon(int $cuenta_id, array $oi): array
{
    $item = (string)($oi['item']['id'] ?? '');
    $var = isset($oi['item']['variation_id']) && $oi['item']['variation_id'] !== null ? (string)$oi['item']['variation_id'] : '';
    $sku = trim((string)($oi['item']['seller_sku'] ?? '')) ?: null;
    $pub = fila("SELECT id, producto_id, logistica, sku_externo FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND tienda_woo_id = 0 AND externo_id = ? AND variacion_id = ?",
        [$cuenta_id, $item, $var]);
    $producto = $pub && $pub['producto_id'] ? (int)$pub['producto_id'] : null;
    if (!$producto && $sku !== null) $producto = (int)valor('SELECT id FROM productos WHERE sku = ? AND activo = 1', [$sku]) ?: null;
    return [
        'producto_id' => $producto,
        'publicacion_id' => $pub ? (int)$pub['id'] : null,
        'sku_externo' => $sku ?? ($pub['sku_externo'] ?? null) ?? $item . ($var !== '' ? "/$var" : ''),
        'cantidad' => max(1, (int)($oi['quantity'] ?? 1)),
        'precio_unitario' => isset($oi['unit_price']) ? (float)$oi['unit_price'] : null,
        'full' => $pub && ($pub['logistica'] ?? '') === 'fulfillment',
        'titulo' => (string)($oi['item']['title'] ?? ''),
    ];
}

/**
 * Datos del envío (logística, estado, guía) o [] si no se pudo leer. ml_llamar() agrega el encabezado
 * x-format-new: true, obligatorio en /shipments desde el 12 oct 2025.
 */
function ml_envio(int $cuenta_id, $shipment_id): array
{
    if (!$shipment_id) return [];
    $r = ml_api($cuenta_id, 'GET', '/shipments/' . rawurlencode((string)$shipment_id));
    return $r['http'] === 200 && is_array($r['datos']) ? $r['datos'] : [];
}

/** Logística de un envío de ML (fulfillment, cross_docking, drop_off, self_service…). */
function ml_logistica_de(array $envio): ?string
{
    $l = $envio['logistic']['type'] ?? ($envio['logistic_type'] ?? null);
    return $l !== null ? mb_substr((string)$l, 0, 30) : null;
}

/**
 * Fecha y hora máxima para despachar: GET /shipments/{id}/sla → expected_date.
 * (estimated_handling_limit se retiró el 13 may 2025; se usa solo si /sla no responde y el envío aún lo trae.)
 */
function ml_fecha_limite(int $cuenta_id, $shipment_id, array $envio = []): ?string
{
    if ($shipment_id) {
        $r = ml_api($cuenta_id, 'GET', '/shipments/' . rawurlencode((string)$shipment_id) . '/sla');
        if ($r['http'] === 200 && is_array($r['datos']) && !empty($r['datos']['expected_date'])) return ml_fecha_local((string)$r['datos']['expected_date']);
    }
    return ml_fecha_local($envio['shipping_option']['estimated_handling_limit']['date'] ?? ($envio['lead_time']['estimated_handling_limit']['date'] ?? null));
}

/** Estado y subestado del envío (ready_to_ship / ready_to_print, printed, shipped…). */
function ml_estado_envio_de(array $envio): array
{
    $st = $envio['status'] ?? null;
    $sub = $envio['substatus'] ?? ($envio['sub_status'] ?? null);
    return ['ml_envio_estado' => $st !== null ? mb_substr((string)$st, 0, 30) : null, 'ml_envio_subestado' => $sub !== null ? mb_substr((string)$sub, 0, 40) : null];
}

/**
 * Lo que pagó el vendedor por el envío: GET /shipments/{id}/costs → senders[].cost.
 * null si no se pudo leer. CONFIRMAR la forma con una venta real.
 */
function ml_costo_envio(int $cuenta_id, $shipment_id): ?float
{
    if (!$shipment_id) return null;
    $r = ml_api($cuenta_id, 'GET', '/shipments/' . rawurlencode((string)$shipment_id) . '/costs');
    if ($r['http'] !== 200 || !is_array($r['datos'])) return null;
    $senders = (array)($r['datos']['senders'] ?? []);
    if (!$senders) return null;
    return round(array_sum(array_map(fn($x) => (float)($x['cost'] ?? 0), $senders)), 2);
}

/** Comisión (sale_fee de cada renglón × cantidad), costo del envío y estado del envío de una orden o carrito. */
function ml_datos_dinero_envio(int $cuenta_id, $shipment_id, array $envio, array $pagadas): array
{
    $comision = null;
    foreach ($pagadas as $o) foreach ((array)($o['order_items'] ?? []) as $oi) {
        if (isset($oi['sale_fee'])) $comision = ($comision ?? 0.0) + (float)$oi['sale_fee'] * max(1, (int)($oi['quantity'] ?? 1));
    }
    // Costo del envío: uno por envío distinto (un carrito comparte envío; las órdenes de un kit pueden no hacerlo).
    $envios = array_values(array_unique(array_filter(array_merge([(string)$shipment_id], array_map(fn($o) => (string)($o['shipping']['id'] ?? ''), $pagadas)))));
    $costos = array_filter(array_map(fn($s) => ml_costo_envio($cuenta_id, $s), $envios), fn($x) => $x !== null);
    return ml_estado_envio_de($envio) + ['comision_ml' => $comision !== null ? round($comision, 2) : null, 'costo_envio_ml' => $costos ? round(array_sum($costos), 2) : null];
}

/** Guarda en la venta los datos de ML que no son de bodega (solo los que vienen con valor). */
function ml_guardar_extra_venta(int $venta_id, array $extra): void
{
    $extra = array_filter(array_intersect_key($extra, array_flip(['ml_envio_estado', 'ml_envio_subestado', 'comision_ml', 'costo_envio_ml', 'ml_kit_titulo'])), fn($x) => $x !== null);
    if (!$extra) return;
    q('UPDATE ventas SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($extra))) . ' WHERE id = ?', array_merge(array_values($extra), [$venta_id]));
}

/* ---------- orders_v2 ---------- */

function ml_procesar_orden(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    if (!preg_match('#(\d+)$#', (string)$e['recurso'], $m)) return 'ignorado';
    $c = ml_cuenta_para_procesar($cuenta_id);
    $orden = ml_api_ok($cuenta_id, 'GET', '/orders/' . $m[1]);

    // Todas las órdenes del carrito (pack). Sin pack: una orden = una venta.
    $ordenes = [(string)$orden['id'] => $orden];
    $pack = !empty($orden['pack_id']) ? (string)$orden['pack_id'] : null;
    $pack_datos = [];
    if ($pack) {
        $p = $pack_datos = ml_api_ok($cuenta_id, 'GET', '/packs/' . rawurlencode($pack));
        foreach ((array)($p['orders'] ?? []) as $po) {
            $oid = (string)($po['id'] ?? '');
            if ($oid !== '' && !isset($ordenes[$oid])) $ordenes[$oid] = ml_api_ok($cuenta_id, 'GET', '/orders/' . $oid);
        }
    }
    // Kit virtual (012): sin pack, ML manda una orden por componente; todas forman una venta, como un carrito.
    $kit = null;
    $sid = isset($orden['shipping']['id']) && $orden['shipping']['id'] ? (string)$orden['shipping']['id'] : null;
    if (!$pack && ml_orden_es_de_kit($cuenta_id, $orden)) {
        $kit = ml_grupo_kit($cuenta_id, $orden);
        // Las que ya están en una venta del mismo kit también cuentan (si el bundle no respondió, se une por el envío).
        $ph = implode(',', array_fill(0, count($kit['ordenes']), '?'));
        $vk = fila("SELECT v.* FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id IN ($ph) LIMIT 1", array_merge([$cuenta_id], $kit['ordenes']))
            ?: venta_kit_por_envio($cuenta_id, $sid);
        $ids = $kit['ordenes'];
        if ($vk) $ids = array_merge($ids, array_map('strval', array_column(filas('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ?', [(int)$vk['id']]), 'ml_order_id')));
        foreach (array_unique($ids) as $oid) if (!isset($ordenes[$oid])) $ordenes[$oid] = ml_api_ok($cuenta_id, 'GET', '/orders/' . $oid);
    }
    $pagadas = array_filter($ordenes, fn($o) => ($o['status'] ?? '') === 'paid');
    $canceladas = array_filter($ordenes, fn($o) => ($o['status'] ?? '') === 'cancelled');
    $numero = $pack ?? ($kit ? ml_numero_kit($kit) : (string)$orden['id']);
    $grupo = $kit ? 'kit' : 'carrito';

    $envio = ml_envio($cuenta_id, $orden['shipping']['id'] ?? null);
    // Split (012): ML dividió el paquete en dos envíos. Las órdenes canceladas por eso NO son una cancelación.
    $split = $canceladas && ml_es_split($canceladas, $pack_datos, $envio);
    $canceladas_de_verdad = array_filter($canceladas, fn($o) => ml_codigo_cancelacion($o) !== 'pack_splitted');
    $extra = ml_datos_dinero_envio($cuenta_id, $orden['shipping']['id'] ?? null, $envio, $pagadas);
    $renglones = [];
    foreach ($pagadas as $o) foreach ((array)($o['order_items'] ?? []) as $oi) $renglones[] = ml_ligar_renglon($cuenta_id, $oi) + ['orden' => (string)$o['id']];
    if ($kit) $extra['ml_kit_titulo'] = ml_titulo_kit($cuenta_id, $kit, $ordenes);
    $es_full = ml_logistica_de($envio) === 'fulfillment' || ($renglones && !array_filter($renglones, fn($r) => !$r['full']));
    $d = [
        'origen' => 'api_ml', 'canal_id' => canal_ml_id(), 'cuenta_ml_id' => $cuenta_id, 'tienda_woo_id' => null,
        'numero_venta' => $numero, 'ml_pack_id' => $pack, 'ordenes_ml' => array_map('strval', array_keys($pagadas ?: $ordenes)),
        'ml_shipment_id' => $orden['shipping']['id'] ?? null, 'logistica' => ml_logistica_de($envio),
        'fecha_limite_despacho' => !$es_full ? ml_fecha_limite($cuenta_id, $orden['shipping']['id'] ?? null, $envio) : null, 'estado_externo' => (string)($orden['status'] ?? ''),
        'fecha_venta' => ml_fecha_local((string)($orden['date_created'] ?? ''), 'Y-m-d') ?? date('Y-m-d'),
        'es_full' => $es_full,
    ];

    if ($c['modo_ventas'] === 'sombra') {
        // En sombra el split solo se anota (sin avisar de una cancelación que no existió).
        if ($split && !$pagadas) $d['estado_externo'] = 'pack_splitted';
        $manual = ml_anotar_sombra($c, $d, $renglones, $ordenes, $pagadas, $split ? $canceladas_de_verdad : $canceladas);
        if ($manual) ml_guardar_extra_venta($manual, $extra);
        return 'hecho';
    }

    $existente = venta_externa_existente(['ordenes_ml' => array_map('strval', array_keys($ordenes))] + $d);
    if (!$existente && $kit) $existente = venta_kit_por_envio($cuenta_id, $sid);
    if (!$pagadas && $split) {
        if ($existente) ml_marcar_division($existente, $numero);
        return $existente ? 'hecho' : 'ignorado';
    }
    // Un envío nuevo de un split: se liga a la venta original (mismas piezas, otra guía); no es otra venta.
    if ($pagadas && $sid && ($v_split = ml_venta_de_split($cuenta_id, $existente, $sid, $envio))) {
        ml_ligar_envio_split($v_split, $cuenta_id, $sid, $pack, $envio, array_map('strval', array_keys($pagadas)));
        return 'hecho';
    }
    $canceladas = $canceladas_de_verdad;
    if (!$pagadas) {
        if ($canceladas && count($canceladas) === count($ordenes) && $existente) {
            cancelar_venta_externa((int)$existente['id'], 'Cancelada en Mercado Libre', 'Mercado Libre');
            ml_guardar_extra_venta((int)$existente['id'], ['ml_envio_estado' => $extra['ml_envio_estado'], 'ml_envio_subestado' => $extra['ml_envio_subestado']]);
            return 'hecho';
        }
        if ($existente) q('UPDATE ventas SET estado_externo = ? WHERE id = ?', [mb_substr((string)($orden['status'] ?? ''), 0, 40), (int)$existente['id']]);
        return $existente ? 'hecho' : 'ignorado';   // pago pendiente: llegará otra notificación al pagarse
    }
    if ($canceladas && $existente) {
        crear_aviso('pack_cancelado_parcial', "venta:{$existente['id']}:" . implode(',', array_keys($canceladas)),
            "En el $grupo $numero de ML se canceló una parte (" . count($canceladas) . ' de ' . count($ordenes) . " órdenes). Revisa la venta {$existente['folio']}: hay que quitar lo cancelado a mano.",
            true, (int)$existente['id'], $cuenta_id);
    }
    if ($existente && $existente['origen'] === 'api_ml') {
        $ya = array_map('strval', array_column(filas('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ?', [(int)$existente['id']]), 'ml_order_id'));
        $nuevas = array_diff(array_map('strval', array_keys($pagadas)), $ya);
        if ($kit && $ya && $nuevas) {
            // Componentes del kit que faltaban en la venta: se unen (renglón y apartado), como si hubieran llegado juntos.
            unir_ordenes_kit($existente, $cuenta_id, array_intersect_key($pagadas, array_flip($nuevas)), $renglones);
        } elseif ($ya && $nuevas) {
            crear_aviso('pack_orden_nueva', "venta:{$existente['id']}:" . implode(',', $nuevas),
                "El carrito $numero de ML tiene órdenes que no están en la venta {$existente['folio']} (" . implode(', ', $nuevas) . '). Revisa qué falta armar.', true, (int)$existente['id'], $cuenta_id);
        }
    }
    $res = registrar_venta_externa($d, array_map(fn($r) => array_intersect_key($r, array_flip(['producto_id', 'publicacion_id', 'sku_externo', 'cantidad', 'precio_unitario'])), $renglones));
    ml_guardar_extra_venta((int)$res['id'], $extra);
    if ($kit && !$kit['ok']) {
        // El bundle no respondió: la venta se crea igual con lo que llegó; al llegar otra orden del kit se une.
        crear_aviso('kit_sin_bundle', 'venta:' . $res['id'] . ':' . $orden['id'],
            'Venta de kit: revisar que no falten componentes. Mercado Libre no respondió las órdenes relacionadas de la orden ' . $orden['id']
            . ' (venta ' . valor('SELECT folio FROM ventas WHERE id = ?', [(int)$res['id']]) . ').', true, (int)$res['id'], $cuenta_id);
    }
    return 'hecho';
}

/** Modo sombra: anota la orden y la compara contra la venta capturada a mano (si existe). Regresa el id de esa venta o null. */
function ml_anotar_sombra(array $c, array $d, array $renglones, array $ordenes, array $pagadas, array $canceladas): ?int
{
    $manual = venta_externa_existente(['ordenes_ml' => array_map('strval', array_keys($ordenes))] + $d);
    $resumen = implode(', ', array_map(fn($r) => $r['cantidad'] . ' × ' . ($r['producto_id'] ? (string)valor('SELECT COALESCE(sku, nombre) FROM productos WHERE id = ?', [$r['producto_id']]) : '¿sin ligar? ' . $r['sku_externo']), $renglones));
    $diferencia = null;
    if ($manual && $pagadas) {
        $esperado = [];
        foreach ($renglones as $r) if ($r['producto_id']) $esperado[$r['producto_id']] = ($esperado[$r['producto_id']] ?? 0) + $r['cantidad'];
        $capturado = [];
        foreach (filas('SELECT producto_id, cantidad FROM venta_partidas WHERE venta_id = ? AND producto_id IS NOT NULL', [(int)$manual['id']]) as $p) $capturado[(int)$p['producto_id']] = (int)$p['cantidad'];
        $dif = [];
        foreach ($esperado + $capturado as $pid => $_) {
            $a = $esperado[$pid] ?? 0;
            $b = $capturado[$pid] ?? 0;
            if ($a !== $b) $dif[] = (string)valor('SELECT COALESCE(sku, nombre) FROM productos WHERE id = ?', [$pid]) . ": ML $a, capturado $b";
        }
        $diferencia = $dif ? mb_substr(implode('; ', $dif), 0, 255) : null;
        completar_venta_externa((int)$manual['id'], $d);   // le pone carrito, envío y fecha límite a la venta manual
    }
    q('INSERT INTO ml_sombra (cuenta_ml_id, numero_venta, ml_order_ids, fecha_venta, estado_externo, es_full, resumen, piezas, sin_ligar, venta_id, diferencia)
       VALUES (?,?,?,?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE ml_order_ids = VALUES(ml_order_ids), estado_externo = VALUES(estado_externo), es_full = VALUES(es_full),
                               resumen = IF(VALUES(piezas) > 0, VALUES(resumen), resumen), piezas = IF(VALUES(piezas) > 0, VALUES(piezas), piezas),
                               sin_ligar = VALUES(sin_ligar), venta_id = COALESCE(VALUES(venta_id), venta_id), diferencia = VALUES(diferencia), revisado = NOW()',
        [(int)$c['id'], $d['numero_venta'], mb_substr(implode(',', array_keys($ordenes)), 0, 255), ($d['fecha_venta'] ?? date('Y-m-d')) . ' 00:00:00',
         $d['estado_externo'], $d['es_full'] ? 1 : 0, mb_substr($resumen ?: '—', 0, 500), array_sum(array_column($renglones, 'cantidad')),
         count(array_filter($renglones, fn($r) => !$r['producto_id'])), $manual ? (int)$manual['id'] : null, $diferencia]);
    if ($manual && !$pagadas && $canceladas && count($canceladas) === count($ordenes) && $manual['estado'] !== 'cancelada') {
        crear_aviso('sombra_cancelada', "venta:{$manual['id']}", "Mercado Libre canceló el número {$d['numero_venta']}, pero la venta {$manual['folio']} capturada a mano sigue activa. Cancélala si corresponde.",
            true, (int)$manual['id'], (int)$c['id']);
    }
    return $manual ? (int)$manual['id'] : null;
}

/* ---------- shipments ---------- */

function ml_procesar_envio(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    if (!preg_match('#(\d+)$#', (string)$e['recurso'], $m)) return 'ignorado';
    $c = ml_cuenta_para_procesar($cuenta_id);
    $envio = ml_api_ok($cuenta_id, 'GET', '/shipments/' . $m[1]);
    $v = venta_de_envio_ml($cuenta_id, $m[1], $envio);
    if (!$v && !empty($envio['order_id'])) {
        $v = fila('SELECT v.* FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id = ?', [$cuenta_id, (string)$envio['order_id']]);
    }
    if (!$v) return 'ignorado';   // la orden todavía no es venta (o no se pagó); al llegar la orden se lee su envío

    // Split (012). En sombra solo se anota lo que pasaría: no se toca la venta capturada a mano.
    if (ml_es_split([], [], $envio)) {
        if ($c['modo_ventas'] !== 'sombra' && (string)$v['ml_shipment_id'] === $m[1]) ml_marcar_division($v, (string)$v['numero_venta']);
        return 'hecho';
    }
    $de_split = valor('SELECT 1 FROM ventas_envios_ml WHERE venta_id = ? LIMIT 1', [(int)$v['id']])
        || ((string)$v['ml_shipment_id'] !== $m[1] && ml_sibling_de($envio) !== null);
    if ($de_split) {
        if ($c['modo_ventas'] === 'sombra') return 'hecho';
        ml_ligar_envio_split($v, $cuenta_id, $m[1], null, $envio);
        // Una venta con varios envíos sale cuando salieron todos.
        if (!$v['es_full'] && ml_todos_los_envios_salieron((int)$v['id'])) {
            marcar_enviada_externa((int)$v['id'], 'Mercado Libre', implode(', ', array_filter(array_column(array_filter(envios_ml_de_venta((int)$v['id']), fn($x) => $x['estado'] !== 'cancelled'), 'guia'))) ?: null);
        }
        return 'hecho';
    }

    $logistica = ml_logistica_de($envio);
    $limite = $v['es_full'] ? null : ml_fecha_limite($cuenta_id, $m[1], $envio);
    q('UPDATE ventas SET ml_shipment_id = ?, logistica = COALESCE(?, logistica), fecha_limite_despacho = COALESCE(?, fecha_limite_despacho) WHERE id = ?',
        [$m[1], $logistica, $limite, (int)$v['id']]);
    ml_guardar_extra_venta((int)$v['id'], ml_estado_envio_de($envio) + ($v['costo_envio_ml'] === null ? ['costo_envio_ml' => ml_costo_envio($cuenta_id, $m[1])] : []));
    if (in_array((string)($envio['status'] ?? ''), ['shipped', 'delivered'], true) && !$v['es_full']) {
        marcar_enviada_externa((int)$v['id'], 'Mercado Libre', isset($envio['tracking_number']) ? (string)$envio['tracking_number'] : null);
    }
    return 'hecho';
}

/* ---------- items ---------- */

function ml_procesar_item(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    if (!preg_match('#/items/([A-Z]{3}\d+)#', (string)$e['recurso'], $m)) return 'ignorado';
    ml_cuenta_para_procesar($cuenta_id);
    $r = ml_api($cuenta_id, 'GET', '/items/' . $m[1] . '?include_attributes=all');
    if ($r['http'] === 404) return 'ignorado';
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException('No se pudo leer la publicación ' . $m[1] . ' (HTTP ' . $r['http'] . ').');
    foreach (ml_publicaciones_de_item($cuenta_id, $r['datos']) as $pub) guardar_publicacion($pub);
    return 'hecho';
}

registrar_procesador('ml', 'orders_v2', 'ml_procesar_orden');
registrar_procesador('ml', 'shipments', 'ml_procesar_envio');
registrar_procesador('ml', 'items', 'ml_procesar_item');

/* ---------- Reconciliación de órdenes (cron cada 15 minutos) ----------
   Busca las órdenes de las últimas 48 horas de cada cuenta. Las pagadas sin venta (o sin anotar en
   sombra) y las canceladas con venta activa se mandan a la bandeja como si hubiera llegado la notificación.
   Así, una notificación perdida no se convierte en una venta perdida. */

function ml_reconciliar_ordenes(float $segundos = 40.0): array
{
    $r = ['cuentas' => 0, 'revisadas' => 0, 'encoladas' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $desde = gmdate('Y-m-d\TH:i:s.000-00:00', time() - 48 * 3600);
    foreach (filas("SELECT * FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND ml_user_id IS NOT NULL
                    ORDER BY ultima_reconciliacion IS NOT NULL, ultima_reconciliacion") as $c) {
        if (microtime(true) > $limite) break;
        $r['cuentas']++;
        try {
            for ($offset = 0; $offset < 2000 && microtime(true) < $limite; $offset += 50) {
                $res = ml_api_ok((int)$c['id'], 'GET', '/orders/search?' . http_build_query([
                    'seller' => $c['ml_user_id'], 'order.date_created.from' => $desde, 'sort' => 'date_desc', 'limit' => 50, 'offset' => $offset]));
                $lista = (array)($res['results'] ?? []);
                foreach ($lista as $o) {
                    $r['revisadas']++;
                    if (ml_orden_pendiente_de_procesar($c, $o)) {
                        if (guardar_evento('ml', (int)$c['id'], null, 'orders_v2', '/orders/' . $o['id'], json_encode(['reconciliacion' => true, 'resource' => '/orders/' . $o['id']]), 'reconciliar:' . date('YmdH'))) $r['encoladas']++;
                    }
                }
                if (count($lista) < 50 || $offset + 50 >= (int)($res['paging']['total'] ?? 0)) break;
            }
            q('UPDATE cuentas_ml SET ultima_reconciliacion = NOW() WHERE id = ?', [(int)$c['id']]);
        } catch (Throwable $ex) {
            $r['errores']++;
            q('UPDATE cuentas_ml SET ultimo_error = ? WHERE id = ?', [mb_substr('Reconciliar órdenes: ' . $ex->getMessage(), 0, 500), (int)$c['id']]);
        }
    }
    return $r;
}

/** ¿Esta orden de la búsqueda necesita procesarse? */
function ml_orden_pendiente_de_procesar(array $c, array $o): bool
{
    $estado = (string)($o['status'] ?? '');
    $oid = (string)($o['id'] ?? '');
    if ($oid === '' || !in_array($estado, ['paid', 'cancelled'], true)) return false;
    if ($c['modo_ventas'] === 'sombra') {
        $numero = !empty($o['pack_id']) ? (string)$o['pack_id'] : $oid;
        // Un kit se anota con el número del grupo: también se busca la orden en la lista de órdenes anotadas.
        $s = fila('SELECT estado_externo FROM ml_sombra WHERE cuenta_ml_id = ? AND (numero_venta = ? OR FIND_IN_SET(?, ml_order_ids)) ORDER BY numero_venta = ? DESC LIMIT 1', [(int)$c['id'], $numero, $oid, $numero]);
        return !$s || ($estado === 'cancelled' && !in_array($s['estado_externo'], ['cancelled', 'pack_splitted'], true));
    }
    $v = fila('SELECT v.estado, v.ml_split_desde, EXISTS(SELECT 1 FROM ventas_envios_ml e WHERE e.venta_id = v.id) dividida
                 FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id = ?', [(int)$c['id'], $oid]);
    if ($estado === 'paid') return !$v;
    // Cancelada por un split que ya se atendió (venta en división o con sus envíos): nada que hacer.
    if ($v && ml_codigo_cancelacion($o) === 'pack_splitted' && ($v['ml_split_desde'] || $v['dividida'])) return false;
    return $v && $v['estado'] !== 'cancelada' && $v['estado'] !== 'despachada';
}
