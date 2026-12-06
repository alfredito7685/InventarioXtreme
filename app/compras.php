<?php
declare(strict_types=1);

/* ---------- Proveedores, órdenes de compra, costo y precio (5.14) ----------
   Una orden nace en borrador (desde "Armar orden de compra" en Por resurtir), se marca enviada
   y se recibe desde Entradas: cada entrada ligada a la orden crea su movimiento con orden_compra_id.
   Lo recibido no se guarda en la partida: es la suma de esas entradas (las reversas restan),
   así deshacer una entrada regresa la orden a "recibida parcial" sola. */

const ESTADOS_ORDEN = [
    'borrador' => 'Borrador',
    'enviada' => 'Enviada',
    'recibida_parcial' => 'Recibida en parte',
    'recibida' => 'Recibida',
    'cancelada' => 'Cancelada',
];
// Estados en los que todavía se puede recibir mercancía desde Entradas.
const ESTADOS_ORDEN_ABIERTA = ['enviada', 'recibida_parcial'];

function folio_orden(int $id): string
{
    return 'OC-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
}

/** "$1,234.50", o "—" si no hay dato. */
function texto_dinero($v): string
{
    if ($v === null || $v === '') return '—';
    return '$' . number_format((float)$v, 2, '.', ',');
}

/**
 * Lee un importe de un formulario ("1,234.50", "$99"). Vacío → null.
 * Acepta de 0 a 9,999,999.99 con hasta 2 decimales.
 */
function dinero_de_formulario($v, string $etiqueta): ?string
{
    $t = is_scalar($v) ? str_replace([',', '$', ' '], '', trim((string)$v)) : '';
    if ($t === '') return null;
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $t)) throw new RuntimeException("$etiqueta: escribe un importe como 1250.50.");
    return number_format((float)$t, 2, '.', '');
}

/** Opciones [id => nombre] de proveedores activos (más el actual). */
function opciones_proveedores(?int $incluir_id = null): array
{
    return opciones_lista('proveedor', $incluir_id);
}

/* ---------- Órdenes ---------- */

