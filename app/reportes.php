<?php
declare(strict_types=1);

/* ---------- Reportes · ?p=reportes ("¿Cómo nos fue?") ----------
   Lo que antes estaba en la pestaña Reportes del Panel, en una sola pantalla con filtros:
   periodo (Hoy, Semana, Mes, Año) y Canal, Cuenta de ML y Vendedor.
   Los filtros aplican a todo lo que sale de ventas; lo que sale de movimientos (entradas, devoluciones,
   dañados) es de toda la bodega porque un movimiento no siempre tiene canal ni vendedor. */

/** Filtros de la pantalla, ya validados: ['canal' => id|0, 'cuenta' => id|0, 'vendedor' => id|0]. */
function filtros_reporte(): array
{
    return [
        'canal' => max(0, entero($_GET['canal'] ?? 0)),
        'cuenta' => max(0, entero($_GET['cuenta'] ?? 0)),
        'vendedor' => max(0, entero($_GET['vendedor'] ?? 0)),
    ];
}

/** Condición extra sobre ventas (alias v) según los filtros: [sql, parámetros]. */
function sql_filtro_ventas(array $f): array
{
    $sql = '';
    $par = [];
    if ($f['canal']) { $sql .= ' AND v.canal_id = ?'; $par[] = $f['canal']; }
    if ($f['cuenta']) { $sql .= ' AND v.cuenta_ml_id = ?'; $par[] = $f['cuenta']; }
    if ($f['vendedor']) { $sql .= ' AND v.vendedor_id = ?'; $par[] = $f['vendedor']; }
    return [$sql, $par];
}

/** Precio y costo de un renglón vendido: el guardado en la venta o, si no hay, el del producto. */
const SQL_PRECIO_VP = 'COALESCE(vp.precio_unitario, p.precio)';
const SQL_COSTO_VP = 'COALESCE(vp.costo_unitario, p.costo)';
const SQL_UTILIDAD_VP = 'CASE WHEN ' . SQL_PRECIO_VP . ' IS NOT NULL AND ' . SQL_COSTO_VP . ' IS NOT NULL THEN vp.cantidad * (' . SQL_PRECIO_VP . ' - ' . SQL_COSTO_VP . ') END';

