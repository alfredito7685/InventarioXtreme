<?php
declare(strict_types=1);

/* ---------- Ajustes · ?p=ajustes ----------
   El engrane de arriba: Alertas, Integraciones, Listas, Importar, Cuentas, Seguridad, Configuración y Mi cuenta
   en una sola pantalla de tarjetas (ya no ocupan el menú). */

function pagina_ajustes(string $metodo): void
{
    $op = opciones_ajustes();
    $contadores = contadores_menu();
    vista('ajustes', ['titulo' => 'Ajustes', 'opciones' => $op, 'contadores' => $contadores]);
}

/* ---------- Reportes · ?p=reportes ---------- */

function pagina_reportes(string $metodo): void
{
    exigir('dashboard');
    $r = rango_periodo(is_string($_GET['periodo'] ?? null) ? $_GET['periodo'] : 'mes', fecha_get('ref', date('Y-m-d')));
    $f = filtros_reporte();
    $dinero = puede('costos');

    if (($_GET['vista'] ?? '') === 'sin_movimiento') {
        $dias = max(15, min(365, entero($_GET['dias'] ?? 60) ?: 60));
        $rows = lista_sin_movimiento($dias);
        if (($_GET['csv'] ?? '') === '1') {
            $out = csv_descarga("sin-movimiento-$dias-dias-" . date('Y-m-d') . '.csv',
                array_merge(['Producto', 'SKU', 'Existencia', 'Ultima venta'], $dinero ? ['Costo', 'Precio', 'Valor a costo'] : []));
            foreach ($rows as $x) {
                fputcsv($out, array_map('celda_csv', array_merge([$x['nombre'], $x['sku'], $x['stock'], $x['ultima_venta'] ?? 'Nunca'],
                    $dinero ? [$x['costo'] ?? '', $x['precio'] ?? '', $x['valor'] ?? ''] : [])));
            }
            exit;
        }
        vista('reportes_sin_movimiento', ['titulo' => 'Productos sin movimiento', 'rows' => $rows, 'dias' => $dias, 'dinero' => $dinero]);
        return;
    }

    if (($_GET['csv'] ?? '') === '1') exportar_reporte($r, $f, $dinero);

    $act = cifras_reporte($r['inicio'], $r['fin'], $f);
    $ant = cifras_reporte($r['ant_inicio'], $r['ant_fin'], $f);
    $corto = corto_anterior($r);
    $cuentas = cuentas_ml_reporte($r['inicio'], $r['fin'], $f);
    $top_cuenta = entero($_GET['top_cuenta'] ?? 0);
    if (!$top_cuenta && $cuentas) $top_cuenta = (int)$cuentas[0]['id'];

    vista('reportes', [
        'titulo' => 'Reportes',
        'r' => $r,
        'f' => $f,
        'hay_filtros' => (bool)array_filter($f),
        'opciones' => opciones_filtros_reporte(),
        'dinero' => $dinero,
        'act' => $act,
        'comp' => [
            'piezas' => comparar_reporte($act['piezas'], $ant['piezas'], $corto),
            'dinero' => comparar_reporte($act['dinero'], $ant['dinero'], $corto),
            'utilidad' => comparar_reporte($act['utilidad'], $ant['utilidad'], $corto),
            'margen' => comparar_reporte($act['margen'], $ant['margen'], $corto, 'pts'),
            'utilidad_neta' => comparar_reporte($act['utilidad_neta'], $ant['utilidad_neta'], $corto),
            'devoluciones' => comparar_reporte($act['devoluciones'], $ant['devoluciones'], $corto, 'pct', true),
            'danados' => comparar_reporte($act['danados'], $ant['danados'], $corto, 'pct', true),
        ],
        'serie' => serie_reporte($r, $f),
        'canales' => canales_reporte($r['inicio'], $r['fin'], $f),
        'cuentas' => $cuentas,
        'top' => top_reporte($r['inicio'], $r['fin'], $f),
        'top_cuenta' => $top_cuenta,
        'top_de_cuenta' => $top_cuenta ? top_reporte($r['inicio'], $r['fin'], $f, 5, $top_cuenta) : [],
        'motivos' => devoluciones_por_motivo($r['inicio'], $r['fin']),
        'full' => puede_alguno('full_planear', 'full_preparar') ? full_reporte($r['inicio'], $r['fin']) : null,
        'sin_mov' => sin_movimiento_reporte(60),
        'vendedores' => vendedores_periodo($r['inicio'], $r['fin']),
        'productividad' => productividad_periodo($r['inicio'], $r['fin']),
        'min_surtido' => minutos_promedio_surtido($r['inicio'], $r['fin']),
    ]);
}