function orden_compra(int $id): ?array
{
    return fila('SELECT o.*, pr.nombre proveedor, pr.contacto proveedor_contacto, pr.telefono proveedor_telefono,
                        pr.email proveedor_email, u.nombre creada_por_nombre
                   FROM ordenes_compra o
                   LEFT JOIN proveedores pr ON pr.id = o.proveedor_id
                   JOIN usuarios u ON u.id = o.creada_por
                  WHERE o.id = ?', [$id]);
}

/** Partidas de una orden con lo recibido (suma de entradas ligadas, menos sus reversas). */
function partidas_orden(int $orden_id): array
{
    return filas(
        'SELECT op.*, p.nombre, p.sku, p.stock, p.stock_min, p.activo, mc.valor marca, co.valor color, ti.valor tipo_producto,
                ' . SQL_CODIGO_PRINCIPAL . ' codigo,
                COALESCE((SELECT SUM(m.cantidad) FROM movimientos m
                           WHERE m.orden_compra_id = op.orden_id AND m.producto_id = op.producto_id AND m.tipo = \'entrada\'), 0) recibido
           FROM orden_compra_partidas op
           JOIN productos p ON p.id = op.producto_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
           LEFT JOIN catalogo co ON co.id = p.color_id
           LEFT JOIN catalogo ti ON ti.id = p.tipo_id
          WHERE op.orden_id = ?
          ORDER BY p.nombre',
        [$orden_id]
    );
}

/**
 * Recalcula el estado de una orden enviada según lo recibido: nada → enviada; todo → recibida;
 * algo → recibida en parte. No toca borradores ni canceladas. Se llama dentro de la transacción
 * de la entrada (o de su reversa).
 */
function actualizar_estado_orden(int $orden_id): void
{
    $o = fila('SELECT id, estado FROM ordenes_compra WHERE id = ? FOR UPDATE', [$orden_id]);
    if (!$o || !in_array($o['estado'], ['enviada', 'recibida_parcial', 'recibida'], true)) return;
    $partidas = partidas_orden($orden_id);
    $total = 0;
    $completas = true;
    foreach ($partidas as $x) {
        $total += max(0, (int)$x['recibido']);
        if ((int)$x['recibido'] < (int)$x['cantidad']) $completas = false;
    }
    $nuevo = $total === 0 ? 'enviada' : ($completas ? 'recibida' : 'recibida_parcial');
    if ($nuevo === $o['estado']) return;
    q('UPDATE ordenes_compra SET estado = ?, recibida = ? WHERE id = ?', [$nuevo, $nuevo === 'recibida' ? date('Y-m-d H:i:s') : null, $orden_id]);
}

/**
 * Cantidad que se propone pedir: max(sugerido por ritmo de venta, mínimo × 2) − existencia.
 * Siempre al menos 1 (el producto ya está en su mínimo).
 */
function cantidad_propuesta(array $p): int
{
    $sugerido = ritmo_venta((int)$p['id'], (int)$p['stock'])['sugerido'];
    return max(1, max($sugerido, (int)$p['stock_min'] * 2) - (int)$p['stock']);
}

/**
 * Productos que ya están pedidos en una orden abierta (borrador, enviada o recibida en parte):
 * [producto_id => 'OC-00012'], para no pedirlos dos veces.
 */
function productos_en_ordenes_abiertas(array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $out = [];
    foreach (filas("SELECT op.producto_id, MIN(o.id) orden_id FROM orden_compra_partidas op JOIN ordenes_compra o ON o.id = op.orden_id
                     WHERE o.estado IN ('borrador','enviada','recibida_parcial') AND op.producto_id IN (" . implode(',', $ids) . ')
                     GROUP BY op.producto_id') as $r) {
        $out[(int)$r['producto_id']] = folio_orden((int)$r['orden_id']);
    }
    return $out;
}

/**
 * Crea las órdenes en borrador, una por proveedor principal (los productos sin proveedor van juntos).
 * $renglones: [producto_id => cantidad]. Regresa los ids creados.
 */
function armar_ordenes_compra(array $renglones, int $usuario_id): array
{
    $grupos = [];
    foreach ($renglones as $pid => $cant) {
        $pid = (int)$pid;
        $cant = (int)$cant;
        if ($cant <= 0) continue;
        if ($cant > 100000) throw new RuntimeException('Revisa las cantidades: hay una demasiado grande.');
        $p = fila('SELECT id, nombre, proveedor_id, costo, es_kit, activo FROM productos WHERE id = ?', [$pid]);
        if (!$p || !$p['activo']) throw new RuntimeException('Uno de los productos ya no existe o está desactivado.');
        if ($p['es_kit']) throw new RuntimeException("{$p['nombre']} es un kit: pide sus piezas.");
        $grupos[(int)$p['proveedor_id']][] = [$p, $cant];
    }
    if (!$grupos) throw new RuntimeException('Elige al menos un producto con cantidad.');

    $pdo = db();
    $pdo->beginTransaction();
    $ids = [];
    try {
        foreach ($grupos as $prov => $lista) {
            q('INSERT INTO ordenes_compra (proveedor_id, creada_por) VALUES (?, ?)', [$prov ?: null, $usuario_id]);
            $oid = (int)$pdo->lastInsertId();
            foreach ($lista as [$p, $cant]) {
                q('INSERT INTO orden_compra_partidas (orden_id, producto_id, cantidad, costo_unitario) VALUES (?,?,?,?)', [$oid, $p['id'], $cant, $p['costo']]);
            }
            $nombre_prov = $prov ? (string)valor('SELECT nombre FROM proveedores WHERE id = ?', [$prov]) : 'sin proveedor';
            bitacora('compra', usuario_nombre($usuario_id) . ' armó la orden ' . folio_orden($oid) . " ($nombre_prov) con " . count($lista) . ' producto(s)', 'orden_compra', $oid, $usuario_id);
            $ids[] = $oid;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $ids;
}

/** Total de la orden con los costos capturados, y cuántas partidas no tienen costo. */
function total_orden(array $partidas): array
{
    $total = 0.0;
    $sin_costo = 0;
    foreach ($partidas as $x) {
        if ($x['costo_unitario'] === null) { $sin_costo++; continue; }
        $total += (float)$x['costo_unitario'] * (int)$x['cantidad'];
    }
    return ['total' => $total, 'sin_costo' => $sin_costo];
}

/** Órdenes que se pueden recibir en Entradas: [id => "OC-00012 · Proveedor"]. */
function ordenes_para_recibir(): array
{
    $out = [];
    foreach (filas("SELECT o.id, pr.nombre FROM ordenes_compra o LEFT JOIN proveedores pr ON pr.id = o.proveedor_id
                     WHERE o.estado IN ('enviada','recibida_parcial') ORDER BY o.id DESC LIMIT 200") as $r) {
        $out[(int)$r['id']] = folio_orden((int)$r['id']) . ' · ' . ($r['nombre'] ?? 'Sin proveedor');
    }
    return $out;
}

/**
 * Revisa que una entrada pueda ligarse a la orden: abierta, el producto viene en ella y no se recibe
 * más de lo pedido. Bloquea la orden (FOR UPDATE): llamar dentro de una transacción.
 * Regresa la orden.
 */
function validar_entrada_de_orden(int $orden_id, int $producto_id, int $cantidad): array
{
    $o = fila('SELECT id, estado, proveedor_id FROM ordenes_compra WHERE id = ? FOR UPDATE', [$orden_id]);
    if (!$o) throw new RuntimeException('Esa orden de compra no existe.');
    if (!in_array($o['estado'], ESTADOS_ORDEN_ABIERTA, true)) {
        throw new RuntimeException('La orden ' . folio_orden($orden_id) . ' está ' . mb_strtolower(ESTADOS_ORDEN[$o['estado']]) . ': ya no recibe mercancía.');
    }
    $partida = null;
    foreach (partidas_orden($orden_id) as $x) if ((int)$x['producto_id'] === $producto_id) $partida = $x;
    if (!$partida) {
        throw new RuntimeException('Ese producto no viene en la orden ' . folio_orden($orden_id) . '. Regístralo sin orden de compra.');
    }
    $falta = (int)$partida['cantidad'] - (int)$partida['recibido'];
    if ($cantidad > $falta) {
        throw new RuntimeException(sprintf('La orden pide %d de %s y ya llegaron %d: faltan %d. Registra el sobrante sin orden de compra.',
            (int)$partida['cantidad'], $partida['nombre'], (int)$partida['recibido'], max(0, $falta)));
    }
    $o['costo_unitario'] = $partida['costo_unitario'];
    return $o;
}

/* ---------- Costo y precio en las ventas ---------- */

/**
 * Precio y costo vigentes de un producto para guardarlos en la partida de la venta.
 * Un kit sin costo propio toma la suma del costo de sus piezas (si todas lo tienen).
 */
function precio_costo_actual(int $producto_id): array
{
    $p = fila('SELECT precio, costo, es_kit FROM productos WHERE id = ?', [$producto_id]);
    if (!$p) return [null, null];
    $costo = $p['costo'];
    if ($costo === null && $p['es_kit']) {
        $r = fila('SELECT SUM(k.cantidad * pz.costo) total, SUM(pz.costo IS NULL) faltan
                     FROM kit_piezas k JOIN productos pz ON pz.id = k.pieza_id WHERE k.kit_id = ?', [$producto_id]);
        if ($r && $r['total'] !== null && (int)$r['faltan'] === 0) $costo = number_format((float)$r['total'], 2, '.', '');
    }
    return [$p['precio'], $costo];
}

/**
 * Ventas en dinero y utilidad de un periodo (ventas no canceladas, por fecha de venta).
 * Usa el precio y costo guardados en la partida; las partidas de antes de la etapa 8 toman los del producto.
 * 'sin_precio' = piezas que no se pudieron valuar.
 */
function dinero_periodo(string $ini, string $fin): array
{
    $r = fila("SELECT
                 COALESCE(SUM(vp.cantidad * COALESCE(vp.precio_unitario, p.precio)), 0) ventas,
                 COALESCE(SUM(CASE WHEN COALESCE(vp.precio_unitario, p.precio) IS NOT NULL AND COALESCE(vp.costo_unitario, p.costo) IS NOT NULL
                                   THEN vp.cantidad * (COALESCE(vp.precio_unitario, p.precio) - COALESCE(vp.costo_unitario, p.costo)) END), 0) utilidad,
                 COALESCE(SUM(CASE WHEN COALESCE(vp.precio_unitario, p.precio) IS NULL THEN vp.cantidad END), 0) sin_precio,
                 COALESCE(SUM(CASE WHEN COALESCE(vp.precio_unitario, p.precio) IS NOT NULL AND COALESCE(vp.costo_unitario, p.costo) IS NULL THEN vp.cantidad END), 0) sin_costo
               FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id LEFT JOIN productos p ON p.id = vp.producto_id
              WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?", [$ini, $fin]);
    return [
        'ventas' => (float)$r['ventas'], 'utilidad' => (float)$r['utilidad'],
        'sin_precio' => (int)$r['sin_precio'], 'sin_costo' => (int)$r['sin_costo'],
    ];
}

/** Igual que comparacion_periodo() pero con importes. */
function comparacion_dinero(float $actual, float $anterior, string $nombre_anterior): array
{
    if (abs($anterior) < 0.005) return ['texto' => abs($actual) < 0.005 ? "sin ventas, igual que el $nombre_anterior" : "sin ventas el $nombre_anterior", 'signo' => 0];
    $pct = (int)round(($actual - $anterior) * 100 / abs($anterior));
    if ($pct === 0) return ['texto' => "igual que el $nombre_anterior", 'signo' => 0];
    return ['texto' => ($pct > 0 ? '+' : '−') . abs($pct) . "% vs $nombre_anterior", 'signo' => $pct > 0 ? 1 : -1];
}
