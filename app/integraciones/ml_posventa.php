<?php
declare(strict_types=1);

/* ---------- Mercado Libre: posventa (Fase C, migraciones 010 y 011) ----------
   Notificaciones claims y claims_actions (el resource trae el prefijo /post-purchase):
     GET /post-purchase/v1/claims/{id}          → reclamos_ml (uno por reclamo, se actualiza en cada aviso)
     GET /post-purchase/v2/claims/{id}/returns  → devoluciones_ml (el id de la respuesta es el return_id)
     GET /post-purchase/v1/returns/{id}/reviews → triage de ML (si related_entities trae "reviews")
     GET /post-purchase/v1/claims/{id}/charges/return-cost → costo del envío de regreso
   Cuando la devolución llega a la bodega hay DOS decisiones separadas (guía "Devoluciones" de ML):
     1. La revisión ante ML (decide el dinero y la reputación): OK, o con falla + un motivo QUE DA ML
        (GET …/returns/reasons?flow=seller_return_failed) + fotos subidas antes (POST …/returns/attachments).
        Se manda con POST /post-purchase/v1/returns/{id}/return-review. Solo si el reclamo trae, para el
        vendedor, la acción return_review_ok o return_review_fail.
     2. La decisión de la bodega: reingreso (movimiento "devolucion") o merma (devolucion + danado ligados).
   Si ML responde error, la revisión queda guardada con su error y se reintenta sin mover otra vez el inventario.
   CONFIRMAR con un reclamo real las rutas y cuerpos marcados abajo antes de usarlo con clientes. */

const CARPETA_EVIDENCIAS = 'datos/evidencias';
const EVIDENCIAS_MAX = 6;
// Motivos de falla de ML que exigen fotos (attachments). El resto pueden ir sin fotos.
const MOTIVOS_ML_CON_FOTOS = ['SRF2', 'SRF4'];
const ML_MENSAJE_REVISION_MAX = 2000;   // CONFIRMAR el largo máximo del mensaje
const ML_FLOW_FALLA = 'seller_return_failed';
// Devolución por atender (alias x): falta el registro de la bodega o falta que ML acepte la revisión.
const SQL_DEVOLUCION_PENDIENTE = '(x.revisado IS NULL OR x.revisado_ml IS NULL)';
const ACCIONES_REVISION_ML = ['ok' => 'return_review_ok', 'falla' => 'return_review_fail'];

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
    $acciones = ml_acciones_vendedor($c);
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
    if (!$antes && $venta && function_exists('copiar_evidencias_venta')) copiar_evidencias_venta((int)$venta['id']);   // prueba para ML
    if (!$antes && ($c['status'] ?? '') === 'opened') {
        crear_aviso('reclamo_ml', "claim:$cuenta_id:$claim",
            'Nuevo reclamo en Mercado Libre' . ($venta ? " (pedido {$venta['folio']})" : " ($recurso $recurso_id)") . ': ' . texto_motivo_reclamo((string)($c['reason_id'] ?? ''))
            . '. Respóndelo pronto: los reclamos bajan la reputación.', true, $venta ? (int)$venta['id'] : null, $cuenta_id);
    }
    $con_devolucion = in_array('return', array_map('strval', (array)($c['related_entities'] ?? [])), true) || ($c['type'] ?? '') === 'returns';
    if ($con_devolucion) ml_leer_devoluciones($cuenta_id, $claim, $venta);
    return $id;
}

/** Acciones que ML espera del vendedor en un reclamo: las del player "type": "seller" (o con rol respondent). */
function ml_acciones_vendedor(array $c): array
{
    $acciones = [];
    foreach ((array)($c['players'] ?? []) as $pl) {
        if (!is_array($pl)) continue;
        if (in_array((string)($pl['role'] ?? ''), ['respondent', 'seller'], true) || (string)($pl['type'] ?? '') === 'seller') {
            foreach ((array)($pl['available_actions'] ?? []) as $a) $acciones[] = (string)(is_array($a) ? ($a['action'] ?? '') : $a);
        }
    }
    return array_values(array_unique(array_filter($acciones)));
}