/** CSV de Reportes: todas las tablas del periodo (con los mismos filtros) en un archivo, por secciones. */
function exportar_reporte(array $r, array $f, bool $dinero): void
{
    $out = csv_descarga('reportes-' . $r['periodo'] . '-' . $r['inicio'] . '.csv', ['Reportes', $r['etiqueta']]);
    $c = cifras_reporte($r['inicio'], $r['fin'], $f);
    $fila = fn(array $x) => fputcsv($out, array_map('celda_csv', $x));
    $fila([]);
    $fila(['Resumen', 'Valor']);
    $fila(['Ventas', $c['ventas']]);
    $fila(['Piezas vendidas', $c['piezas']]);
    if ($dinero) {
        $fila(['Ventas en dinero', number_format($c['dinero'], 2, '.', '')]);
        $fila(['Utilidad', number_format($c['utilidad'], 2, '.', '')]);
        $fila(['Margen %', $c['margen'] === null ? '' : number_format($c['margen'], 1, '.', '')]);
    }
    $fila(['Piezas que entraron (toda la bodega)', $c['entraron']]);
    $fila(['Devoluciones de clientes (piezas)', $c['devoluciones']]);
    $fila(['Piezas dañadas', $c['danados']]);
    $fila([]);
    $fila(array_merge(['Canal', 'Ventas', 'Piezas'], $dinero ? ['Dinero'] : []));
    foreach (canales_reporte($r['inicio'], $r['fin'], $f) as $x) $fila(array_merge([$x['nombre'], $x['ventas'], $x['piezas']], $dinero ? [number_format((float)$x['dinero'], 2, '.', '')] : []));
    $fila([]);
    $fila(array_merge(['Cuenta de Mercado Libre', 'Ventas', 'Piezas'], $dinero ? ['Dinero'] : []));
    foreach (cuentas_ml_reporte($r['inicio'], $r['fin'], $f) as $x) $fila(array_merge([$x['alias'], $x['ventas'], $x['piezas']], $dinero ? [number_format((float)$x['dinero'], 2, '.', '')] : []));
    $fila([]);
    $fila(array_merge(['Producto', 'SKU', 'Piezas', 'Existencia'], $dinero ? ['Utilidad'] : []));
    foreach (top_reporte($r['inicio'], $r['fin'], $f, 50) as $x) $fila(array_merge([$x['nombre'], $x['sku'], $x['piezas'], $x['stock']], $dinero ? [$x['utilidad'] === null ? '' : number_format((float)$x['utilidad'], 2, '.', '')] : []));
    $fila([]);
    $fila(['Devoluciones por motivo', 'Piezas']);
    foreach (devoluciones_por_motivo($r['inicio'], $r['fin']) as $x) $fila([$x['motivo'], $x['piezas']]);
    $fila([]);
    $fila(['Vendedor', 'Ventas', 'Piezas']);
    foreach (vendedores_periodo($r['inicio'], $r['fin']) as $x) $fila([$x['nombre'], $x['ventas'], $x['piezas']]);
    $fila([]);
    $fila(['Trabajador', 'Vendió', 'Surtió']);
    foreach (productividad_periodo($r['inicio'], $r['fin']) as $x) $fila([$x['nombre'], $x['vendio'], $x['surtio']]);
    exit;
}
