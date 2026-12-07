<?php
declare(strict_types=1);

/* ---------- Mercado Libre: métricas, preguntas, Full y robustez (Fases D, E y F, migración 010) ----------
   - Reposición Full sugerida por ML: GET /marketplace/fbm/sellers/{id}/user-products/replenishment?country=MX
   - Reputación y tiempo de respuesta: GET /users/{id} (seller_reputation) y /users/{id}/questions/response_time
   - Preguntas: notificación questions + GET /questions/search (sin responder); respuesta con POST /answers
   - Visitas por publicación (30 días): GET /items/visits?ids=…&date_from&date_to
   - Facturas que emite ML: GET /users/{id}/invoices/orders/{order_id} y su PDF/XML
   - Notificaciones perdidas: GET /missed_feeds?app_id=… (hasta 2 días atrás), a la bandeja de eventos
   - Tópicos nuevos: stock-locations (encola conciliación) y user-products (migraciones UPtin: re-importa)
   Las formas de respuesta se leen con tolerancia; CONFIRMAR cada una con una cuenta real. */

/* ---------- E · Reposición Full sugerida por ML ---------- */

function ml_leer_reposicion_full(float $segundos = 15.0): array
{
    $r = ['cuentas' => 0, 'sugerencias' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    foreach (filas("SELECT id, ml_user_id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND ml_user_id IS NOT NULL") as $c) {
        if (microtime(true) > $limite) break;
        $r['cuentas']++;
        $res = ml_api((int)$c['id'], 'GET', '/marketplace/fbm/sellers/' . rawurlencode((string)$c['ml_user_id']) . '/user-products/replenishment?country=MX');
        if ($res['http'] === 404) continue;   // la cuenta no usa Full
        if ($res['http'] !== 200 || !is_array($res['datos'])) { $r['errores']++; continue; }
        $lista = (array)($res['datos']['results'] ?? $res['datos']['user_products'] ?? $res['datos']);
        q('DELETE FROM full_reposicion_ml WHERE cuenta_ml_id = ?', [(int)$c['id']]);
        foreach ($lista as $x) {
            if (!is_array($x)) continue;
            $up = (string)($x['user_product_id'] ?? $x['id'] ?? '');
            if ($up === '') continue;
            $cant = (int)($x['quantity'] ?? $x['recommended_quantity'] ?? $x['suggested_quantity'] ?? $x['replenishment_quantity'] ?? 0);
            $urg = $x['urgency'] ?? $x['priority'] ?? $x['recommendation_type'] ?? null;
            q('REPLACE INTO full_reposicion_ml (cuenta_ml_id, user_product_id, cantidad, urgencia, actualizado) VALUES (?,?,?,?,NOW())',
                [(int)$c['id'], mb_substr($up, 0, 40), $cant, $urg !== null ? mb_substr((string)$urg, 0, 30) : null]);
            $r['sugerencias']++;
        }
    }
    return $r;
}

/** Sugerencia de ML para las publicaciones de un producto en una cuenta: ['cantidad', 'urgencia'] o null. */
function sugerencia_full_ml(int $cuenta_id, int $producto_id): ?array
{
    $f = fila("SELECT SUM(r.cantidad) cantidad, MIN(r.urgencia) urgencia, MAX(r.actualizado) actualizado
                 FROM full_reposicion_ml r
                WHERE r.cuenta_ml_id = ? AND r.user_product_id IN (SELECT user_product_id FROM publicaciones
                       WHERE origen = 'ml' AND cuenta_ml_id = ? AND producto_id = ? AND user_product_id IS NOT NULL)", [$cuenta_id, $cuenta_id, $producto_id]);
    return $f && $f['actualizado'] !== null ? ['cantidad' => (int)$f['cantidad'], 'urgencia' => $f['urgencia'], 'actualizado' => $f['actualizado']] : null;
}

const URGENCIAS_FULL = ['URGENT' => 'Urgente', 'THIS_WEEK' => 'Esta semana', 'NEXT_WEEK' => 'Próxima semana', 'NOT_URGENT' => 'Sin prisa'];

/* ---------- E · Reputación y tiempo de respuesta por cuenta ---------- */

function ml_leer_metricas_cuentas(float $segundos = 20.0, bool $todas = false): array
{
    $r = ['cuentas' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $w = $todas ? '' : ' AND (metricas_actualizadas IS NULL OR metricas_actualizadas < NOW() - INTERVAL 20 HOUR)';
    foreach (filas("SELECT id, ml_user_id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND ml_user_id IS NOT NULL$w") as $c) {
        if (microtime(true) > $limite) break;
        try {
            $u = ml_api_ok((int)$c['id'], 'GET', '/users/' . rawurlencode((string)$c['ml_user_id']));
            $t = ml_api((int)$c['id'], 'GET', '/users/' . rawurlencode((string)$c['ml_user_id']) . '/questions/response_time');
            q('UPDATE cuentas_ml SET reputacion = ?, tiempo_respuesta = ?, metricas_actualizadas = NOW() WHERE id = ?',
                [json_encode($u['seller_reputation'] ?? null), $t['http'] === 200 ? json_encode($t['datos']) : null, (int)$c['id']]);
            $r['cuentas']++;
        } catch (Throwable $ex) {
            $r['errores']++;
        }
    }
    return $r;
}

/** Tablero por cuenta: lo que se muestra de cada una. */
function tablero_cuentas_ml(): array
{
    $out = [];
    $preg = array_column(filas("SELECT cuenta_ml_id, COUNT(*) n FROM preguntas_ml WHERE estado = 'UNANSWERED' GROUP BY cuenta_ml_id"), 'n', 'cuenta_ml_id');
    $recl = array_column(filas("SELECT cuenta_ml_id, COUNT(*) n FROM reclamos_ml WHERE estado = 'opened' GROUP BY cuenta_ml_id"), 'n', 'cuenta_ml_id');
    $atr = array_column(filas("SELECT cuenta_ml_id, COUNT(*) n FROM ventas WHERE cuenta_ml_id IS NOT NULL AND es_full = 0
                                 AND estado IN ('pendiente_surtir','surtida','empacada') AND fecha_limite_despacho < NOW() GROUP BY cuenta_ml_id"), 'n', 'cuenta_ml_id');
    foreach (filas('SELECT id, alias, nickname, estado_conexion, reputacion, tiempo_respuesta, metricas_actualizadas FROM cuentas_ml WHERE activo = 1 ORDER BY alias') as $c) {
        $rep = json_decode((string)$c['reputacion'], true) ?: [];
        $t = json_decode((string)$c['tiempo_respuesta'], true) ?: [];
        $m = (array)($rep['metrics'] ?? []);
        $tasa = fn(string $k) => isset($m[$k]['rate']) ? round((float)$m[$k]['rate'] * 100, 2) : null;
        $min = $t['total']['response_time'] ?? ($t['response_time'] ?? null);
        $out[] = [
            'id' => (int)$c['id'], 'alias' => $c['alias'], 'nickname' => $c['nickname'], 'conectada' => $c['estado_conexion'] === 'conectada',
            'nivel' => $rep['level_id'] ?? null, 'lider' => $rep['power_seller_status'] ?? null,
            'reclamos' => $tasa('claims'), 'atrasos' => $tasa('delayed_handling_time'), 'cancelaciones' => $tasa('cancellations'),
            'ventas_60d' => isset($m['sales']['completed']) ? (int)$m['sales']['completed'] : null,
            'respuesta_min' => $min !== null ? (int)$min : null,
            'preguntas' => (int)($preg[$c['id']] ?? 0), 'reclamos_abiertos' => (int)($recl[$c['id']] ?? 0), 'atrasados' => (int)($atr[$c['id']] ?? 0),
            'actualizado' => $c['metricas_actualizadas'],
        ];
    }
    return $out;
}

/** "5_green" → ['Verde', 'verde']; nivel de reputación para mostrar. */
function nivel_reputacion(?string $nivel): array
{
    $mapa = ['5_green' => ['Verde', 'verde'], '4_light_green' => ['Verde claro', 'verde'], '3_yellow' => ['Amarilla', 'aviso'],
             '2_orange' => ['Naranja', 'aviso'], '1_red' => ['Roja', 'rojo']];
    return $mapa[(string)$nivel] ?? ['Sin datos', ''];
}

/* ---------- E · Preguntas ---------- */

function ml_procesar_pregunta(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    if (!preg_match('#questions/(\d+)#', (string)$e['recurso'], $m)) return 'ignorado';
    ml_cuenta_para_procesar($cuenta_id);
    $r = ml_api($cuenta_id, 'GET', '/questions/' . $m[1] . '?api_version=4');
    if ($r['http'] === 404) { q("UPDATE preguntas_ml SET estado = 'DELETED' WHERE cuenta_ml_id = ? AND question_id = ?", [$cuenta_id, $m[1]]); return 'hecho'; }
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException('No se pudo leer la pregunta ' . $m[1] . ' (HTTP ' . $r['http'] . ').');
    guardar_pregunta_ml($cuenta_id, $r['datos']);
    return 'hecho';
}

function guardar_pregunta_ml(int $cuenta_id, array $p): void
{
    $resp = is_array($p['answer'] ?? null) ? $p['answer'] : null;
    q('INSERT INTO preguntas_ml (cuenta_ml_id, question_id, item_id, texto, estado, creada, respuesta, respondida) VALUES (?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE estado = VALUES(estado), respuesta = COALESCE(VALUES(respuesta), respuesta), respondida = COALESCE(VALUES(respondida), respondida)',
        [$cuenta_id, (string)$p['id'], isset($p['item_id']) ? (string)$p['item_id'] : null, mb_substr((string)($p['text'] ?? ''), 0, 2000),
         mb_substr((string)($p['status'] ?? 'UNANSWERED'), 0, 30), ml_fecha_local($p['date_created'] ?? null),
         $resp ? (string)($resp['text'] ?? '') : null, $resp ? ml_fecha_local($resp['date_created'] ?? null) : null]);
}

/** Trae las preguntas sin responder de cada cuenta (por si se perdió una notificación). */
function ml_reconciliar_preguntas(float $segundos = 15.0): array
{
    $r = ['cuentas' => 0, 'preguntas' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    foreach (filas("SELECT id, ml_user_id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND ml_user_id IS NOT NULL") as $c) {
        if (microtime(true) > $limite) break;
        $r['cuentas']++;
        try {
            $res = ml_api_ok((int)$c['id'], 'GET', '/questions/search?' . http_build_query(['seller_id' => $c['ml_user_id'], 'status' => 'UNANSWERED', 'api_version' => 4, 'limit' => 50]));
            $vistas = [];
            foreach ((array)($res['questions'] ?? []) as $p) {
                if (!is_array($p) || empty($p['id'])) continue;
                guardar_pregunta_ml((int)$c['id'], $p);
                $vistas[] = (string)$p['id'];
                $r['preguntas']++;
            }
            // Las que aquí decían "sin responder" y ML ya no las regresa: se respondieron o cerraron en ML.
            if ((int)($res['total'] ?? count($vistas)) <= 50) {
                $marcas = $vistas ? ' AND question_id NOT IN (' . implode(',', array_map('intval', $vistas)) . ')' : '';
                q("UPDATE preguntas_ml SET estado = 'ANSWERED' WHERE cuenta_ml_id = ? AND estado = 'UNANSWERED'$marcas", [(int)$c['id']]);
            }
        } catch (Throwable $ex) {
            $r['errores']++;
        }
    }
    return $r;
}

/** Responde una pregunta desde la app. */
function responder_pregunta_ml(int $id, string $texto, array $usuario): void
{
    $p = fila('SELECT * FROM preguntas_ml WHERE id = ?', [$id]);
    if (!$p) throw new RuntimeException('Esa pregunta no existe.');
    if ($p['estado'] !== 'UNANSWERED') throw new RuntimeException('Esa pregunta ya no está sin responder.');
    $texto = trim($texto);
    if ($texto === '') throw new RuntimeException('Escribe la respuesta.');
    if (mb_strlen($texto) > 2000) throw new RuntimeException('La respuesta no puede pasar de 2000 caracteres.');
    $r = ml_api((int)$p['cuenta_ml_id'], 'POST', '/answers', ['question_id' => (int)$p['question_id'], 'text' => $texto]);
    if ($err = ml_error_de($r)) {
        q('UPDATE preguntas_ml SET error = ? WHERE id = ?', [$err, $id]);
        throw new RuntimeException($err);
    }
    q("UPDATE preguntas_ml SET estado = 'ANSWERED', respuesta = ?, respondida = NOW(), respondida_por = ?, error = NULL WHERE id = ?", [$texto, (int)$usuario['id'], $id]);
    bitacora('integracion', $usuario['nombre'] . ' respondió una pregunta de Mercado Libre (' . $p['item_id'] . ')', 'cuenta_ml', (int)$p['cuenta_ml_id']);
}

/* ---------- E · Visitas por publicación (conversión) ---------- */

/** Visitas de los últimos 30 días de cada item de ML, de 50 en 50 (una vez al día por publicación). */
function ml_leer_visitas(float $segundos = 20.0): array
{
    $r = ['items' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    $desde = date('Y-m-d', strtotime('-30 days'));
    $hasta = date('Y-m-d');
    foreach (filas("SELECT id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada')") as $c) {
        while (microtime(true) < $limite) {
            $items = array_column(filas("SELECT DISTINCT externo_id FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ?
                                           AND estado_externo IN ('active','paused_sin_stock')
                                           AND (visitas_actualizadas IS NULL OR visitas_actualizadas < NOW() - INTERVAL 20 HOUR) LIMIT 50", [(int)$c['id']]), 'externo_id');
            if (!$items) break;
            $res = ml_api((int)$c['id'], 'GET', '/items/visits?' . http_build_query(['ids' => implode(',', $items), 'date_from' => $desde, 'date_to' => $hasta]));
            $marcas = implode(',', array_fill(0, count($items), '?'));
            if ($res['http'] !== 200 || !is_array($res['datos'])) {
                $r['errores']++;
                q("UPDATE publicaciones SET visitas_actualizadas = NOW() WHERE origen = 'ml' AND cuenta_ml_id = ? AND externo_id IN ($marcas)", array_merge([(int)$c['id']], $items));
                break;
            }
            $visitas = [];
            foreach ($res['datos'] as $k => $x) {
                if (is_array($x)) $visitas[(string)($x['item_id'] ?? $x['id'] ?? $k)] = (int)($x['total_visits'] ?? $x['visits'] ?? 0);
                elseif (is_numeric($x)) $visitas[(string)$k] = (int)$x;
            }
            foreach ($items as $it) {
                q("UPDATE publicaciones SET visitas_30d = ?, visitas_actualizadas = NOW() WHERE origen = 'ml' AND cuenta_ml_id = ? AND externo_id = ?",
                    [$visitas[$it] ?? null, (int)$c['id'], $it]);
                $r['items']++;
            }
        }
    }
    return $r;
}

/** Conversión por publicación de ML: visitas y piezas vendidas en 30 días. */
function conversion_publicaciones(int $cuenta = 0, string $orden = 'visitas', int $limite = 200): array
{
    $w = $cuenta ? ' AND pu.cuenta_ml_id = ' . $cuenta : '';
    $rows = filas("SELECT pu.externo_id, pu.cuenta_ml_id, c.alias cuenta, MAX(pu.titulo) titulo, MAX(pu.visitas_30d) visitas,
                          MAX(p.id) producto_id, MAX(p.sku) sku, MAX(p.nombre) nombre,
                          COALESCE((SELECT SUM(vp.cantidad) FROM venta_partidas vp JOIN ventas v ON v.id = vp.venta_id JOIN publicaciones p2 ON p2.id = vp.publicacion_id
                                     WHERE p2.origen = 'ml' AND p2.cuenta_ml_id = pu.cuenta_ml_id AND p2.externo_id = pu.externo_id
                                       AND v.estado <> 'cancelada' AND v.fecha_venta >= CURDATE() - INTERVAL 30 DAY), 0) vendidas
                     FROM publicaciones pu JOIN cuentas_ml c ON c.id = pu.cuenta_ml_id LEFT JOIN productos p ON p.id = pu.producto_id
                    WHERE pu.origen = 'ml' AND pu.visitas_30d IS NOT NULL$w
                    GROUP BY pu.cuenta_ml_id, pu.externo_id, c.alias");
    foreach ($rows as &$r) {
        $r['visitas'] = (int)$r['visitas'];
        $r['vendidas'] = (int)$r['vendidas'];
        $r['conversion'] = $r['visitas'] > 0 ? round($r['vendidas'] * 100 / $r['visitas'], 2) : null;
    }
    unset($r);
    usort($rows, $orden === 'conversion'
        ? fn($a, $b) => [$a['conversion'] ?? 999, -$a['visitas']] <=> [$b['conversion'] ?? 999, -$b['visitas']]
        : fn($a, $b) => $b['visitas'] <=> $a['visitas']);
    return array_slice($rows, 0, $limite);
}

/* ---------- D · Facturas que emite ML ---------- */

/**
 * Factura de una venta de ML: ['nombre', 'tipo', 'contenido'] del PDF o XML. Lanza excepción si no hay.
 * CONFIRMAR rutas con una venta facturada real (en México la emite ML para ventas con factura).
 */
function ml_factura_venta(int $venta_id, string $formato): array
{
    $formato = $formato === 'xml' ? 'xml' : 'pdf';
    $v = fila('SELECT v.id, v.folio, v.cuenta_ml_id, c.ml_user_id FROM ventas v JOIN cuentas_ml c ON c.id = v.cuenta_ml_id WHERE v.id = ?', [$venta_id]);
    if (!$v) throw new RuntimeException('Esa venta no es de Mercado Libre.');
    $orden = valor('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ? ORDER BY ml_order_id LIMIT 1', [$venta_id]);
    if (!$orden) throw new RuntimeException('La venta no tiene orden de Mercado Libre.');
    $uid = rawurlencode((string)$v['ml_user_id']);
    $r = ml_api((int)$v['cuenta_ml_id'], 'GET', "/users/$uid/invoices/orders/" . rawurlencode((string)$orden));
    if ($r['http'] === 404) throw new RuntimeException('Mercado Libre no tiene factura para esta venta.');
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException(ml_error_de($r) ?? 'No se pudo leer la factura.');
    $fid = $r['datos']['id'] ?? ($r['datos'][0]['id'] ?? null);
    if (!$fid) throw new RuntimeException('Mercado Libre no regresó el número de la factura.');
    $d = ml_api((int)$v['cuenta_ml_id'], 'GET', "/users/$uid/invoices/documents/$formato/" . rawurlencode((string)$fid));
    if ($d['http'] !== 200 || ($d['cuerpo'] ?? '') === '') throw new RuntimeException(ml_error_de($d) ?? 'No se pudo descargar la factura.');
    return ['nombre' => 'factura-' . $v['folio'] . ".$formato", 'tipo' => $formato === 'xml' ? 'application/xml' : 'application/pdf', 'contenido' => (string)$d['cuerpo']];
}

/* ---------- F · Notificaciones perdidas ---------- */

/** Lee /missed_feeds (2 días) y mete a la bandeja lo que no llegó. La clave única evita duplicados. */
function ml_leer_notificaciones_perdidas(float $segundos = 15.0): array
{
    $r = ['leidas' => 0, 'nuevas' => 0, 'errores' => 0];
    $app = trim((string)ajuste_app('ml_app_id', '')) ?: trim((string)config('ml_client_id', ''));
    $cuenta = (int)valor("SELECT id FROM cuentas_ml WHERE activo = 1 AND estado_conexion = 'conectada' ORDER BY id LIMIT 1");
    if ($app === '' || !$cuenta) return $r;
    $limite = microtime(true) + $segundos;
    $usuarios = array_column(filas('SELECT id, ml_user_id FROM cuentas_ml WHERE ml_user_id IS NOT NULL'), 'id', 'ml_user_id');
    foreach ([[], ['topic' => 'items', 'site_id' => 'MLM']] as $extra) {
        for ($offset = 0; $offset < 2000 && microtime(true) < $limite; $offset += 100) {
            $res = ml_api($cuenta, 'GET', '/missed_feeds?' . http_build_query(['app_id' => $app, 'offset' => $offset, 'limit' => 100] + $extra));
            if ($res['http'] !== 200 || !is_array($res['datos'])) { $r['errores']++; break; }
            $msgs = (array)($res['datos']['messages'] ?? []);
            foreach ($msgs as $n) {
                $r['leidas']++;
                $cid = $usuarios[(string)($n['user_id'] ?? '')] ?? null;
                if (!$cid || empty($n['topic']) || empty($n['resource'])) continue;
                if (guardar_evento('ml', (int)$cid, null, (string)$n['topic'], (string)$n['resource'], json_encode($n), (string)($n['sent'] ?? $n['_id'] ?? ''))) $r['nuevas']++;
            }
            if (count($msgs) < 100) break;
        }
    }
    return $r;
}

/* ---------- F · Tópicos nuevos ---------- */

/** stock-locations: alguien cambió el stock de un User Product fuera de la app → se revisa y se reenvía. */
function ml_procesar_ubicacion_stock(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    if (!preg_match('#user-products/([A-Za-z0-9]+)#', (string)$e['recurso'], $m)) return 'ignorado';
    $pids = array_map('intval', array_column(filas("SELECT DISTINCT producto_id FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND user_product_id = ? AND producto_id IS NOT NULL",
        [$cuenta_id, $m[1]]), 'producto_id'));
    if (!$pids) return 'ignorado';
    q("UPDATE publicaciones SET revisado = NULL WHERE origen = 'ml' AND cuenta_ml_id = ? AND user_product_id = ?", [$cuenta_id, $m[1]]);
    encolar_stock($pids, true);
    return 'hecho';
}

/** user-products: migración UPtin (un item se cierra y nacen otros): se re-importan las publicaciones de la cuenta. */
function ml_procesar_user_product(array $e): string
{
    ml_cuenta_para_procesar((int)$e['cuenta_ml_id']);
    ml_iniciar_importacion((int)$e['cuenta_ml_id']);   // si ya hay una en curso, no se duplica
    return 'hecho';
}

registrar_procesador('ml', 'questions', 'ml_procesar_pregunta');
foreach (['stock-locations', 'stock_locations'] as $t) registrar_procesador('ml', $t, 'ml_procesar_ubicacion_stock');
foreach (['user-products', 'user_products', 'user-products-families'] as $t) registrar_procesador('ml', $t, 'ml_procesar_user_product');
registrar_procesador('ml', 'invoices', fn(array $e) => 'ignorado');   // opcional: la factura se baja al pedirla