/**
 * ¿Qué revisión permite ML hoy en este reclamo? Lee el reclamo en vivo.
 * Regresa las claves de ACCIONES_REVISION_ML disponibles (['ok', 'falla']) o null si no se pudo leer.
 */
function ml_revisiones_permitidas(int $cuenta_id, string $claim): ?array
{
    $r = ml_api($cuenta_id, 'GET', '/post-purchase/v1/claims/' . rawurlencode($claim));
    if ($r['http'] !== 200 || !is_array($r['datos'])) return null;
    $acc = ml_acciones_vendedor($r['datos']);
    return array_keys(array_filter(ACCIONES_REVISION_ML, fn($a) => in_array($a, $acc, true)));
}

/** Venta local de un reclamo (por orden, carrito o envío). */
function ml_venta_de_recurso(int $cuenta_id, string $recurso, ?string $id): ?array
{
    if ($id === null || $id === '') return null;
    if ($recurso === 'shipment') return fila('SELECT id, folio, estado FROM ventas WHERE cuenta_ml_id = ? AND ml_shipment_id = ?', [$cuenta_id, $id]) ?: null;
    return fila('SELECT v.id, v.folio, v.estado FROM venta_ordenes_ml o JOIN ventas v ON v.id = o.venta_id WHERE o.cuenta_ml_id = ? AND o.ml_order_id = ?', [$cuenta_id, $id])
        ?: (fila('SELECT id, folio, estado FROM ventas WHERE cuenta_ml_id = ? AND (ml_pack_id = ? OR numero_venta = ?)', [$cuenta_id, $id, $id]) ?: null);
}

/** Lee las devoluciones de un reclamo y las guarda (con subtipo, dinero, entidades, órdenes y el triage de ML). */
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
        $envios = isset($d['shipments']) ? (array)$d['shipments'] : (isset($d['shipment']) ? [(array)$d['shipment']] : []);
        $envio = (array)($envios[0] ?? []);
        $entidades = array_values(array_filter(array_map(fn($x) => is_array($x) ? (string)($x['type'] ?? $x['entity'] ?? '') : (string)$x, (array)($d['related_entities'] ?? []))));
        // CONFIRMAR: las órdenes de la devolución vienen en orders[] (order_id); si no, se usan las de la venta.
        $ordenes = array_values(array_unique(array_filter(array_map(fn($o) => is_array($o) ? (string)($o['order_id'] ?? $o['id'] ?? '') : (string)$o, (array)($d['orders'] ?? [])))));
        $triage = in_array('reviews', $entidades, true) ? ml_leer_triage($cuenta_id, (string)$d['id']) : null;
        $antes = fila('SELECT id FROM devoluciones_ml WHERE cuenta_ml_id = ? AND return_id = ?', [$cuenta_id, (string)$d['id']]);
        $txt = fn($v, int $n) => $v !== null && $v !== '' && !is_array($v) ? mb_substr((string)$v, 0, $n) : null;
        q('INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id, estado, estado_envio, subtipo, estado_dinero, entidades, ordenes_ml, triage, guia, costo)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE venta_id = COALESCE(VALUES(venta_id), venta_id), estado = VALUES(estado), estado_envio = VALUES(estado_envio),
                                   subtipo = COALESCE(VALUES(subtipo), subtipo), estado_dinero = COALESCE(VALUES(estado_dinero), estado_dinero),
                                   entidades = VALUES(entidades), ordenes_ml = COALESCE(VALUES(ordenes_ml), ordenes_ml), triage = COALESCE(VALUES(triage), triage),
                                   guia = COALESCE(VALUES(guia), guia), costo = COALESCE(VALUES(costo), costo), leido = NOW()',
            [$cuenta_id, (string)$d['id'], $claim, $venta ? (int)$venta['id'] : null, $txt($d['status'] ?? null, 40),
             $txt($envio['status'] ?? null, 40), $txt($d['subtype'] ?? null, 30), $txt($d['status_money'] ?? null, 30),
             $entidades ? mb_substr(implode(',', $entidades), 0, 120) : null, $ordenes ? mb_substr(implode(',', $ordenes), 0, 255) : null,
             $triage ? json_encode($triage, JSON_UNESCAPED_UNICODE) : null, $txt($envio['tracking_number'] ?? null, 80), $costo]);
        if (!$antes) {
            crear_aviso('devolucion_ml', "return:$cuenta_id:{$d['id']}", 'Viene una devolución de Mercado Libre' . ($venta ? " del pedido {$venta['folio']}" : '')
                . '. Cuando llegue, revísala en Pedidos → Reclamos y devoluciones.', false, $venta ? (int)$venta['id'] : null, $cuenta_id);
        }
    }
}

