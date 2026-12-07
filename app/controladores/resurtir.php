<?php
declare(strict_types=1);

/* ---------- Por resurtir · ?p=resurtir (5.7) ----------
   "Productos que llegaron a su cantidad mínima: hay que comprar más."
   Condición: es_kit = 0, stock_min > 0 y stock <= stock_min (incluye agotados). */

const SQL_CONDICION_RESURTIR = 'p.activo = 1 AND p.es_kit = 0 AND p.stock_min > 0 AND p.stock <= p.stock_min';
// Primero los agotados; luego por lo que queda contra el mínimo.
const SQL_ORDEN_RESURTIR = '(p.stock <= 0) DESC, p.stock / p.stock_min ASC, p.nombre';

/** Para el contador del menú y el panel (sin filtros). */
function contar_resurtir(): int
{
    return (int)valor('SELECT COUNT(*) FROM productos p WHERE ' . SQL_CONDICION_RESURTIR);
}

function pagina_resurtir(string $metodo): void
{
    exigir('resurtir');

    // Mini formulario: cambiar el mínimo ahí mismo (queda en la bitácora).
    if ($metodo === 'POST') {
        exigir('editar_producto');
        try {
            $id = entero($_POST['id'] ?? 0);
            $p = fila('SELECT id, nombre, stock_min FROM productos WHERE id = ?', [$id]);
            if (!$p) throw new RuntimeException('Producto no encontrado.');
            $min = trim((string)($_POST['stock_min'] ?? ''));
            $nuevo = $min === '' ? null : entero($min);
            if ($nuevo !== null && ($nuevo < 0 || $nuevo > 1000000)) throw new RuntimeException('Escribe un mínimo de 0 en adelante.');
            if ($nuevo === 0) $nuevo = null; // 0 y vacío significan lo mismo: sin aviso
            if ((string)$p['stock_min'] !== (string)$nuevo) {
                q('UPDATE productos SET stock_min = ? WHERE id = ?', [$nuevo, $id]);
                bitacora('producto_cambio', usuario()['nombre'] . " cambió el mínimo de {$p['nombre']} "
                    . antes_despues($p['stock_min'] ?? 'sin aviso', $nuevo ?? 'sin aviso'), 'producto', $id);
                flash($nuevo === null ? "{$p['nombre']}: sin aviso de mínimo." : "{$p['nombre']}: mínimo cambiado a $nuevo.");
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir(is_string($_POST['volver'] ?? null) && str_starts_with($_POST['volver'], '?p=resurtir') ? $_POST['volver'] : '?' . http_build_query(array_diff_key($_GET, ['editar' => 1])));
    }

    [$w_base, $par_base] = filtros_inventario();
    $w = $w_base . ' AND ' . SQL_CONDICION_RESURTIR;
    $par = $par_base;
    $desde = 'FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $w";

    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('por-resurtir-' . date('Y-m-d') . '.csv',
            array_merge(['Producto', 'Marca', 'Color', 'Tipo', 'SKU', 'Codigo', 'Ubicacion', 'Existencia', 'Apartado', 'Minimo', 'Sugerido', 'Faltan para el minimo'],
                puede('costos') ? ['Costo'] : []));
        $st = q('SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . " codigo $desde ORDER BY " . SQL_ORDEN_RESURTIR, $par);
        while ($r = $st->fetch()) {
            $sug = ritmo_venta((int)$r['id'], (int)$r['stock'])['sugerido'];
            fputcsv($out, array_map('celda_csv', array_merge([$r['nombre'], $r['marca'], $r['color'], $r['tipo_producto'], $r['sku'], $r['codigo'],
                texto_ubicacion($r['piso'], $r['seccion']), $r['stock'], $r['reservado'], $r['stock_min'], $sug,
                max(0, (int)$r['stock_min'] - (int)$r['stock'])], puede('costos') ? [$r['costo'] ?? ''] : [])));
        }
        exit;
    }

    // Todo lo que está por resurtir (con los filtros de arriba), con su ritmo de venta calculado de una vez.
    $todas = filas('SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . " codigo $desde ORDER BY " . SQL_ORDEN_RESURTIR . ' LIMIT 2000', $par);
    $ritmos = ritmos_venta(array_column($todas, 'id'));
    $reabasto = max(1, (int)ajuste_app('dias_reabasto', 30));
    $grupos = ['todos' => [], 'agotados' => [], 'rapidos' => [], 'ajustar' => [], 'sugeridos' => []];
    $calcular = function (array $r, array $rt) use ($reabasto): array {
        $r['sugerido'] = (int)ceil($rt['prom'] * $reabasto * 1.2);
        $r['dias_alcanza'] = $rt['ritmo'] > 0 ? (int)$r['stock'] / $rt['ritmo'] : null;
        $r['comprar'] = max(1, max($r['sugerido'], (int)$r['stock_min'] * 2) - (int)$r['stock']); // = cantidad_propuesta()
        $r['agotado'] = (int)$r['stock'] <= 0;
        $r['rapido'] = !$r['agotado'] && $r['dias_alcanza'] !== null && $r['dias_alcanza'] < $reabasto;
        $r['ajustar'] = $r['sugerido'] > 0 && $r['sugerido'] !== (int)$r['stock_min'];
        return $r;
    };
    // "Mínimos sugeridos" (antes otra pantalla): todos los productos que se venden y cuyo mínimo no es el sugerido,
    // aunque todavía no lleguen a su mínimo. Se ajustan antes de que se acaben.
    $dias_hist = max(14, (int)ajuste_app('dias_historial', 60));
    $vendidos = filas('SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . ' codigo FROM productos p' . SQL_PRODUCTO_UNIONES . "
                        WHERE $w_base AND p.es_kit = 0 AND EXISTS (SELECT 1 FROM movimientos m WHERE m.producto_id = p.id AND m.tipo = 'salida'
                              AND m.creado >= NOW() - INTERVAL ? DAY) ORDER BY p.nombre LIMIT 3000", array_merge($par_base, [$dias_hist]));
    $ritmos_v = ritmos_venta(array_column($vendidos, 'id'));
    foreach ($vendidos as $r) {
        $r = $calcular($r, $ritmos_v[(int)$r['id']] ?? ['prom' => 0.0, 'ritmo' => 0.0]);
        if ($r['ajustar']) $grupos['sugeridos'][] = $r;
    }
    usort($grupos['sugeridos'], fn($a, $b) => abs($b['sugerido'] - (int)$b['stock_min']) <=> abs($a['sugerido'] - (int)$a['stock_min']));
    foreach ($todas as $r) {
        $r = $calcular($r, $ritmos[(int)$r['id']] ?? ['prom' => 0.0, 'ritmo' => 0.0]);
        $grupos['todos'][] = $r;
        if ($r['agotado']) $grupos['agotados'][] = $r;
        if ($r['rapido']) $grupos['rapidos'][] = $r;
        if ($r['ajustar']) $grupos['ajustar'][] = $r;
    }
    $ver = is_string($_GET['ver'] ?? null) && isset($grupos[$_GET['ver']]) ? $_GET['ver'] : 'todos';
    $pg = paginar_lista($grupos[$ver], 25);
    $op = opciones_formulario_producto(null);
    vista('resurtir', [
        'titulo' => 'Por resurtir',
        'pg' => $pg,
        'ver' => $ver,
        'cuantos' => array_map('count', $grupos),
        'reabasto' => $reabasto,
        'pedidos' => productos_en_ordenes_abiertas(array_column($pg['filas'], 'id')),
        'editar' => entero($_GET['editar'] ?? 0),
        'filtros' => [
            ['nombre' => 'piso', 'etiqueta' => 'Piso', 'opciones' => array_combine(pisos(), pisos()) ?: []],
            ['nombre' => 'linea', 'etiqueta' => 'Línea', 'opciones' => ['sin' => 'Sin línea'] + $op['linea']],
            ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => opciones_marcas_con_linea(), 'depende' => 'linea', 'padres' => $op['marca_linea']],
            ['nombre' => 'color', 'etiqueta' => 'Color', 'opciones' => $op['color']],
            ['nombre' => 'tipo', 'etiqueta' => 'Tipo', 'opciones' => $op['tipo']],
        ],
    ]);
}

/**
 * Ritmo de venta de muchos productos con una sola consulta (lo mismo que ritmo_venta() para cada uno):
 * [id => ['prom' => promedio diario normal, 'ritmo' => el mayor entre el normal y el de la última semana]].
 */
function ritmos_venta(array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $dias = max(14, (int)ajuste_app('dias_historial', 60));
    $out = [];
    foreach (array_chunk($ids, 500) as $parte) {
        $marcas = implode(',', array_fill(0, count($parte), '?'));
        foreach (filas("SELECT producto_id,
                               GREATEST(0, COALESCE(-SUM(CASE WHEN creado >= NOW() - INTERVAL 7 DAY THEN cantidad END), 0)) v7,
                               GREATEST(0, COALESCE(-SUM(cantidad), 0)) vh
                          FROM movimientos
                         WHERE tipo IN ('salida','devolucion') AND creado >= NOW() - INTERVAL ? DAY AND producto_id IN ($marcas)
                         GROUP BY producto_id", array_merge([$dias], $parte)) as $x) {
            $prom = (float)$x['vh'] / $dias;
            $out[(int)$x['producto_id']] = ['prom' => $prom, 'ritmo' => max($prom, (float)$x['v7'] / 7)];
        }
    }
    return $out;
}
