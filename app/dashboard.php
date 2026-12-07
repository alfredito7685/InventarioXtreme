<?php
declare(strict_types=1);

/* ---------- Panel de la bodega (5.1) ----------
   Periodos (día, semana que empieza en lunes, mes) y todas las métricas.
   Reglas: las ventas canceladas no cuentan; "Devoluciones" excluye por_cancelacion = 1;
   cada número se compara contra el periodo anterior del mismo tipo. */

const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const MESES_CORTOS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const PERIODOS_PANEL = ['dia' => 'Hoy', 'semana' => 'Semana', 'mes' => 'Mes', 'anio' => 'Año'];

/**
 * Rango de un periodo. Las fechas 'inicio' y 'fin' son DATE (fin exclusivo).
 * Regresa: periodo, inicio, fin, ant_inicio, ant_fin, etiqueta, ref_anterior, ref_siguiente (null si sería futuro),
 *          nombre_anterior ("mes anterior"…), dias (lista de fechas del periodo; en 'dia' se grafica por hora).
 */
function rango_periodo(string $periodo, string $ref): array
{
    if (!isset(PERIODOS_PANEL[$periodo])) $periodo = 'mes';
    $hoy = new DateTimeImmutable('today');
    $r = DateTimeImmutable::createFromFormat('!Y-m-d', $ref) ?: $hoy;
    if ($r > $hoy) $r = $hoy;
    switch ($periodo) {
        case 'dia':
            $ini = $r;
            $fin = $ini->modify('+1 day');
            $ant = $ini->modify('-1 day');
            $etiqueta = (int)$ini->format('j') . ' ' . MESES_CORTOS[(int)$ini->format('n') - 1] . ' ' . $ini->format('Y');
            $nombre_ant = 'día anterior';
            break;
        case 'semana':
            $ini = $r->modify('-' . ((int)$r->format('N') - 1) . ' days'); // lunes
            $fin = $ini->modify('+7 days');
            $ant = $ini->modify('-7 days');
            $ult = $fin->modify('-1 day');
            $etiqueta = $ini->format('n') === $ult->format('n')
                ? 'Semana del ' . (int)$ini->format('j') . ' al ' . (int)$ult->format('j') . ' ' . MESES_CORTOS[(int)$ult->format('n') - 1]
                : 'Semana del ' . (int)$ini->format('j') . ' ' . MESES_CORTOS[(int)$ini->format('n') - 1] . ' al ' . (int)$ult->format('j') . ' ' . MESES_CORTOS[(int)$ult->format('n') - 1];
            $nombre_ant = 'semana anterior';
            break;
        case 'anio':
            $ini = $r->setDate((int)$r->format('Y'), 1, 1);
            $fin = $ini->modify('+1 year');
            $ant = $ini->modify('-1 year');
            $etiqueta = 'Año ' . $ini->format('Y');
            $nombre_ant = 'año anterior';
            break;
        default:
            $ini = $r->modify('first day of this month');
            $fin = $ini->modify('+1 month');
            $ant = $ini->modify('-1 month');
            $etiqueta = ucfirst(MESES[(int)$ini->format('n') - 1]) . ' de ' . $ini->format('Y');
            $nombre_ant = 'mes anterior';
    }
    $dias = [];
    if ($periodo !== 'dia' && $periodo !== 'anio') {
        for ($d = $ini; $d < $fin; $d = $d->modify('+1 day')) $dias[] = $d->format('Y-m-d');
    }
    return [
        'periodo' => $periodo,
        'inicio' => $ini->format('Y-m-d'),
        'fin' => $fin->format('Y-m-d'),
        'ant_inicio' => $ant->format('Y-m-d'),
        'ant_fin' => $ini->format('Y-m-d'),
        'etiqueta' => $etiqueta,
        'ref_anterior' => $ant->format('Y-m-d'),
        'ref_siguiente' => $fin <= $hoy ? $fin->format('Y-m-d') : null,
        'nombre_anterior' => $nombre_ant,
        'dias' => $dias,
    ];
}

/** "+20% vs mes anterior", "sin actividad el mes anterior" o "igual que el mes anterior". */
function comparacion_periodo(int $actual, int $anterior, string $nombre_anterior): array
{
    if ($anterior === 0) return ['texto' => $actual === 0 ? "sin actividad, igual que el $nombre_anterior" : "sin actividad el $nombre_anterior", 'signo' => 0];
    $pct = (int)round(($actual - $anterior) * 100 / $anterior);
    if ($pct === 0) return ['texto' => "igual que el $nombre_anterior", 'signo' => 0];
    return ['texto' => ($pct > 0 ? '+' : '−') . abs($pct) . "% vs $nombre_anterior", 'signo' => $pct > 0 ? 1 : -1];
}