/** Las 6 cifras de arriba de un periodo [ini, fin). */
function cifras_reporte(string $ini, string $fin, array $f): array
{
    [$w, $par] = sql_filtro_ventas($f);
    $v = fila("SELECT COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas,
                      COALESCE(SUM(vp.cantidad * " . SQL_PRECIO_VP . "), 0) dinero,
                      COALESCE(SUM(" . SQL_UTILIDAD_VP . "), 0) utilidad,
                      COALESCE(SUM(CASE WHEN " . SQL_PRECIO_VP . " IS NOT NULL AND " . SQL_COSTO_VP . " IS NOT NULL THEN vp.cantidad * " . SQL_PRECIO_VP . " END), 0) dinero_con_costo,
                      COALESCE(SUM(CASE WHEN " . SQL_PRECIO_VP . " IS NULL THEN vp.cantidad END), 0) sin_precio,
                      COALESCE(SUM(CASE WHEN " . SQL_PRECIO_VP . " IS NOT NULL AND " . SQL_COSTO_VP . " IS NULL THEN vp.cantidad END), 0) sin_costo
                 FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id LEFT JOIN productos p ON p.id = vp.producto_id
                WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w", array_merge([$ini, $fin], $par));
    $m = fila("SELECT COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN cantidad END), 0) entraron,
                      COALESCE(SUM(CASE WHEN tipo = 'devolucion' AND por_cancelacion = 0 THEN cantidad END), 0) devoluciones,
                      COALESCE(SUM(CASE WHEN tipo = 'danado' THEN -cantidad END), 0) danados
                 FROM movimientos WHERE tipo IN ('entrada','devolucion','danado') AND creado >= ? AND creado < ?", [$ini, $fin]);
    $dinero_con_costo = (float)$v['dinero_con_costo'];
    // Lo que se llevó Mercado Libre (010): comisión y envío que pagó el vendedor, por venta.
    $ml = fila("SELECT COALESCE(SUM(v.comision_ml), 0) comision, COALESCE(SUM(v.costo_envio_ml), 0) envio,
                       COUNT(CASE WHEN v.cuenta_ml_id IS NOT NULL AND v.comision_ml IS NULL THEN 1 END) sin_dato
                  FROM ventas v WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w", array_merge([$ini, $fin], $par));
    $neta = (float)$v['utilidad'] - (float)$ml['comision'] - (float)$ml['envio'];
    return [
        'comision_ml' => (float)$ml['comision'], 'envio_ml' => (float)$ml['envio'], 'utilidad_neta' => $neta,
        'margen_neto' => $dinero_con_costo > 0 ? $neta * 100 / $dinero_con_costo : null, 'ml_sin_dato' => (int)$ml['sin_dato'],
        'ventas' => (int)$v['ventas'], 'piezas' => (int)$v['piezas'],
        'dinero' => (float)$v['dinero'], 'utilidad' => (float)$v['utilidad'],
        // Margen sobre lo que sí tiene costo (si no, las piezas sin costo lo inflarían).
        'margen' => $dinero_con_costo > 0 ? (float)$v['utilidad'] * 100 / $dinero_con_costo : null,
        'sin_precio' => (int)$v['sin_precio'], 'sin_costo' => (int)$v['sin_costo'],
        'entraron' => (int)$m['entraron'], 'devoluciones' => (int)$m['devoluciones'], 'danados' => (int)$m['danados'],
    ];
}

/**
 * Comparación corta contra el periodo anterior: "+12% vs nov", "−3 pts vs nov" (margen), "sin datos en nov".
 * $modo: 'pct' (cambio porcentual) o 'pts' (diferencia en puntos, para el margen).
 */
function comparar_reporte(?float $act, ?float $ant, string $corto, string $modo = 'pct', bool $menos_es_mejor = false): array
{
    if ($act === null || $ant === null) return ['texto' => "sin datos en $corto", 'tono' => ''];
    if ($modo === 'pts') {
        $d = round($act - $ant, 1);
        if (abs($d) < 0.05) return ['texto' => "igual que $corto", 'tono' => ''];
        $bueno = (($d > 0) xor $menos_es_mejor);
        return ['texto' => ($d > 0 ? '+' : '−') . number_format(abs($d), 1) . " pts vs $corto", 'tono' => $bueno ? 'sube' : 'baja'];
    }
    if (abs($ant) < 0.005) return ['texto' => abs($act) < 0.005 ? "igual que $corto" : "sin datos en $corto", 'tono' => ''];
    $pct = (int)round(($act - $ant) * 100 / abs($ant));
    if ($pct === 0) return ['texto' => "igual que $corto", 'tono' => ''];
    $bueno = (($pct > 0) xor $menos_es_mejor);
    return ['texto' => ($pct > 0 ? '▲ +' : '▼ −') . abs($pct) . "% vs $corto", 'tono' => $bueno ? 'sube' : 'baja'];
}

/** Nombre corto del periodo anterior para las comparaciones: "nov", "ayer", "sem. ant.", "2025". */
function corto_anterior(array $r): string
{
    $ant = new DateTimeImmutable($r['ant_inicio']);
    switch ($r['periodo']) {
        case 'dia': return $r['ant_inicio'] === date('Y-m-d', strtotime('-1 day')) ? 'ayer' : (int)$ant->format('j') . ' ' . MESES_CORTOS[(int)$ant->format('n') - 1];
        case 'semana': return 'sem. anterior';
        case 'anio': return $ant->format('Y');
        default: return MESES_CORTOS[(int)$ant->format('n') - 1];
    }
}

/**
 * Serie "Movimiento: piezas por día" (por hora en Hoy, por mes en Año).
 * Vendidas respeta los filtros; Entraron es de toda la bodega.
 */
function serie_reporte(array $r, array $f): array
{
    [$w, $par] = sql_filtro_ventas($f);
    $puntos = [];
    if ($r['periodo'] === 'dia') {
        for ($h = 0; $h < 24; $h++) $puntos[$h] = ['etiqueta' => sprintf('%02d:00', $h), 'vendidas' => 0, 'entraron' => 0];
        $kv = 'HOUR(v.creado)'; $km = 'HOUR(creado)';
    } elseif ($r['periodo'] === 'anio') {
        for ($m = 1; $m <= 12; $m++) $puntos[$m] = ['etiqueta' => MESES_CORTOS[$m - 1], 'vendidas' => 0, 'entraron' => 0];
        $kv = 'MONTH(v.fecha_venta)'; $km = 'MONTH(creado)';
    } else {
        foreach ($r['dias'] as $d) $puntos[$d] = ['etiqueta' => (int)substr($d, 8, 2) . ' ' . MESES_CORTOS[(int)substr($d, 5, 2) - 1], 'vendidas' => 0, 'entraron' => 0];
        $kv = 'v.fecha_venta'; $km = 'DATE(creado)';
    }
    foreach (filas("SELECT $kv k, SUM(vp.cantidad) n FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                     WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w GROUP BY k",
        array_merge([$r['inicio'], $r['fin']], $par)) as $x) {
        $k = is_numeric($x['k']) ? (int)$x['k'] : $x['k'];
        if (isset($puntos[$k])) $puntos[$k]['vendidas'] = (int)$x['n'];
    }
    foreach (filas("SELECT $km k, SUM(cantidad) n FROM movimientos WHERE tipo = 'entrada' AND creado >= ? AND creado < ? GROUP BY k",
        [$r['inicio'], $r['fin']]) as $x) {
        $k = is_numeric($x['k']) ? (int)$x['k'] : $x['k'];
        if (isset($puntos[$k])) $puntos[$k]['entraron'] = (int)$x['n'];
    }
    return array_values($puntos);
}

/** Ventas por canal: piezas, dinero y % de las piezas. */
function canales_reporte(string $ini, string $fin, array $f): array
{
    [$w, $par] = sql_filtro_ventas($f);
    $rows = filas("SELECT c.id, c.nombre, COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas,
                          COALESCE(SUM(vp.cantidad * " . SQL_PRECIO_VP . "), 0) dinero
                     FROM ventas v JOIN canales_venta c ON c.id = v.canal_id JOIN venta_partidas vp ON vp.venta_id = v.id
                     LEFT JOIN productos p ON p.id = vp.producto_id
                    WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w
                    GROUP BY c.id, c.nombre ORDER BY dinero DESC, piezas DESC", array_merge([$ini, $fin], $par));
    return con_porcentaje($rows, 'dinero', 'piezas');
}

/** Ranking de las cuentas de Mercado Libre (todas; la pantalla enseña 5 y "ver las 11"). */
function cuentas_ml_reporte(string $ini, string $fin, array $f): array
{
    [$w, $par] = sql_filtro_ventas($f);
    $rows = filas("SELECT cm.id, cm.alias, COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas,
                          COALESCE(SUM(vp.cantidad * " . SQL_PRECIO_VP . "), 0) dinero,
                          COALESCE(SUM(CASE WHEN v.es_full = 1 THEN vp.cantidad END), 0) piezas_full
                     FROM ventas v JOIN cuentas_ml cm ON cm.id = v.cuenta_ml_id JOIN venta_partidas vp ON vp.venta_id = v.id
                     LEFT JOIN productos p ON p.id = vp.producto_id
                    WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w
                    GROUP BY cm.id, cm.alias ORDER BY dinero DESC, piezas DESC", array_merge([$ini, $fin], $par));
    return con_porcentaje($rows, 'dinero', 'piezas');
}

/** Agrega 'pct' (participación) a cada renglón según $clave; si todo es 0, usa $respaldo. */
function con_porcentaje(array $rows, string $clave, string $respaldo): array
{
    $total = array_sum(array_map(fn($x) => (float)$x[$clave], $rows));
    if ($total <= 0) { $clave = $respaldo; $total = array_sum(array_map(fn($x) => (float)$x[$clave], $rows)); }
    foreach ($rows as &$x) $x['pct'] = $total > 0 ? (float)$x[$clave] * 100 / $total : 0.0;
    unset($x);
    return $rows;
}

/** Top de productos más vendidos con su stock y su utilidad. $cuenta_ml: solo esa cuenta (0 = todas). */
function top_reporte(string $ini, string $fin, array $f, int $limite = 5, int $cuenta_ml = 0): array
{
    [$w, $par] = sql_filtro_ventas($f);
    if ($cuenta_ml) { $w .= ' AND v.cuenta_ml_id = ?'; $par[] = $cuenta_ml; }
    return filas("SELECT p.id, p.nombre, p.sku, p.stock, SUM(vp.cantidad) piezas,
                         COALESCE(SUM(vp.cantidad * " . SQL_PRECIO_VP . "), 0) dinero,
                         SUM(" . SQL_UTILIDAD_VP . ") utilidad
                    FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id JOIN productos p ON p.id = vp.producto_id
                   WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w
                   GROUP BY p.id, p.nombre, p.sku, p.stock ORDER BY piezas DESC, dinero DESC LIMIT " . max(1, min(100, $limite)),
        array_merge([$ini, $fin], $par));
}

/** Devoluciones de clientes por motivo (las que regresaron dañadas llevan el motivo del dañado). */
function devoluciones_por_motivo(string $ini, string $fin): array
{
    $rows = filas("SELECT COALESCE(NULLIF(TRIM(SUBSTRING_INDEX(dn.motivo, ':', 1)), ''), 'BUENO: VOLVIÓ AL STOCK') motivo, SUM(m.cantidad) piezas
                     FROM movimientos m
                     LEFT JOIN movimientos dn ON dn.origen_id = m.id AND dn.tipo = 'danado'
                    WHERE m.tipo = 'devolucion' AND m.por_cancelacion = 0 AND m.revierte_id IS NULL AND m.creado >= ? AND m.creado < ?
                    GROUP BY motivo ORDER BY piezas DESC", [$ini, $fin]);
    return con_porcentaje($rows, 'piezas', 'piezas');
}

/** Envíos a Full del periodo: enviados, en camino (aún sin recibir completo) y con diferencias. */
function full_reporte(string $ini, string $fin): array
{
    $r = fila("SELECT COUNT(*) enviados,
                      COALESCE(SUM(estado IN ('enviado','recibido_parcial')), 0) en_camino,
                      COALESCE(SUM(estado = 'con_diferencias'), 0) diferencias
                 FROM envios_full WHERE enviado IS NOT NULL AND enviado >= ? AND enviado < ?", [$ini, $fin]);
    return array_map('intval', $r ?: ['enviados' => 0, 'en_camino' => 0, 'diferencias' => 0]);
}

/** Productos con stock que no se han vendido en $dias días: cuántos y cuánto dinero hay parado (a costo). */
const SQL_SIN_MOVIMIENTO = "p.activo = 1 AND p.es_kit = 0 AND p.stock > 0
    AND NOT EXISTS (SELECT 1 FROM movimientos m WHERE m.producto_id = p.id AND m.tipo IN ('salida','envio_full') AND m.creado >= NOW() - INTERVAL ? DAY)";

function sin_movimiento_reporte(int $dias = 60): array
{
    $r = fila('SELECT COUNT(*) productos, COALESCE(SUM(p.stock), 0) piezas, COALESCE(SUM(p.stock * p.costo), 0) valor,
                      COALESCE(SUM(p.costo IS NULL), 0) sin_costo
                 FROM productos p WHERE ' . SQL_SIN_MOVIMIENTO, [$dias]);
    return ['productos' => (int)$r['productos'], 'piezas' => (int)$r['piezas'], 'valor' => (float)$r['valor'], 'sin_costo' => (int)$r['sin_costo'], 'dias' => $dias];
}

function lista_sin_movimiento(int $dias = 60): array
{
    return filas('SELECT p.id, p.nombre, p.sku, p.stock, p.costo, p.precio, p.stock * p.costo valor,
                         (SELECT MAX(m.creado) FROM movimientos m WHERE m.producto_id = p.id AND m.tipo = \'salida\') ultima_venta
                    FROM productos p WHERE ' . SQL_SIN_MOVIMIENTO . ' ORDER BY valor DESC, p.stock DESC LIMIT 1000', [$dias]);
}

/** Opciones de los filtros de arriba. */
function opciones_filtros_reporte(): array
{
    return [
        'canales' => array_column(filas('SELECT id, nombre FROM canales_venta WHERE activo = 1 ORDER BY orden, nombre'), 'nombre', 'id'),
        'cuentas' => array_column(filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias'), 'alias', 'id'),
        'vendedores' => array_column(filas('SELECT id, nombre FROM trabajadores WHERE activo = 1 ORDER BY nombre'), 'nombre', 'id'),
    ];
}
