<?php
declare(strict_types=1);

/* ---------- Órdenes de compra · ?p=compras (5.14) ----------
   ?p=compras            lista con filtros
   ?p=compras&armar=1    armar desde Por resurtir (agrupa por proveedor y propone cantidades)
   ?p=compras&id=N       detalle: editar el borrador, enviar, cancelar, imprimir y exportar
   La recepción se hace en Entradas eligiendo la orden. */

function pagina_compras(string $metodo): void
{
    exigir('compras');
    if (!empty($_GET['armar'])) { pantalla_armar_orden($metodo); return; }
    if (!empty($_GET['id'])) { pantalla_orden_compra(entero($_GET['id']), $metodo); return; }

    $w = ['1=1'];
    $par = [];
    $estado = is_string($_GET['estado'] ?? null) && isset(ESTADOS_ORDEN[$_GET['estado']]) ? $_GET['estado'] : '';
    if ($estado !== '') { $w[] = 'o.estado = ?'; $par[] = $estado; }
    $prov = entero($_GET['proveedor'] ?? 0);
    if ($prov) { $w[] = 'o.proveedor_id = ?'; $par[] = $prov; }
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $num = (int)preg_replace('/\D/', '', $q);
        $w[] = '(o.id = ? OR EXISTS (SELECT 1 FROM orden_compra_partidas op JOIN productos p ON p.id = op.producto_id
                                      WHERE op.orden_id = o.id AND (p.nombre LIKE ? OR p.sku LIKE ?)))';
        array_push($par, $num, patron_like($q), patron_like($q));
    }
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM ordenes_compra o WHERE $where",
        "SELECT o.*, pr.nombre proveedor, u.nombre creada_por_nombre,
                (SELECT COUNT(*) FROM orden_compra_partidas op WHERE op.orden_id = o.id) productos,
                (SELECT COALESCE(SUM(op.cantidad), 0) FROM orden_compra_partidas op WHERE op.orden_id = o.id) piezas,
                (SELECT COALESCE(SUM(m.cantidad), 0) FROM movimientos m WHERE m.orden_compra_id = o.id AND m.tipo = 'entrada') recibidas,
                (SELECT SUM(op.cantidad * op.costo_unitario) FROM orden_compra_partidas op WHERE op.orden_id = o.id) total
           FROM ordenes_compra o LEFT JOIN proveedores pr ON pr.id = o.proveedor_id JOIN usuarios u ON u.id = o.creada_por
          WHERE $where ORDER BY o.id DESC",
        $par, 25
    );
    vista('compras', [
        'titulo' => 'Órdenes de compra',
        'pg' => $pg,
        'filtros' => [
            ['nombre' => 'estado', 'etiqueta' => 'Estado', 'opciones' => ESTADOS_ORDEN],
            ['nombre' => 'proveedor', 'etiqueta' => 'Proveedor', 'opciones' => todos_lista('proveedor')],
        ],
    ]);
}