/**
 * Números de un periodo [inicio, fin) (DATE). Una consulta para ventas y una para movimientos,
 * apoyadas en los índices ventas(fecha_venta) y movimientos(tipo, creado).
 */
function metricas_periodo(string $ini, string $fin, ?int $vendedor_id = null): array
{
    $extra = $vendedor_id ? ' AND v.vendedor_id = ?' : '';
    $par = $vendedor_id ? [$ini, $fin, $vendedor_id] : [$ini, $fin];
    $v = fila("SELECT COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas
                 FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $extra", $par);
    $m = fila("SELECT
                 COALESCE(SUM(CASE WHEN tipo = 'salida' AND venta_id IS NOT NULL THEN -cantidad END), 0) salieron,
                 COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN cantidad END), 0) entraron,
                 COALESCE(SUM(CASE WHEN tipo = 'devolucion' AND por_cancelacion = 0 THEN cantidad END), 0) devoluciones,
                 COALESCE(SUM(CASE WHEN tipo = 'danado' THEN -cantidad END), 0) danados
               FROM movimientos
              WHERE tipo IN ('salida','entrada','devolucion','danado') AND creado >= ? AND creado < ?", [$ini, $fin]);
    return [
        'ventas' => (int)$v['ventas'], 'vendidas' => (int)$v['piezas'],
        'salieron' => (int)$m['salieron'], 'entraron' => (int)$m['entraron'],
        'devoluciones' => (int)$m['devoluciones'], 'danados' => (int)$m['danados'],
    ];
}

/**
 * Serie para la gráfica "Movimiento del periodo": piezas vendidas vs piezas que entraron,
 * por hora (vista Día) o por día. Regresa [['etiqueta','vendidas','entraron'], …].
 */
function serie_periodo(array $r): array
{
    if ($r['periodo'] === 'anio') return serie_reporte($r, ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0]); // por mes
    $puntos = [];
    if ($r['periodo'] === 'dia') {
        for ($h = 0; $h < 24; $h++) $puntos[$h] = ['etiqueta' => sprintf('%02d:00', $h), 'vendidas' => 0, 'entraron' => 0];
        foreach (filas("SELECT HOUR(v.creado) k, SUM(vp.cantidad) n FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                         WHERE v.estado <> 'cancelada' AND v.fecha_venta = ? GROUP BY HOUR(v.creado)", [$r['inicio']]) as $x) {
            $puntos[(int)$x['k']]['vendidas'] = (int)$x['n'];
        }
        foreach (filas("SELECT HOUR(creado) k, SUM(cantidad) n FROM movimientos WHERE tipo = 'entrada' AND creado >= ? AND creado < ? GROUP BY HOUR(creado)",
            [$r['inicio'], $r['fin']]) as $x) {
            $puntos[(int)$x['k']]['entraron'] = (int)$x['n'];
        }
        return array_values($puntos);
    }
    foreach ($r['dias'] as $d) {
        $puntos[$d] = ['etiqueta' => (int)substr($d, 8, 2) . ' ' . MESES_CORTOS[(int)substr($d, 5, 2) - 1], 'vendidas' => 0, 'entraron' => 0];
    }
    foreach (filas("SELECT v.fecha_venta k, SUM(vp.cantidad) n FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                     WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? GROUP BY v.fecha_venta",
        [$r['inicio'], $r['fin']]) as $x) {
        if (isset($puntos[$x['k']])) $puntos[$x['k']]['vendidas'] = (int)$x['n'];
    }
    foreach (filas("SELECT DATE(creado) k, SUM(cantidad) n FROM movimientos WHERE tipo = 'entrada' AND creado >= ? AND creado < ? GROUP BY DATE(creado)",
        [$r['inicio'], $r['fin']]) as $x) {
        if (isset($puntos[$x['k']])) $puntos[$x['k']]['entraron'] = (int)$x['n'];
    }
    return array_values($puntos);
}

/** Pedidos por etapa (al momento) + empacados hoy + cancelados en el periodo. */
function pedidos_por_etapa(string $ini, string $fin): array
{
    $n = ['pendiente_surtir' => 0, 'surtida' => 0, 'empacada' => 0];
    foreach (filas("SELECT estado, COUNT(*) c FROM ventas WHERE estado IN ('pendiente_surtir','surtida','empacada') GROUP BY estado") as $r) $n[$r['estado']] = (int)$r['c'];
    $n['empacados_hoy'] = (int)valor('SELECT COUNT(*) FROM ventas WHERE empacada >= CURDATE()');
    $n['cancelados'] = (int)valor("SELECT COUNT(*) FROM ventas WHERE estado = 'cancelada' AND cancelada >= ? AND cancelada < ?", [$ini, $fin]);
    return $n;
}

