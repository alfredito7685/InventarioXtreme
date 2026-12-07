<?php
declare(strict_types=1);

/* ---------- Mercado Libre: posventa (Fase C, migración 010) ----------
   Notificaciones claims y claims_actions (el resource trae el prefijo /post-purchase):
     GET /post-purchase/v1/claims/{id}          → reclamos_ml (uno por reclamo, se actualiza en cada aviso)
     GET /post-purchase/v2/claims/{id}/returns  → devoluciones_ml (si el reclamo tiene devolución)
     GET /post-purchase/v1/claims/{id}/charges/return-cost → costo del envío de regreso
   Al llegar la devolución a la bodega se revisa: OK (vuelve al stock: movimiento "devolucion") o con falla
   (merma: devolucion + danado ligados, como una devolución en mal estado). La revisión se avisa a ML con
   POST /post-purchase/v1/returns/{id}/return-review; si ML la rechaza, la decisión local se queda y el error
   se ve en la pantalla. CONFIRMAR los cuerpos con un reclamo real antes de usarlo con clientes. */

const MOTIVOS_FALLA_DEVOLUCION = [
    'producto_danado' => 'Llegó dañado o usado',
    'producto_diferente' => 'Es otro producto',
    'producto_incompleto' => 'Llegó incompleto',
    'sin_producto' => 'La caja llegó vacía',
];
const CARPETA_EVIDENCIAS = 'datos/evidencias';
const EVIDENCIAS_MAX = 6;

/** Id del reclamo en un resource de notificación ("/post-purchase/v1/claims/123", "/claims/123"…). */
function ml_id_reclamo(string $recurso): ?string
{
    return preg_match('#claims/(\d+)#', $recurso, $m) ? $m[1] : null;
}

function ml_procesar_reclamo(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    $cid = ml_id_reclamo((string)$e['recurso']);
    if ($cid === null) return 'ignorado';
    ml_cuenta_para_procesar($cuenta_id);
    $r = ml_api($cuenta_id, 'GET', '/post-purchase/v1/claims/' . $cid);
    if ($r['http'] === 404) return 'ignorado';
    if ($r['http'] !== 200 || !is_array($r['datos'])) throw new RuntimeException('No se pudo leer el reclamo ' . $cid . ' (HTTP ' . $r['http'] . ').');
    guardar_reclamo_ml($cuenta_id, $r['datos']);
    return 'hecho';
}

/** Guarda (o actualiza) un reclamo y, si trae devolución, la devolución. Regresa el id local del reclamo. */
function guardar_reclamo_ml(int $cuenta_id, array $c): int
{
    $claim = (string)$c['id'];
    $recurso = (string)($c['resource'] ?? '');
    $recurso_id = isset($c['resource_id']) ? (string)$c['resource_id'] : null;
    $venta = ml_venta_de_recurso($cuenta_id, $recurso, $recurso_id);
    $acciones = [];
    foreach ((array)($c['players'] ?? []) as $pl) {
        if (in_array((string)($pl['role'] ?? ''), ['respondent', 'seller'], true) || (string)($pl['type'] ?? '') === 'seller') {
            foreach ((array)($pl['available_actions'] ?? []) as $a) $acciones[] = (string)(is_array($a) ? ($a['action'] ?? '') : $a);
        }
    }
    $antes = fila('SELECT id, estado FROM reclamos_ml WHERE cuenta_ml_id = ? AND claim_id = ?', [$cuenta_id, $claim]);
    q('INSERT INTO reclamos_ml (cuenta_ml_id, claim_id, venta_id, recurso, recurso_id, tipo, etapa, estado, motivo, accion_pendiente, creado_ml, actualizado_ml)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE venta_id = COALESCE(VALUES(venta_id), venta_id), tipo = VALUES(tipo), etapa = VALUES(etapa), estado = VALUES(estado),
                               motivo = VALUES(motivo), accion_pendiente = VALUES(accion_pendiente), actualizado_ml = VALUES(actualizado_ml), leido = NOW()',
        [$cuenta_id, $claim, $venta ? (int)$venta['id'] : null, mb_substr($recurso, 0, 40) ?: null, $recurso_id,
         isset($c['type']) ? mb_substr((string)$c['type'], 0, 30) : null, isset($c['stage']) ? mb_substr((string)$c['stage'], 0, 30) : null,
         isset($c['status']) ? mb_substr((string)$c['status'], 0, 30) : null, isset($c['reason_id']) ? mb_substr((string)$c['reason_id'], 0, 60) : null,
         $acciones ? mb_substr(implode(', ', array_unique(array_filter($acciones))), 0, 120) : null,
         ml_fecha_local($c['date_created'] ?? null), ml_fecha_local($c['last_updated'] ?? null)]);
    $id = $antes ? (int)$antes['id'] : (int)db()->lastInsertId();
    if (!$antes && ($c['status'] ?? '') === 'opened') {
        crear_aviso('reclamo_ml', "claim:$cuenta_id:$claim",
            'Nuevo reclamo en Mercado Libre' . ($venta ? " (pedido {$venta['folio']})" : " ($recurso $recurso_id)") . ': ' . texto_motivo_reclamo((string)($c['reason_id'] ?? ''))
            . '. Respóndelo pronto: los reclamos bajan la reputación.', true, $venta ? (int)$venta['id'] : null, $cuenta_id);
    }
    $con_devolucion = in_array('return', array_map('strval', (array)($c['related_entities'] ?? [])), true) || ($c['type'] ?? '') === 'returns';
    if ($con_devolucion) ml_leer_devoluciones($cuenta_id, $claim, $venta);
    return $id;
}