/** Resultado de la revisión (triage) de ML: product_condition, benefited y seller_status. CONFIRMAR la forma exacta. */
function ml_leer_triage(int $cuenta_id, string $return_id): ?array
{
    $r = ml_api($cuenta_id, 'GET', '/post-purchase/v1/returns/' . rawurlencode($return_id) . '/reviews');
    if ($r['http'] !== 200 || !is_array($r['datos'])) return null;
    $out = [];
    foreach (['product_condition', 'benefited', 'seller_status'] as $k) {
        $v = ml_buscar_clave($r['datos'], $k);
        if ($v !== null) $out[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
    }
    return $out ?: null;
}

/** Primer valor (no arreglo) con esa clave, a cualquier profundidad. */
function ml_buscar_clave(array $a, string $clave)
{
    if (array_key_exists($clave, $a) && !is_array($a[$clave])) return $a[$clave];
    foreach ($a as $v) {
        if (is_array($v) && ($r = ml_buscar_clave($v, $clave)) !== null) return $r;
    }
    return null;
}

const TEXTOS_TRIAGE = [
    'product_condition' => 'Cómo dice ML que llegó', 'benefited' => 'A favor de', 'seller_status' => 'Estado para el vendedor',
];

/**
 * Motivos de "llegó con falla" que da ML para este reclamo, ordenados por position:
 * [['id', 'name' (SRF2…), 'detail' (texto), 'position', 'apply' (package|order)], …]. Caché de un día en devoluciones_ml.
 */
function ml_motivos_falla(array $d, bool $forzar = false): array
{
    $cache = json_decode((string)($d['motivos_ml'] ?? ''), true);
    $fresco = $d['motivos_leidos'] && strtotime((string)$d['motivos_leidos']) > time() - 86400;
    if (!$forzar && is_array($cache) && $cache && $fresco) return $cache;
    // CONFIRMAR la ruta exacta; el único flow válido es seller_return_failed.
    $r = ml_api((int)$d['cuenta_ml_id'], 'GET', '/post-purchase/v1/returns/reasons?' . http_build_query(['flow' => ML_FLOW_FALLA, 'claim_id' => (string)$d['claim_id']]));
    if ($r['http'] !== 200 || !is_array($r['datos'])) return is_array($cache) ? $cache : [];
    $lista = array_is_list_compat($r['datos']) ? $r['datos'] : (array)($r['datos']['results'] ?? $r['datos']['data'] ?? $r['datos']['reasons'] ?? []);
    $motivos = [];
    foreach ($lista as $m) {
        if (!is_array($m) || !isset($m['id'])) continue;
        $apply = (string)($m['apply'] ?? ($m['filters']['apply'] ?? 'package'));
        $motivos[] = ['id' => (string)$m['id'], 'name' => mb_substr((string)($m['name'] ?? ''), 0, 40),
                      'detail' => mb_substr((string)($m['detail'] ?? $m['name'] ?? $m['id']), 0, 255),
                      'position' => (int)($m['position'] ?? 999), 'apply' => $apply === 'order' ? 'order' : 'package'];
    }
    usort($motivos, fn($a, $b) => $a['position'] <=> $b['position']);
    q('UPDATE devoluciones_ml SET motivos_ml = ?, motivos_leidos = NOW() WHERE id = ?', [json_encode($motivos, JSON_UNESCAPED_UNICODE), (int)$d['id']]);
    return $motivos;
}

/** array_is_list() de PHP 8.1, para PHP 8.0. */
function array_is_list_compat(array $a): bool
{
    return $a === [] || array_keys($a) === range(0, count($a) - 1);
}

function motivo_pide_fotos(array $motivo): bool
{
    return in_array(strtoupper($motivo['name'] ?? ''), MOTIVOS_ML_CON_FOTOS, true);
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
 * Revisión completa desde la ficha (Pedidos → Reclamos y devoluciones → una devolución).
 *   $datos: resultado ('ok' | 'falla' | '' = no mandar a ML todavía), motivo_ml (id de ML), mensaje,
 *           inventario ('reingreso' | 'merma' | 'nada' | '' = no registrar todavía), cantidades [producto_id => piezas],
 *           nota, evidencias (ids de evidencias de Telegram elegidas para mandar a ML).
 *   $fotos: lista de $_FILES normalizada (hasta 6 imágenes).
 * Primero valida lo de ML (motivo y fotos), luego guarda las fotos, registra la bodega y manda la revisión.
 * Regresa el error de ML (o null si ML la aceptó o no se mandó nada).
 */
function revisar_devolucion_ml(int $id, array $datos, array $fotos, array $usuario): ?string
{
    $d = devolucion_ml($id);
    $resultado = (string)($datos['resultado'] ?? '');
    $inventario = (string)($datos['inventario'] ?? '');
    $evidencias = array_values(array_unique(array_filter(array_map('intval', (array)($datos['evidencias'] ?? [])))));
    $manda_ml = $resultado !== '' && !$d['revisado_ml'];
    $registra = $inventario !== '' && !$d['revisado'];
    if (!$manda_ml && !$registra) throw new RuntimeException($d['revisado'] && $d['revisado_ml'] ? 'Esta devolución ya se revisó.' : 'Elige qué hacer con la devolución.');
    $nuevas = array_filter($fotos, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);
    if ($manda_ml) {
        $ya = count(json_decode((string)$d['fotos'], true) ?: []);
        validar_revision_ml($d, $resultado, (string)($datos['motivo_ml'] ?? ''), $ya + count($nuevas) + count($evidencias));
    }
    $rutas = guardar_evidencias($nuevas, (int)$d['id']);
    if ($rutas) q('UPDATE devoluciones_ml SET fotos = ? WHERE id = ?', [json_encode(array_merge(json_decode((string)$d['fotos'], true) ?: [], $rutas)), $id]);
    try {
        if ($registra) registrar_bodega_devolucion($id, $inventario, (array)($datos['cantidades'] ?? []), (string)($datos['nota'] ?? ''), $usuario);
    } catch (Throwable $ex) {
        if ($rutas) {
            foreach ($rutas as $r) @unlink(BASE_DIR . '/' . $r);
            q('UPDATE devoluciones_ml SET fotos = ? WHERE id = ?', [$d['fotos'], $id]);
        }
        throw $ex;
    }
    if (!$manda_ml) return null;
    $d = devolucion_ml($id);
    $adjuntos = array_map(fn($r) => ['tipo' => 'foto', 'ruta' => $r], json_decode((string)$d['fotos'], true) ?: []);
    foreach ($evidencias as $e) $adjuntos[] = ['tipo' => 'tg', 'id' => $e];
    return revision_ml_devolucion($id, $resultado, (string)($datos['motivo_ml'] ?? ''), (string)($datos['mensaje'] ?? ''), $adjuntos, $usuario);
}

function devolucion_ml(int $id): array
{
    $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
    if (!$d) throw new RuntimeException('Esa devolución no existe.');
    return $d;
}

/** Valida la revisión ante ML antes de mover nada. Regresa el motivo elegido (o null si es OK). */
function validar_revision_ml(array $d, string $resultado, string $motivo_id, int $fotos): ?array
{
    if (!isset(ACCIONES_REVISION_ML[$resultado])) throw new RuntimeException('Elige si llegó bien o con falla.');
    if ($resultado === 'ok') return null;
    $motivo = null;
    foreach (ml_motivos_falla($d) as $m) if ($m['id'] === $motivo_id) $motivo = $m;
    if (!$motivo) throw new RuntimeException('Elige el motivo de la falla de la lista de Mercado Libre.');
    if (motivo_pide_fotos($motivo) && $fotos === 0) {
        throw new RuntimeException('El motivo "' . $motivo['detail'] . '" (' . $motivo['name'] . ') pide fotos: sube al menos una o elige las de Telegram.');
    }
    return $motivo;
}

/**
 * Registro de la bodega (una sola vez): reingreso (vuelve al stock), merma (entra y sale como dañada) o nada.
 * Solo mueve inventario si el pedido salió (despachada). Regresa cuántos movimientos creó.
 */
function registrar_bodega_devolucion(int $id, string $decision, array $cantidades, string $nota, array $usuario): int
{
    if (!in_array($decision, ['reingreso', 'merma', 'nada'], true)) throw new RuntimeException('Elige si vuelve al stock o es merma.');
    $d = devolucion_ml($id);
    if ($d['revisado']) throw new RuntimeException('La bodega ya registró esta devolución.');
    $venta = $d['venta_id'] ? fila('SELECT id, folio, estado FROM ventas WHERE id = ?', [(int)$d['venta_id']]) : null;
    $nota = mb_substr(trim($nota), 0, 255);
    $ops = [];
    if ($decision !== 'nada' && $venta && $venta['estado'] === 'despachada') {
        $partidas = filas('SELECT producto_id, cantidad FROM venta_partidas WHERE venta_id = ? AND producto_id IS NOT NULL', [(int)$venta['id']]);
        foreach ($partidas as $p) {
            $n = min((int)$p['cantidad'], max(0, (int)($cantidades[(int)$p['producto_id']] ?? 0)));
            if ($n <= 0) continue;
            $ref = 'DEVOLUCIÓN ML ' . $d['return_id'];
            $ops[] = ['producto_id' => (int)$p['producto_id'], 'tipo' => 'devolucion', 'cantidad' => $n, 'referencia' => $ref, 'venta_id' => (int)$venta['id'],
                      'nota' => $decision === 'reingreso' ? 'Revisada: vuelve al stock' : 'Revisada: merma'];
            if ($decision === 'merma') $ops[] = ['producto_id' => (int)$p['producto_id'], 'tipo' => 'danado', 'cantidad' => $n, 'referencia' => $ref, 'ligar_anterior' => true,
                                'motivo' => mb_strtoupper('DEVOLUCIÓN ML: ' . ($nota !== '' ? $nota : 'LLEGÓ CON FALLA')), 'nota' => 'De una devolución', 'venta_id' => (int)$venta['id']];
        }
    }
    $creados = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $hecho = q('UPDATE devoluciones_ml SET decision = ?, nota = ?, revisado_por = ?, revisado = NOW() WHERE id = ? AND revisado IS NULL',
            [$ops ? $decision : null, $nota ?: null, (int)$usuario['id'], $id])->rowCount();
        if (!$hecho) throw new RuntimeException('La bodega ya registró esta devolución.');
        if ($ops) $creados = registrar_movimientos($ops, (int)$usuario['id']);
        bitacora('venta', $usuario['nombre'] . ' registró en bodega la devolución ML ' . $d['return_id'] . ($venta ? ' del pedido ' . $venta['folio'] : '') . ': '
            . ($ops ? ($decision === 'reingreso' ? 'vuelve al stock' : 'merma') : 'sin mover inventario'), 'venta', $venta ? (int)$venta['id'] : null);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    if ($creados) evaluar_alertas_de($creados);
    return count($creados);
}

/**
 * Guarda la revisión ante ML (OK o falla + motivo de ML + mensaje + fotos) y la manda.
 *   $adjuntos: [['tipo' => 'foto', 'ruta' => 'datos/evidencias/…'] | ['tipo' => 'tg', 'id' => evidencia_id], …]
 * Regresa el error de ML o null si la aceptó.
 */
function revision_ml_devolucion(int $id, string $resultado, string $motivo_id, string $mensaje, array $adjuntos, array $usuario): ?string
{
    $d = devolucion_ml($id);
    if ($d['revisado_ml']) throw new RuntimeException('Mercado Libre ya tiene la revisión de esta devolución.');
    $motivo = validar_revision_ml($d, $resultado, $motivo_id, count($adjuntos));
    q('UPDATE devoluciones_ml SET revision = ?, motivo_ml_id = ?, motivo_ml_nombre = ?, motivo_ml_detalle = ?, mensaje_ml = ?, adjuntos = ?,
                                 attachments_ml = NULL, ordenes_revisadas = NULL, revision_ml_por = ?, error_ml = NULL WHERE id = ? AND revisado_ml IS NULL',
        [$resultado, $motivo['id'] ?? null, $motivo['name'] ?? null, $motivo['detail'] ?? null,
         mb_substr(trim($mensaje), 0, ML_MENSAJE_REVISION_MAX) ?: null, $adjuntos ? json_encode(array_values($adjuntos)) : null, (int)$usuario['id'], $id]);
    return enviar_revision_ml($id);
}

/**
 * Manda (o vuelve a mandar) a ML la revisión guardada. No toca el inventario.
 * OK: POST return-review sin cuerpo. Falla: sube las fotos (si no se subieron ya) y manda
 * {reason, message, attachments}; si el motivo es por orden (apply: order), una llamada por orden con order_id.
 */
function enviar_revision_ml(int $id): ?string
{
    $d = devolucion_ml($id);
    if ($d['revisado_ml']) return null;
    if ($d['revision'] === 'pendiente') throw new RuntimeException('Primero elige si llegó bien o con falla.');
    $cuenta = (int)$d['cuenta_ml_id'];
    $ruta = '/post-purchase/v1/returns/' . rawurlencode((string)$d['return_id']) . '/return-review';
    $err = null;
    $permitidas = ml_revisiones_permitidas($cuenta, (string)$d['claim_id']);
    if ($permitidas !== null && !in_array($d['revision'], $permitidas, true)) {
        $err = 'Mercado Libre no permite revisar esta devolución todavía.';
    } elseif ($d['revision'] === 'ok') {
        // CONFIRMAR si ML espera sin cuerpo o {}: primero sin cuerpo.
        $err = ml_error_de(ml_api($cuenta, 'POST', $ruta));
    } else {
        try {
            $archivos = json_decode((string)$d['attachments_ml'], true) ?: [];
            if (!$archivos) {
                foreach (json_decode((string)$d['adjuntos'], true) ?: [] as $a) {
                    [$nombre, $tipo, $bytes] = contenido_adjunto($a);
                    $archivos[] = ml_subir_adjunto($cuenta, (string)$d['claim_id'], $nombre, $tipo, $bytes);
                }
                if ($archivos) q('UPDATE devoluciones_ml SET attachments_ml = ? WHERE id = ?', [json_encode($archivos), $id]);
            }
            $cuerpo = ['reason' => (string)$d['motivo_ml_id'], 'message' => (string)($d['mensaje_ml'] ?? '')];
            if ($archivos) $cuerpo['attachments'] = array_values($archivos);
            $motivo = null;
            foreach (ml_motivos_falla($d) as $m) if ($m['id'] === (string)$d['motivo_ml_id']) $motivo = $m;
            if (($motivo['apply'] ?? 'package') === 'order') {
                $hechas = array_filter(explode(',', (string)$d['ordenes_revisadas']));
                foreach (ordenes_de_devolucion($d) as $orden) {
                    if (in_array($orden, $hechas, true)) continue;
                    $err = ml_error_de(ml_api($cuenta, 'POST', $ruta, $cuerpo + ['order_id' => (int)$orden]));
                    if ($err) break;
                    $hechas[] = $orden;
                    q('UPDATE devoluciones_ml SET ordenes_revisadas = ? WHERE id = ?', [mb_substr(implode(',', $hechas), 0, 255), $id]);
                }
            } else {
                $err = ml_error_de(ml_api($cuenta, 'POST', $ruta, $cuerpo));
            }
        } catch (Throwable $ex) {
            $err = mb_substr($ex->getMessage(), 0, 500);
        }
    }
    if ($err) {
        q('UPDATE devoluciones_ml SET error_ml = ? WHERE id = ?', [mb_substr($err, 0, 500), $id]);
        return $err;
    }
    q('UPDATE devoluciones_ml SET revisado_ml = NOW(), error_ml = NULL WHERE id = ?', [$id]);
    bitacora('venta', 'Se mandó a Mercado Libre la revisión de la devolución ' . $d['return_id'] . ': '
        . ($d['revision'] === 'ok' ? 'llegó bien' : 'con falla (' . ($d['motivo_ml_nombre'] ?: $d['motivo_ml_id']) . ')'), 'venta', $d['venta_id'] ? (int)$d['venta_id'] : null);
    return null;
}

/** Órdenes de ML de la devolución: las que trajo la devolución o, si no, las de la venta. */
function ordenes_de_devolucion(array $d): array
{
    $o = array_values(array_filter(explode(',', (string)$d['ordenes_ml'])));
    if (!$o && $d['venta_id']) $o = array_map('strval', array_column(filas('SELECT ml_order_id FROM venta_ordenes_ml WHERE venta_id = ? ORDER BY ml_order_id', [(int)$d['venta_id']]), 'ml_order_id'));
    return $o;
}

/** [nombre, tipo MIME, bytes] de una foto para mandar a ML. */
function contenido_adjunto(array $a): array
{
    if (($a['tipo'] ?? '') === 'tg') {
        if (!function_exists('evidencia_local')) throw new RuntimeException('No se pudo leer la foto de Telegram.');
        $ruta = evidencia_local((int)$a['id']);
    } else {
        $ruta = (string)($a['ruta'] ?? '');
    }
    if (!str_starts_with($ruta, CARPETA_EVIDENCIAS . '/') || str_contains($ruta, '..') || !is_file(BASE_DIR . '/' . $ruta)) {
        throw new RuntimeException('Falta una de las fotos de evidencia en el servidor.');
    }
    $tipo = (new finfo(FILEINFO_MIME_TYPE))->file(BASE_DIR . '/' . $ruta) ?: 'image/jpeg';
    return [basename($ruta), $tipo, (string)file_get_contents(BASE_DIR . '/' . $ruta)];
}

/** Sube una foto a ML (form-data, campo "file") y regresa el file_name que se manda en attachments. */
function ml_subir_adjunto(int $cuenta_id, string $claim, string $nombre, string $tipo, string $bytes): string
{
    $limite = 'inv' . bin2hex(random_bytes(12));
    $nombre = preg_replace('/[^A-Za-z0-9._-]/', '-', $nombre);
    $cuerpo = "--$limite\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$nombre\"\r\nContent-Type: $tipo\r\n\r\n$bytes\r\n--$limite--\r\n";
    // CONFIRMAR el prefijo exacto de la ruta.
    $r = ml_api($cuenta_id, 'POST', '/post-purchase/v1/claims/' . rawurlencode($claim) . '/returns/attachments', $cuerpo,
        ['Content-Type: multipart/form-data; boundary=' . $limite]);
    $archivo = is_array($r['datos']) ? (string)($r['datos']['file_name'] ?? $r['datos']['filename'] ?? '') : '';
    if ($r['http'] < 200 || $r['http'] >= 300 || $archivo === '') throw new RuntimeException('No se pudo subir una foto a Mercado Libre: ' . (ml_error_de($r) ?? 'no regresó file_name'));
    return $archivo;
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