/**
 * Productividad por trabajador en el periodo: Vendió (ventas donde fue vendedor) y Surtió
 * (ventas validadas en el periodo donde fue quien saca o quien validó con su cuenta).
 */
function productividad_periodo(string $ini, string $fin, ?int $solo_trabajador = null): array
{
    $extra = $solo_trabajador ? ' AND t.id = ?' : '';
    $par = [$ini, $fin, $ini, $fin];
    if ($solo_trabajador) $par[] = $solo_trabajador;
    return filas(
        "SELECT t.id, t.nombre,
                (SELECT COUNT(*) FROM ventas v WHERE v.vendedor_id = t.id AND v.estado <> 'cancelada'
                    AND v.fecha_venta >= ? AND v.fecha_venta < ?) vendio,
                (SELECT COUNT(*) FROM ventas v WHERE v.estado <> 'cancelada' AND v.validada >= ? AND v.validada < ?
                    AND (v.surtidor_id = t.id OR (t.usuario_id IS NOT NULL AND v.validada_por = t.usuario_id))) surtio
           FROM trabajadores t
          WHERE 1=1 $extra
         HAVING vendio > 0 OR surtio > 0 OR " . ($solo_trabajador ? '1' : '0') . "
          ORDER BY vendio DESC, surtio DESC, t.nombre",
        $par
    );
}

/** Ventas por canal (periodo): piezas y ventas. */
function ventas_por_canal(string $ini, string $fin): array
{
    return filas("SELECT c.id, c.nombre, COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas
                    FROM ventas v JOIN canales_venta c ON c.id = v.canal_id JOIN venta_partidas vp ON vp.venta_id = v.id
                   WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?
                   GROUP BY c.id, c.nombre ORDER BY c.orden, c.nombre", [$ini, $fin]);
}

/** Ranking de vendedores: ventas y piezas. */
function vendedores_periodo(string $ini, string $fin): array
{
    return filas("SELECT t.id, t.nombre, COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas
                    FROM ventas v JOIN trabajadores t ON t.id = v.vendedor_id JOIN venta_partidas vp ON vp.venta_id = v.id
                   WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?
                   GROUP BY t.id, t.nombre ORDER BY piezas DESC, ventas DESC", [$ini, $fin]);
}

/** Productos más vendidos (el kit cuenta como kit). */
function top_productos_periodo(string $ini, string $fin, int $limite = 5): array
{
    return filas("SELECT p.id, p.nombre, SUM(vp.cantidad) piezas
                    FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id JOIN productos p ON p.id = vp.producto_id
                   WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?
                   GROUP BY p.id, p.nombre ORDER BY piezas DESC LIMIT " . max(1, min(50, $limite)), [$ini, $fin]);
}

/** Saludo según la hora local. */
function saludo(): string
{
    $h = (int)date('G');
    return $h < 12 ? 'Buenos días' : ($h < 19 ? 'Buenas tardes' : 'Buenas noches');
}

/** Ventas de ML por cuenta (y las de Full aparte), del periodo. */
function ventas_por_cuenta_ml(string $ini, string $fin): array
{
    return filas("SELECT cm.alias, v.es_full, COUNT(DISTINCT v.id) ventas, COALESCE(SUM(vp.cantidad), 0) piezas
                    FROM ventas v JOIN cuentas_ml cm ON cm.id = v.cuenta_ml_id JOIN venta_partidas vp ON vp.venta_id = v.id
                   WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?
                   GROUP BY cm.alias, v.es_full ORDER BY piezas DESC, cm.alias", [$ini, $fin]);
}

/** Minutos promedio entre que entra la venta y se surte (ventas surtidas en el periodo, sin Full). */
function minutos_promedio_surtido(string $ini, string $fin): ?int
{
    $m = valor("SELECT AVG(TIMESTAMPDIFF(MINUTE, creado, validada)) FROM ventas
                 WHERE validada IS NOT NULL AND es_full = 0 AND validada >= ? AND validada < ?", [$ini, $fin]);
    return $m === null ? null : (int)round((float)$m);
}

/** Ventas sin despachar cuya fecha límite de despacho vence en menos de $horas (o ya venció). */
function ventas_por_vencer(int $horas = 4): int
{
    return (int)valor("SELECT COUNT(*) FROM ventas WHERE estado IN ('pendiente_surtir','surtida','empacada')
                        AND fecha_limite_despacho IS NOT NULL AND fecha_limite_despacho < NOW() + INTERVAL ? HOUR", [$horas]);
}
