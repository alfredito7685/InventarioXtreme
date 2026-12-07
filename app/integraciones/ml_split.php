<?php
declare(strict_types=1);

/* ---------- Mercado Libre: división de paquetes (split de envíos, migración 012) ----------
   Guía "Envíos" → "Crear paquetes de envío adicionales (Split de envíos)": al dividir un envío en dos cajas
   (POST /shipments/{id}/split), ML deja el pack original "cancelled" / status_detail "splitted", sus órdenes
   "cancelled" con cancel_detail.code "pack_splitted" y el envío original "cancelled" / substatus "pack_splitted".
   Crea envíos nuevos con las órdenes separadas; el envío nuevo trae sibling_id (el envío de antes).
   No aplica para Flex ni Full.

   Aquí eso NO es una cancelación: la venta queda "en división" (ventas.ml_split_desde) sin liberar lo
   apartado, y al llegar los envíos nuevos se le ligan (ventas_envios_ml): una venta, varias guías.
   Se reconoce un envío nuevo del split de dos formas (CONFIRMAR cuál usa ML con un split real):
     a) la orden conserva su order_id y cambia de pack/envío → la venta se encuentra por order_id;
     b) llegan órdenes nuevas cuyo envío trae sibling_id = el envío viejo → la venta se encuentra por ese envío. */

const ML_ENVIO_SALIDO = ['shipped', 'delivered'];

/** Código de cancelación de una orden (cancel_detail.code), o ''. */
function ml_codigo_cancelacion(array $o): string
{
    $cd = $o['cancel_detail'] ?? null;
    return is_array($cd) ? (string)($cd['code'] ?? '') : '';
}

/**
 * ¿Es la huella de un split? Cualquiera de las tres: una orden cancelada con pack_splitted, el pack con
 * status_detail "splitted" o el envío con substatus "pack_splitted". (status_detail puede venir como texto o
 * como objeto con code: CONFIRMAR.)
 */
function ml_es_split(array $canceladas, array $pack = [], array $envio = []): bool
{
    foreach ($canceladas as $o) if (ml_codigo_cancelacion($o) === 'pack_splitted') return true;
    $det = $pack['status_detail'] ?? null;
    if ((is_array($det) ? (string)($det['code'] ?? '') : (string)$det) === 'splitted') return true;
    return (string)($envio['substatus'] ?? ($envio['sub_status'] ?? '')) === 'pack_splitted';
}

/** Envío del que salió este (sibling_id). Se lee con tolerancia: CONFIRMAR el nombre y la forma exactos. */
function ml_sibling_de(array $envio): ?string
{
    foreach ([$envio['sibling_id'] ?? null, $envio['sibling']['id'] ?? null, $envio['siblings'][0]['id'] ?? null, $envio['siblings'][0] ?? null] as $x) {
        if (is_scalar($x) && preg_match('/^\d+$/', (string)$x)) return (string)$x;
    }
    return null;
}

/** Envíos ML de una venta con más de uno (los cancelados también, para el historial). */
function envios_ml_de_venta(int $venta_id): array
{
    return filas('SELECT * FROM ventas_envios_ml WHERE venta_id = ? ORDER BY estado = \'cancelled\', creado, ml_shipment_id', [$venta_id]);
}

/** Cuántos envíos vigentes (no cancelados) tiene cada venta [venta_id => n], solo las que tienen registro. */
function conteo_envios_ml(array $venta_ids): array
{
    $ids = array_values(array_filter(array_map('intval', $venta_ids)));
    if (!$ids) return [];
    $out = [];
    foreach (filas("SELECT venta_id, SUM(COALESCE(estado, '') <> 'cancelled') n FROM ventas_envios_ml WHERE venta_id IN (" . implode(',', $ids) . ') GROUP BY venta_id') as $r) {
        $out[(int)$r['venta_id']] = (int)$r['n'];
    }
    return $out;
}

/** La venta de este envío: por su registro de envíos, por el envío principal o (split) por el envío del que salió. */
function venta_de_envio_ml(int $cuenta_id, string $shipment_id, array $envio = []): ?array
{
    $v = fila('SELECT v.* FROM ventas_envios_ml e JOIN ventas v ON v.id = e.venta_id WHERE e.cuenta_ml_id = ? AND e.ml_shipment_id = ?', [$cuenta_id, $shipment_id])
        ?: fila('SELECT * FROM ventas WHERE cuenta_ml_id = ? AND ml_shipment_id = ? ORDER BY id LIMIT 1', [$cuenta_id, $shipment_id]);
    if ($v) return $v;
    $sib = ml_sibling_de($envio);
    return $sib !== null && $sib !== $shipment_id ? venta_de_envio_ml($cuenta_id, $sib) : null;
}