/** Armar orden: productos por resurtir agrupados por proveedor, con la cantidad propuesta. */
function pantalla_armar_orden(string $metodo): void
{
    if ($metodo === 'POST') {
        try {
            $renglones = [];
            $incluir = array_flip(array_map('intval', (array)($_POST['incluir'] ?? [])));
            foreach ((array)($_POST['cantidad'] ?? []) as $pid => $cant) {
                if (isset($incluir[(int)$pid])) $renglones[(int)$pid] = entero($cant);
            }
            $ids = armar_ordenes_compra($renglones, (int)usuario()['id']);
            flash(count($ids) === 1 ? 'Orden ' . folio_orden($ids[0]) . ' creada en borrador. Revísala y márcala como enviada.'
                : count($ids) . ' órdenes creadas en borrador, una por proveedor: ' . implode(', ', array_map('folio_orden', $ids)) . '.');
            redirigir(count($ids) === 1 ? '?p=compras&id=' . $ids[0] : '?p=compras&estado=borrador');
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            redirigir('?p=compras&armar=1');
        }
    }

    $rows = filas('SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . ' codigo, pr.nombre proveedor
                     FROM productos p' . SQL_PRODUCTO_UNIONES . ' LEFT JOIN proveedores pr ON pr.id = p.proveedor_id
                    WHERE ' . SQL_CONDICION_RESURTIR . ' ORDER BY pr.nombre IS NULL, pr.nombre, ' . SQL_ORDEN_RESURTIR . ' LIMIT 500');
    $pedidos = productos_en_ordenes_abiertas(array_column($rows, 'id'));
    $grupos = [];
    foreach ($rows as $r) {
        $r['propuesta'] = cantidad_propuesta($r);
        $r['pedido_en'] = $pedidos[(int)$r['id']] ?? null;
        $grupos[$r['proveedor'] ?? ''][] = $r;
    }
    vista('orden_armar', ['titulo' => 'Armar orden de compra', 'grupos' => $grupos, 'total' => count($rows)]);
}

function pantalla_orden_compra(int $id, string $metodo): void
{
    $o = orden_compra($id);
    if (!$o) {
        http_response_code(404);
        vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa orden de compra no existe.']);
        return;
    }
    $folio = folio_orden($id);
    $quien = usuario();

    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $o = fila('SELECT * FROM ordenes_compra WHERE id = ? FOR UPDATE', [$id]);
            switch ($accion) {
                case 'guardar':
                    if ($o['estado'] !== 'borrador') throw new RuntimeException('Solo se edita una orden en borrador.');
                    $cambios = guardar_borrador_orden($o, $_POST);
                    if ($cambios) bitacora('compra', "{$quien['nombre']} cambió la orden $folio: " . implode('; ', $cambios), 'orden_compra', $id);
                    flash($cambios ? 'Cambios guardados.' : 'No había cambios.');
                    break;
                case 'enviar':
                    if ($o['estado'] !== 'borrador') throw new RuntimeException('Esta orden ya se había enviado.');
                    if (!valor('SELECT COUNT(*) FROM orden_compra_partidas WHERE orden_id = ?', [$id])) throw new RuntimeException('La orden no tiene productos.');
                    q("UPDATE ordenes_compra SET estado = 'enviada', enviada = NOW() WHERE id = ?", [$id]);
                    bitacora('compra', "{$quien['nombre']} marcó como enviada la orden $folio", 'orden_compra', $id);
                    flash("Orden $folio enviada. Cuando llegue la mercancía, recíbela en Entradas eligiendo esta orden.");
                    break;
                case 'cancelar':
                    if (!in_array($o['estado'], ['borrador', 'enviada', 'recibida_parcial'], true)) throw new RuntimeException('Esta orden ya no se puede cancelar.');
                    $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 200);
                    if ($o['estado'] !== 'borrador' && $motivo === '') throw new RuntimeException('Escribe por qué se cancela.');
                    q("UPDATE ordenes_compra SET estado = 'cancelada', cancelada = NOW(), cancelada_por = ?, nota = TRIM(CONCAT(COALESCE(nota, ''), ?)) WHERE id = ?",
                        [$quien['id'], $motivo !== '' ? ' · Cancelada: ' . $motivo : '', $id]);
                    bitacora('compra', "{$quien['nombre']} canceló la orden $folio" . ($o['estado'] === 'recibida_parcial' ? ' (lo que faltaba por llegar)' : '')
                        . ($motivo !== '' ? ". Motivo: $motivo" : ''), 'orden_compra', $id);
                    flash($o['estado'] === 'recibida_parcial' ? "Orden $folio cancelada: lo que ya llegó se queda en el inventario." : "Orden $folio cancelada.");
                    break;
                default:
                    throw new RuntimeException('Acción no válida.');
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=compras&id=' . $id);
    }

    $partidas = partidas_orden($id);
    if (($_GET['csv'] ?? '') === '1') exportar_orden($o, $partidas);
    $entradas = filas(sql_movimientos() . ' WHERE m.orden_compra_id = ? ORDER BY m.id DESC LIMIT 200', [$id]);
    vista('orden_compra', [
        'titulo' => $folio,
        'o' => $o,
        'folio' => $folio,
        'partidas' => $partidas,
        'totales' => total_orden($partidas),
        'entradas' => marcar_revertidos($entradas),
        'proveedores' => opciones_proveedores($o['proveedor_id'] ? (int)$o['proveedor_id'] : null),
    ]);
}