/** Venta local de un reclamo (por orden, carrito o envío). */
function ml_venta_de_recurso(int $cuenta_id, string $recurso, ?string $id): ?array
{
    if ($id === null || $id === '') return null;
    if ($recurso === 'shipment') return fila('SELECT id, folio, estado FROM ventas WHERE cuenta_ml_id = ? AND ml_shipment_id = ?', [$cuenta_id, $id]) ?: null;
    return fila('SELECT v.id, v.folio, v.estado FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id = ?', [$cuenta_id, $id])
        ?: (fila('SELECT id, folio, estado FROM ventas WHERE cuenta_ml_id = ? AND (ml_pack_id = ? OR numero_venta = ?)', [$cuenta_id, $id, $id]) ?: null);
}

/** Lee las devoluciones de un reclamo y las guarda. */
function ml_leer_devoluciones(int $cuenta_id, string $claim, ?array $venta): void
{
    $r = ml_api($cuenta_id, 'GET', '/post-purchase/v2/claims/' . $claim . '/returns');
    if ($r['http'] !== 200 || !is_array($r['datos'])) return;
    $lista = isset($r['datos']['id']) ? [$r['datos']] : (array)($r['datos']['results'] ?? $r['datos']['data'] ?? $r['datos']);
    $costo = null;
    $c = ml_api($cuenta_id, 'GET', '/post-purchase/v1/claims/' . $claim . '/charges/return-cost');
    if ($c['http'] === 200 && is_array($c['datos'])) $costo = isset($c['datos']['amount']) ? (float)$c['datos']['amount'] : (isset($c['datos']['cost']) ? (float)$c['datos']['cost'] : null);
    foreach ($lista as $d) {
        if (!is_array($d) || empty($d['id'])) continue;
        $envio = (array)(($d['shipments'] ?? [])[0] ?? $d['shipment'] ?? []);
        $antes = fila('SELECT id FROM devoluciones_ml WHERE cuenta_ml_id = ? AND return_id = ?', [$cuenta_id, (string)$d['id']]);
        q('INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id, estado, estado_envio, guia, costo) VALUES (?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE venta_id = COALESCE(VALUES(venta_id), venta_id), estado = VALUES(estado), estado_envio = VALUES(estado_envio),
                                   guia = COALESCE(VALUES(guia), guia), costo = COALESCE(VALUES(costo), costo), leido = NOW()',
            [$cuenta_id, (string)$d['id'], $claim, $venta ? (int)$venta['id'] : null, isset($d['status']) ? mb_substr((string)$d['status'], 0, 40) : null,
             isset($envio['status']) ? mb_substr((string)$envio['status'], 0, 40) : null,
             isset($envio['tracking_number']) ? mb_substr((string)$envio['tracking_number'], 0, 80) : null, $costo]);
        if (!$antes) {
            crear_aviso('devolucion_ml', "return:$cuenta_id:{$d['id']}", 'Viene una devolución de Mercado Libre' . ($venta ? " del pedido {$venta['folio']}" : '')
                . '. Cuando llegue, revísala en Pedidos → Reclamos y devoluciones.', false, $venta ? (int)$venta['id'] : null, $cuenta_id);
        }
    }
}