/**
 * ¿Este envío (de una orden pagada) es uno de los nuevos de un split? Regresa la venta a la que pertenece o null.
 * $existente: la venta encontrada por order_id / pack (caso a), si la hay.
 */
function ml_venta_de_split(int $cuenta_id, ?array $existente, string $shipment_id, array $envio): ?array
{
    if ($existente && !$existente['es_full']) {
        // Ya está dividida (tiene envíos registrados) o en división: el envío nuevo es de ella.
        if (valor('SELECT 1 FROM ventas_envios_ml WHERE venta_id = ? LIMIT 1', [(int)$existente['id']])) return $existente;
        $actual = (string)($existente['ml_shipment_id'] ?? '');
        if ($actual !== '' && $actual !== $shipment_id) {
            if ($existente['ml_split_desde'] || ml_sibling_de($envio) === $actual) return $existente;
            // Caso a sin aviso previo: se confirma leyendo el envío viejo.
            if (ml_es_split([], [], ml_envio($cuenta_id, $actual))) return $existente;
        }
    }
    $sib = ml_sibling_de($envio);
    if ($sib === null || $sib === $shipment_id) return null;
    $v = venta_de_envio_ml($cuenta_id, $sib);
    return $v && !$v['es_full'] ? $v : null;
}

/** Marca la venta "en división" (una sola vez): no se cancela ni se libera lo apartado. Regresa true si la marcó ahora. */
function ml_marcar_division(array $v, string $numero): bool
{
    if (in_array($v['estado'], ['cancelada', 'despachada'], true) || $v['es_full']) return false;
    $sys = usuario_integraciones();
    if ($v['ml_shipment_id']) {
        q("INSERT IGNORE INTO ventas_envios_ml (venta_id, cuenta_ml_id, ml_shipment_id, ml_pack_id, estado, subestado) VALUES (?,?,?,?,'cancelled','pack_splitted')",
            [(int)$v['id'], (int)$v['cuenta_ml_id'], (string)$v['ml_shipment_id'], $v['ml_pack_id']]);
        q("UPDATE ventas_envios_ml SET estado = 'cancelled', subestado = 'pack_splitted' WHERE venta_id = ? AND ml_shipment_id = ?", [(int)$v['id'], (string)$v['ml_shipment_id']]);
    }
    // Si los envíos nuevos llegaron antes que la cancelación del viejo, ya no queda en división.
    if (ml_envios_vigentes((int)$v['id']) >= 2) return false;
    $n = q('UPDATE ventas SET ml_split_desde = NOW() WHERE id = ? AND ml_split_desde IS NULL', [(int)$v['id']])->rowCount();
    if ($n) {
        bitacora('venta_cambio', "Mercado Libre dividió el paquete en dos envíos (venta {$v['folio']}, ML $numero). La venta sigue activa: no se libera lo apartado.", 'venta', (int)$v['id'], $sys['id']);
    }
    return $n > 0;
}

function ml_envios_vigentes(int $venta_id): int
{
    return (int)valor("SELECT COUNT(*) FROM ventas_envios_ml WHERE venta_id = ? AND COALESCE(estado, '') <> 'cancelled'", [$venta_id]);
}

/**
 * Liga a la venta un envío nuevo del split (y sus órdenes). Los renglones y lo apartado no cambian: son las
 * mismas piezas. Se puede llamar varias veces con el mismo envío (actualiza su estado).
 */