/** Guarda cantidades, costos, proveedor y nota de un borrador. Cantidad 0 quita el renglón. Regresa los cambios. */
function guardar_borrador_orden(array $o, array $post): array
{
    $id = (int)$o['id'];
    $cambios = [];
    $prov = id_lista_valido($post['proveedor_id'] ?? '', 'proveedor', $o['proveedor_id'] ? (int)$o['proveedor_id'] : null, false, 'un proveedor');
    if ((int)$o['proveedor_id'] !== (int)$prov) {
        $nom = fn($x) => $x ? (string)valor('SELECT nombre FROM proveedores WHERE id = ?', [$x]) : 'sin proveedor';
        $cambios[] = 'proveedor ' . antes_despues($nom($o['proveedor_id']), $nom($prov));
    }
    $nota = mb_substr(trim((string)($post['nota'] ?? '')), 0, 255);
    if ((string)$o['nota'] !== $nota) $cambios[] = 'nota ' . antes_despues($o['nota'], $nota);
    q('UPDATE ordenes_compra SET proveedor_id = ?, nota = ? WHERE id = ?', [$prov, $nota !== '' ? $nota : null, $id]);

    $cant = (array)($post['cantidad'] ?? []);
    $costo = (array)($post['costo'] ?? []);
    foreach (partidas_orden($id) as $x) {
        $pid = (int)$x['producto_id'];
        if (!array_key_exists($pid, $cant)) continue;
        $n = entero($cant[$pid], -1);
        if ($n < 0 || $n > 100000) throw new RuntimeException("Revisa la cantidad de {$x['nombre']}.");
        if ($n === 0) {
            q('DELETE FROM orden_compra_partidas WHERE id = ?', [$x['id']]);
            $cambios[] = "quitó {$x['nombre']}";
            continue;
        }
        $c = dinero_de_formulario($costo[$pid] ?? '', "Costo de {$x['nombre']}");
        if ($n !== (int)$x['cantidad']) $cambios[] = "{$x['nombre']}: cantidad de {$x['cantidad']} a $n";
        if ((string)$c !== (string)$x['costo_unitario']) $cambios[] = "{$x['nombre']}: costo " . antes_despues($x['costo_unitario'], $c);
        q('UPDATE orden_compra_partidas SET cantidad = ?, costo_unitario = ? WHERE id = ?', [$n, $c, $x['id']]);
    }
    return $cambios;
}

/** CSV de una orden (para mandarla al proveedor o abrirla en Excel). */
function exportar_orden(array $o, array $partidas): void
{
    $out = csv_descarga(folio_orden((int)$o['id']) . '.csv', ['Orden de compra', folio_orden((int)$o['id'])]);
    fputcsv($out, array_map('celda_csv', ['Proveedor', $o['proveedor'] ?? 'Sin proveedor']));
    fputcsv($out, array_map('celda_csv', ['Estado', ESTADOS_ORDEN[$o['estado']]]));
    fputcsv($out, array_map('celda_csv', ['Fecha', date('d/m/Y', strtotime($o['creada']))]));
    if ($o['nota']) fputcsv($out, array_map('celda_csv', ['Nota', $o['nota']]));
    fputcsv($out, []);
    fputcsv($out, ['Producto', 'SKU', 'Codigo', 'Cantidad', 'Costo unitario', 'Importe', 'Recibido']);
    foreach ($partidas as $x) {
        fputcsv($out, array_map('celda_csv', [$x['nombre'], $x['sku'], $x['codigo'], $x['cantidad'],
            $x['costo_unitario'] ?? '', $x['costo_unitario'] !== null ? number_format((float)$x['costo_unitario'] * (int)$x['cantidad'], 2, '.', '') : '',
            $x['recibido']]));
    }
    $t = total_orden($partidas);
    fputcsv($out, ['', '', '', '', 'Total', number_format($t['total'], 2, '.', '')]);
    exit;
}

/** GET ?p=api_orden_compra&id= · en Entradas: lo que falta por llegar de una orden. */
function pagina_api_orden_compra(string $metodo): void
{
    if (!puede('entrada')) json_respuesta(['error' => 'Sin permiso.'], 403);
    $o = orden_compra(entero($_GET['id'] ?? 0));
    if (!$o) json_respuesta(['error' => 'Esa orden no existe.'], 404);
    $partidas = [];
    foreach (partidas_orden((int)$o['id']) as $x) {
        $partidas[] = ['producto_id' => (int)$x['producto_id'], 'nombre' => $x['nombre'], 'codigo' => $x['codigo'],
                       'pedido' => (int)$x['cantidad'], 'recibido' => (int)$x['recibido']];
    }
    json_respuesta(['orden' => [
        'id' => (int)$o['id'], 'folio' => folio_orden((int)$o['id']), 'estado' => ESTADOS_ORDEN[$o['estado']],
        'abierta' => in_array($o['estado'], ESTADOS_ORDEN_ABIERTA, true), 'proveedor' => $o['proveedor'] ?? 'Sin proveedor',
    ], 'partidas' => $partidas]);
}