function texto_motivo_reclamo(string $motivo): string
{
    $m = strtoupper($motivo);
    if (str_starts_with($m, 'PDD')) return 'el producto llegó distinto o con defectos';
    if (str_starts_with($m, 'PNR')) return 'el producto no llegó';
    if (str_starts_with($m, 'CS')) return 'cancelación de compra';
    return $motivo !== '' ? "motivo $motivo" : 'sin motivo';
}

/**
 * Revisión de una devolución que llegó a la bodega.
 *   $ok: true = llegó bien (reingreso al stock); false = con falla (merma).
 *   $cantidades: [producto_id => piezas que regresaron] (de las partidas de la venta).
 *   $fotos: lista de $_FILES normalizada (hasta 6 imágenes) como evidencia.
 * Regresa el error de ML (o null si ML aceptó la revisión).
 */
function revisar_devolucion_ml(int $id, bool $ok, array $cantidades, string $motivo_falla, string $nota, array $fotos, array $usuario): ?string
{
    $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
    if (!$d) throw new RuntimeException('Esa devolución no existe.');
    if ($d['revision'] !== 'pendiente') throw new RuntimeException('Esta devolución ya se revisó.');
    if (!$ok && !isset(MOTIVOS_FALLA_DEVOLUCION[$motivo_falla])) throw new RuntimeException('Elige qué falla tiene.');
    $venta = $d['venta_id'] ? fila('SELECT id, folio, estado FROM ventas WHERE id = ?', [(int)$d['venta_id']]) : null;
    $ops = [];
    if ($venta && $venta['estado'] === 'despachada') {
        $partidas = filas('SELECT producto_id, cantidad FROM venta_partidas WHERE venta_id = ? AND producto_id IS NOT NULL', [(int)$venta['id']]);
        foreach ($partidas as $p) {
            $n = min((int)$p['cantidad'], max(0, (int)($cantidades[(int)$p['producto_id']] ?? 0)));
            if ($n <= 0) continue;
            $ref = 'DEVOLUCIÓN ML ' . $d['return_id'];
            $ops[] = ['producto_id' => (int)$p['producto_id'], 'tipo' => 'devolucion', 'cantidad' => $n, 'referencia' => $ref, 'venta_id' => (int)$venta['id'],
                      'nota' => $ok ? 'Revisada OK: vuelve al stock' : 'Revisada con falla'];
            if (!$ok) $ops[] = ['producto_id' => (int)$p['producto_id'], 'tipo' => 'danado', 'cantidad' => $n, 'referencia' => $ref, 'ligar_anterior' => true,
                                'motivo' => mb_strtoupper('DEVOLUCIÓN ML: ' . MOTIVOS_FALLA_DEVOLUCION[$motivo_falla]), 'nota' => 'De una devolución', 'venta_id' => (int)$venta['id']];
        }
    }
    $rutas = guardar_evidencias($fotos, (int)$d['id']);
    $creados = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($ops) $creados = registrar_movimientos($ops, (int)$usuario['id']);
        q("UPDATE devoluciones_ml SET revision = ?, decision = ?, motivo_falla = ?, nota = ?, fotos = ?, revisado_por = ?, revisado = NOW() WHERE id = ? AND revision = 'pendiente'",
            [$ok ? 'ok' : 'falla', $ops ? ($ok ? 'reingreso' : 'merma') : null, $ok ? null : $motivo_falla, mb_substr(trim($nota), 0, 255) ?: null,
             $rutas ? json_encode($rutas) : null, (int)$usuario['id'], $id]);
        bitacora('venta', $usuario['nombre'] . ' revisó la devolución ML ' . $d['return_id'] . ($venta ? ' del pedido ' . $venta['folio'] : '') . ': '
            . ($ok ? 'llegó bien' : 'con falla (' . MOTIVOS_FALLA_DEVOLUCION[$motivo_falla] . ')') . ($ops ? ($ok ? ', vuelve al stock' : ', merma') : ', sin mover inventario'),
            'venta', $venta ? (int)$venta['id'] : null);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        foreach ($rutas as $r) @unlink(BASE_DIR . '/' . $r);
        throw $ex;
    }
    if ($creados) evaluar_alertas_de($creados);
    // Avisar a ML. CONFIRMAR el cuerpo exacto con la documentación de return-review.
    $cuerpo = $ok ? ['status' => 'ok'] : ['status' => 'fail', 'reason_id' => $motivo_falla, 'message' => mb_substr(trim($nota) ?: MOTIVOS_FALLA_DEVOLUCION[$motivo_falla], 0, 350)];
    $r = ml_api((int)$d['cuenta_ml_id'], 'POST', '/post-purchase/v1/returns/' . rawurlencode((string)$d['return_id']) . '/return-review', [$cuerpo]);
    $err = ml_error_de($r);
    q('UPDATE devoluciones_ml SET error_ml = ? WHERE id = ?', [$err, $id]);
    return $err;
}

