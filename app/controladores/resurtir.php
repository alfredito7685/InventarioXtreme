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
        redirigir('?' . http_build_query(array_diff_key($_GET, ['editar' => 1])));
    }

    [$w, $par] = filtros_inventario();
    $w .= ' AND ' . SQL_CONDICION_RESURTIR;
    $desde = 'FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $w";

    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('por-resurtir-' . date('Y-m-d') . '.csv',
            array_merge(['Producto', 'Marca', 'Color', 'Tipo', 'SKU', 'Codigo', 'Ubicacion', 'Proveedor', 'Existencia', 'Apartado', 'Minimo', 'Sugerido', 'Faltan para el minimo'],
                puede('costos') ? ['Costo'] : []));
        $st = q('SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . " codigo, (SELECT pr.nombre FROM proveedores pr WHERE pr.id = p.proveedor_id) proveedor $desde ORDER BY " . SQL_ORDEN_RESURTIR, $par);
        while ($r = $st->fetch()) {
            $sug = ritmo_venta((int)$r['id'], (int)$r['stock'])['sugerido'];
            fputcsv($out, array_map('celda_csv', array_merge([$r['nombre'], $r['marca'], $r['color'], $r['tipo_producto'], $r['sku'], $r['codigo'],
                texto_ubicacion($r['piso'], $r['seccion']), $r['proveedor'], $r['stock'], $r['reservado'], $r['stock_min'], $sug,
                max(0, (int)$r['stock_min'] - (int)$r['stock'])], puede('costos') ? [$r['costo'] ?? ''] : [])));
        }
        exit;
    }

    $pg = paginar("SELECT COUNT(*) $desde", 'SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . " codigo $desde ORDER BY " . SQL_ORDEN_RESURTIR, $par, 25);
    foreach ($pg['filas'] as &$r) $r['sugerido'] = ritmo_venta((int)$r['id'], (int)$r['stock'])['sugerido'];
    unset($r);
    $op = opciones_formulario_producto(null);
    vista('resurtir', [
        'titulo' => 'Por resurtir',
        'pg' => $pg,
        'pedidos' => productos_en_ordenes_abiertas(array_column($pg['filas'], 'id')),
        'editar' => entero($_GET['editar'] ?? 0),
        'filtros' => [
            ['nombre' => 'piso', 'etiqueta' => 'Piso', 'opciones' => array_combine(pisos(), pisos()) ?: []],
            ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => $op['marca']],
            ['nombre' => 'color', 'etiqueta' => 'Color', 'opciones' => $op['color']],
            ['nombre' => 'tipo', 'etiqueta' => 'Tipo', 'opciones' => $op['tipo']],
        ],
    ]);
}