function ml_ligar_envio_split(array $v, int $cuenta_id, string $shipment_id, ?string $pack, array $envio, array $ordenes = []): void
{
    $venta_id = (int)$v['id'];
    if ($v['ml_shipment_id'] && (string)$v['ml_shipment_id'] !== $shipment_id && !valor('SELECT 1 FROM ventas_envios_ml WHERE venta_id = ? LIMIT 1', [$venta_id])) {
        // El envío original queda en el historial como dividido.
        q("INSERT IGNORE INTO ventas_envios_ml (venta_id, cuenta_ml_id, ml_shipment_id, ml_pack_id, estado, subestado) VALUES (?,?,?,?,'cancelled','pack_splitted')",
            [$venta_id, $cuenta_id, (string)$v['ml_shipment_id'], $v['ml_pack_id']]);
    }
    $est = ml_estado_envio_de($envio);
    $limite = !$v['es_full'] && !in_array((string)($envio['status'] ?? ''), ML_ENVIO_SALIDO, true) ? ml_fecha_limite($cuenta_id, $shipment_id, $envio) : null;
    $guia = isset($envio['tracking_number']) && $envio['tracking_number'] !== '' ? mb_substr((string)$envio['tracking_number'], 0, 80) : null;
    $nuevo = q('INSERT IGNORE INTO ventas_envios_ml (venta_id, cuenta_ml_id, ml_shipment_id, ml_pack_id, sibling_id, estado, subestado, guia, fecha_limite_despacho) VALUES (?,?,?,?,?,?,?,?,?)',
        [$venta_id, $cuenta_id, $shipment_id, $pack, ml_sibling_de($envio), $est['ml_envio_estado'], $est['ml_envio_subestado'], $guia, $limite])->rowCount() > 0;
    if (!$nuevo) {
        q('UPDATE ventas_envios_ml SET estado = COALESCE(?, estado), subestado = COALESCE(?, subestado), guia = COALESCE(?, guia), fecha_limite_despacho = COALESCE(?, fecha_limite_despacho),
                  ml_pack_id = COALESCE(ml_pack_id, ?), sibling_id = COALESCE(sibling_id, ?) WHERE venta_id = ? AND ml_shipment_id = ?',
            [$est['ml_envio_estado'], $est['ml_envio_subestado'], $guia, $limite, $pack, ml_sibling_de($envio), $venta_id, $shipment_id]);
    }
    foreach ($ordenes as $o) q('INSERT IGNORE INTO venta_ordenes_ml (venta_id, cuenta_ml_id, ml_order_id) VALUES (?,?,?)', [$venta_id, $cuenta_id, (string)$o]);
    if ($nuevo) {
        bitacora('venta_cambio', "Se ligó a la venta {$v['folio']} el envío $shipment_id de Mercado Libre (paquete dividido)", 'venta', $venta_id, usuario_integraciones()['id']);
    }
    ml_recalcular_envios($venta_id);
}

/**
 * Pone en la venta el resumen de sus envíos: el envío principal (el primero vigente), el estado (ready_to_ship
 * si alguno sigue por salir), la hora de despacho (la más próxima) y si ya salió de "en división" (2 o más vigentes).
 */
function ml_recalcular_envios(int $venta_id): void
{
    $vig = array_values(array_filter(envios_ml_de_venta($venta_id), fn($e) => ($e['estado'] ?? '') !== 'cancelled'));
    if (!$vig) return;
    $por_salir = array_values(array_filter($vig, fn($e) => !in_array((string)$e['estado'], ML_ENVIO_SALIDO, true)));
    $ref = $por_salir[0] ?? $vig[0];
    $sin_imprimir = array_filter($por_salir, fn($e) => $e['estado'] === 'ready_to_ship' && $e['subestado'] !== 'printed' && !$e['guia_impresa']);
    $limites = array_filter(array_column($por_salir, 'fecha_limite_despacho'));
    q('UPDATE ventas SET ml_shipment_id = ?, ml_envio_estado = ?, ml_envio_subestado = ?, fecha_limite_despacho = COALESCE(?, fecha_limite_despacho),
                         ml_split_desde = IF(? >= 2, NULL, ml_split_desde) WHERE id = ?',
        [(string)$ref['ml_shipment_id'], $ref['estado'], $sin_imprimir ? 'ready_to_print' : $ref['subestado'], $limites ? min($limites) : null, count($vig), $venta_id]);
}

/** ¿Ya salieron todos los envíos vigentes de la venta? (Solo para ventas con envíos registrados.) */
function ml_todos_los_envios_salieron(int $venta_id): bool
{
    $vig = array_filter(envios_ml_de_venta($venta_id), fn($e) => ($e['estado'] ?? '') !== 'cancelled');
    return $vig && !array_filter($vig, fn($e) => !in_array((string)$e['estado'], ML_ENVIO_SALIDO, true));
}

/**
 * Ventas que siguen "en división" después de 24 horas sin sus envíos nuevos: aviso para revisarlas a mano
 * (nunca se cancelan solas). Lo llama el cron de reconciliación.
 */
function ml_revisar_divisiones(): int
{
    $n = 0;
    foreach (filas("SELECT id, folio, numero_venta, cuenta_ml_id FROM ventas WHERE ml_split_desde IS NOT NULL AND ml_split_desde < NOW() - INTERVAL 24 HOUR
                     AND estado NOT IN ('cancelada','despachada') LIMIT 200") as $v) {
        if (crear_aviso('split_sin_envios', "venta:{$v['id']}",
            "Mercado Libre dividió el paquete de la venta {$v['folio']} (ML {$v['numero_venta']}) hace más de 24 horas y no han llegado sus envíos nuevos. Revísala en Mercado Libre: no se canceló ni se liberó lo apartado.",
            true, (int)$v['id'], (int)$v['cuenta_ml_id'])) $n++;
    }
    return $n;
}