/** Guarda hasta 6 fotos de evidencia fuera de la carpeta pública. Regresa sus rutas relativas. */
function guardar_evidencias(array $fotos, int $devolucion_id): array
{
    $rutas = [];
    $carpeta = BASE_DIR . '/' . CARPETA_EVIDENCIAS;
    foreach (array_slice($fotos, 0, EVIDENCIAS_MAX) as $f) {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) throw new RuntimeException('Una foto no se recibió bien. Intenta de nuevo.');
        if ((int)$f['size'] > 8 * 1024 * 1024) throw new RuntimeException('Cada foto debe pesar menos de 8 MB.');
        $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'][$tipo] ?? null;
        if ($ext === null) throw new RuntimeException('Las fotos deben ser JPG, PNG, WEBP o HEIC.');
        if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true)) throw new RuntimeException('No se pudo crear la carpeta de evidencias.');
        if (!is_file("$carpeta/.htaccess")) file_put_contents("$carpeta/.htaccess", "Require all denied\n");
        $ruta = CARPETA_EVIDENCIAS . "/dev-$devolucion_id-" . bin2hex(random_bytes(8)) . ".$ext";
        if (!move_uploaded_file($f['tmp_name'], BASE_DIR . '/' . $ruta)) throw new RuntimeException('No se pudo guardar una foto.');
        $rutas[] = $ruta;
    }
    return $rutas;
}

/** $_FILES['fotos'] (múltiple) a una lista de archivos. */
function archivos_subidos(string $campo): array
{
    $f = $_FILES[$campo] ?? null;
    if (!is_array($f) || !is_array($f['name'] ?? null)) return $f ? [$f] : [];
    $out = [];
    foreach (array_keys($f['name']) as $i) $out[] = ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    return $out;
}

/** Reconciliación: reclamos abiertos de cada cuenta (por si se perdió una notificación). Cron cada hora. */
function ml_reconciliar_reclamos(float $segundos = 15.0): array
{
    $r = ['cuentas' => 0, 'reclamos' => 0, 'errores' => 0];
    $limite = microtime(true) + $segundos;
    foreach (filas("SELECT id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND ml_user_id IS NOT NULL") as $c) {
        if (microtime(true) > $limite) break;
        $r['cuentas']++;
        try {
            $res = ml_api_ok((int)$c['id'], 'GET', '/post-purchase/v1/claims/search?' . http_build_query(['status' => 'opened', 'limit' => 50, 'sort' => 'last_updated:desc']));
            foreach ((array)($res['data'] ?? $res['results'] ?? []) as $cl) {
                if (!is_array($cl) || empty($cl['id'])) continue;
                guardar_reclamo_ml((int)$c['id'], $cl);
                $r['reclamos']++;
            }
        } catch (Throwable $ex) {
            $r['errores']++;
        }
    }
    return $r;
}

registrar_procesador('ml', 'claims', 'ml_procesar_reclamo');
registrar_procesador('ml', 'claims_actions', 'ml_procesar_reclamo');
