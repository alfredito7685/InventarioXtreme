<?php
declare(strict_types=1);

/* ---------- Envíos a Full · ?p=full (7.11) ----------
   ?p=full                 envíos (filtros por cuenta y estado) y "Nuevo envío"
   ?p=full&tab=cobertura   publicaciones Full ordenadas por días de cobertura, con "Armar envío"
   ?p=full&tab=retorno     Retorno de Full (entrada por escaneo ligada a la cuenta)
   ?p=full&id=N            el envío: productos, armar sugerido, preparar, escanear, confirmar salida, cancelar, cerrar
   Permisos: full_planear (admin, compras) arma y edita; full_preparar (admin, bodega) aparta, escanea y confirma. */

const PESTANAS_FULL = ['envios' => 'Envíos', 'cobertura' => 'Cobertura en Full', 'retorno' => 'Retorno de Full'];

function pagina_full(string $metodo): void
{
    if (!puede_alguno('full_planear', 'full_preparar')) exigir('full_planear');
    if (!empty($_GET['id'])) { pantalla_envio_full(entero($_GET['id']), $metodo); return; }
    $tab = is_string($_GET['tab'] ?? null) && isset(PESTANAS_FULL[$_GET['tab']]) ? $_GET['tab'] : 'envios';
    if ($tab === 'retorno') { pantalla_retorno_full($metodo); return; }

    if ($metodo === 'POST') {
        try {
            exigir('full_planear');
            $cuenta = entero($_POST['cuenta_ml_id'] ?? 0);
            $id = crear_envio_full($cuenta, usuario());
            if (!empty($_POST['sugerido'])) {
                $s = armar_sugerido_full($cuenta);
                if ($s['cantidades']) guardar_envio_full($id, $s['cantidades'], [], usuario());
                flash(($s['cantidades'] ? 'Envío creado con lo sugerido. Revisa las cantidades.' : 'Envío creado. No había nada sugerido para esa cuenta.')
                    . ($s['avisos'] ? ' ' . implode(' ', $s['avisos']) : ''), $s['avisos'] ? 'error' : 'ok');
            } else {
                flash('Envío creado en borrador. Agrega los productos.');
            }
            redirigir('?p=full&id=' . $id);
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            redirigir('?p=full&tab=' . $tab);
        }
    }

    $cuentas = [];
    foreach (filas("SELECT DISTINCT c.id, c.alias FROM cuentas_ml c JOIN publicaciones pu ON pu.origen = 'ml' AND pu.cuenta_ml_id = c.id AND pu.logistica = 'fulfillment' AND pu.producto_id IS NOT NULL
                     WHERE c.activo = 1 ORDER BY c.alias") as $c) $cuentas[(int)$c['id']] = $c['alias'];
    $datos = ['titulo' => 'Envíos a Full', 'tab' => $tab, 'cuentas' => $cuentas];
    if ($tab === 'cobertura') {
        $cid = entero($_GET['cuenta'] ?? 0);
        $filas = cobertura_full($cid ?: null);
        if (($_GET['solo'] ?? '1') === '1') $filas = array_values(array_filter($filas, fn($r) => $r['alertas']));
        $datos += ['filas' => $filas, 'cuenta' => $cid, 'reabasto' => (int)ajuste_app('dias_reabasto_full', 10), 'objetivo' => (int)ajuste_app('dias_objetivo_full', 30)];
    } else {
        $w = ['1=1'];
        $par = [];
        $cid = entero($_GET['cuenta'] ?? 0);
        if ($cid) { $w[] = 'e.cuenta_ml_id = ?'; $par[] = $cid; }
        $estado = is_string($_GET['estado'] ?? null) && isset(ESTADOS_ENVIO_FULL[$_GET['estado']]) ? $_GET['estado'] : '';
        if ($estado !== '') { $w[] = 'e.estado = ?'; $par[] = $estado; }
        $where = implode(' AND ', $w);
        $datos['pg'] = paginar(
            "SELECT COUNT(*) FROM envios_full e WHERE $where",
            "SELECT e.*, c.alias cuenta, (SELECT SUM(cantidad) FROM envio_full_partidas WHERE envio_full_id = e.id) piezas,
                    (SELECT SUM(recibidas_ml) FROM envio_full_partidas WHERE envio_full_id = e.id) recibidas,
                    (SELECT COUNT(*) FROM envio_full_partidas WHERE envio_full_id = e.id) productos
               FROM envios_full e JOIN cuentas_ml c ON c.id = e.cuenta_ml_id WHERE $where
              ORDER BY FIELD(e.estado, 'preparando', 'borrador', 'con_diferencias', 'enviado', 'recibido_parcial', 'recibido', 'cancelado'), e.id DESC",
            $par, 25
        );
        $datos['filtros'] = [
            ['nombre' => 'cuenta', 'etiqueta' => 'Cuenta', 'opciones' => $cuentas],
            ['nombre' => 'estado', 'etiqueta' => 'Estado', 'opciones' => ESTADOS_ENVIO_FULL],
        ];
    }
    vista('full', $datos);
}

function pantalla_envio_full(int $id, string $metodo): void
{
    $e = envio_full($id);
    if (!$e) { http_response_code(404); vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese envío no existe.']); return; }
    $u = usuario();
    $volver = '?p=full&id=' . $id;
    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        try {
            switch ($accion) {
                case 'guardar':
                    exigir('full_planear');
                    $cant = [];
                    foreach ((array)($_POST['cantidad'] ?? []) as $pid => $n) $cant[(int)$pid] = entero($n);
                    guardar_envio_full($id, $cant, $_POST, $u);
                    flash('Envío guardado.');
                    break;
                case 'agregar':
                    exigir('full_planear');
                    $pid = entero($_POST['producto_id'] ?? 0);
                    $ya = (int)valor('SELECT cantidad FROM envio_full_partidas WHERE envio_full_id = ? AND producto_id = ?', [$id, $pid]);
                    guardar_envio_full($id, [$pid => $ya + max(1, entero($_POST['cantidad'] ?? 1, 1))], ['inbound_ml' => $e['inbound_ml'], 'fecha_cita' => $e['fecha_cita'], 'nota' => $e['nota']], $u);
                    flash('Producto agregado.');
                    break;
                case 'sugerido':
                    exigir('full_planear');
                    $s = armar_sugerido_full((int)$e['cuenta_ml_id']);
                    $ya = [];
                    foreach (filas('SELECT producto_id, cantidad FROM envio_full_partidas WHERE envio_full_id = ?', [$id]) as $r) $ya[(int)$r['producto_id']] = (int)$r['cantidad'];
                    $nuevas = array_diff_key($s['cantidades'], $ya);
                    if ($nuevas) guardar_envio_full($id, $nuevas, ['inbound_ml' => $e['inbound_ml'], 'fecha_cita' => $e['fecha_cita'], 'nota' => $e['nota']], $u);
                    flash(($nuevas ? count($nuevas) . ' productos agregados con lo sugerido.' : 'No había nada más que sugerir para esta cuenta.') . ($s['avisos'] ? ' ' . implode(' ', $s['avisos']) : ''), $s['avisos'] ? 'error' : 'ok');
                    break;
                case 'preparar':
                    exigir('full_preparar');
                    preparar_envio_full($id, $u);
                    flash('Listo: las piezas quedaron apartadas. Escanéalas al empacar.');
                    break;
                case 'escanear':
                    exigir('full_preparar');
                    $r = escanear_envio_full($id, trim((string)($_POST['codigo'] ?? '')));
                    flash("✓ {$r['nombre']}: {$r['escaneadas']} de {$r['cantidad']}");
                    break;
                case 'reiniciar':
                    exigir('full_preparar');
                    reiniciar_escaneo_full($id, $u);
                    flash('Escaneo reiniciado.');
                    break;
                case 'confirmar':
                    exigir('full_preparar');
                    confirmar_salida_full($id, $u);
                    flash('Salida a Full confirmada: las piezas salieron de bodega y quedan en tránsito.');
                    break;
                case 'cancelar':
                    if (!puede_alguno('full_planear', 'full_preparar')) exigir('full_planear');
                    cancelar_envio_full($id, $u);
                    flash('Envío cancelado.' . ($e['estado'] === 'preparando' ? ' Se liberó lo apartado.' : ''));
                    break;
                case 'cerrar':
                    cerrar_envio_full($id, (string)($_POST['motivo'] ?? ''), $u);
                    flash('Envío cerrado.');
                    break;
                default:
                    throw new RuntimeException('Acción no válida.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir($volver . ($accion === 'escanear' ? '#escanear' : ''));
    }

    $buscado = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $resultados = [];
    if ($buscado !== '' && in_array($e['estado'], ['borrador', 'preparando'], true)) {
        foreach (buscar_productos($buscado, 20) as $p) {
            $pub = publicacion_full((int)$e['cuenta_ml_id'], (int)$p['id']);
            $resultados[] = $p + ['tiene_full' => (bool)$pub];
        }
    }
    $partidas = partidas_envio_full($id);
    $cob = [];
    foreach (cobertura_full((int)$e['cuenta_ml_id']) as $r) $cob[(int)$r['producto_id']] = $r;
    vista('full_envio', [
        'titulo' => 'Envío ' . $e['folio'],
        'e' => $e,
        'partidas' => $partidas,
        'cobertura' => $cob,
        'buscado' => $buscado,
        'resultados' => $resultados,
    ]);
}

/** Retorno de Full: una lista de escaneo en la sesión y luego "Registrar retorno". */
function pantalla_retorno_full(string $metodo): void
{
    exigir('full_preparar');
    $lista = &$_SESSION['retorno_full'];
    $lista = is_array($lista) ? $lista : [];
    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        try {
            if ($accion === 'escanear' || $accion === 'agregar') {
                $p = $accion === 'agregar' ? producto(entero($_POST['producto_id'] ?? 0)) : (buscar_por_codigo(trim((string)($_POST['codigo'] ?? '')))[0] ?? null);
                if (!$p || !$p['activo']) throw new RuntimeException('Ese código no es de ningún producto activo.');
                $lista[(int)$p['id']] = ($lista[(int)$p['id']] ?? 0) + max(1, entero($_POST['cantidad'] ?? 1, 1));
                flash('✓ ' . $p['nombre'] . ': ' . $lista[(int)$p['id']]);
            } elseif ($accion === 'quitar') {
                unset($lista[entero($_POST['producto_id'] ?? 0)]);
            } elseif ($accion === 'registrar') {
                $movs = registrar_retorno_full(entero($_POST['cuenta_ml_id'] ?? 0), $lista, (string)($_POST['motivo'] ?? ''), usuario(), id_cliente_valido($_POST['id_cliente'] ?? null));
                $lista = [];
                flash('Retorno de Full registrado: ' . array_sum(array_column($movs, 'cantidad')) . ' piezas entraron a bodega.');
            } elseif ($accion === 'limpiar') {
                $lista = [];
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=full&tab=retorno');
    }
    $productos = [];
    foreach ($lista as $pid => $n) if ($p = producto((int)$pid)) $productos[] = $p + ['cantidad' => $n];
    $cuentas = [];
    foreach (filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias') as $c) $cuentas[(int)$c['id']] = $c['alias'];
    vista('full', ['titulo' => 'Retorno de Full', 'tab' => 'retorno', 'cuentas' => $cuentas, 'productos' => $productos,
                   'buscado' => is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '',
                   'resultados' => is_string($_GET['q'] ?? null) && trim($_GET['q']) !== '' ? buscar_productos(trim($_GET['q']), 15) : []]);
}

/* ---------- Full · Por modelo (SKU) · ?p=full_sku ----------
   ?p=full_sku           modelos con publicaciones en ML (los que más se venden primero), escanear o buscar
   ?p=full_sku&id=N      el modelo por cuenta: publicaciones, Full, en camino, ventas, mínimos y cuánto enviar
   ?p=full_sku&csv=1     las estimaciones de todos los modelos, por cuenta */

function pagina_full_sku(string $metodo): void
{
    if (!puede_alguno('full_planear', 'full_preparar')) exigir('full_planear');
    $id = entero($_GET['id'] ?? 0);

    if ($metodo === 'POST') {
        $p = $id ? fila('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [$id]) : null;
        try {
            if (!$p) throw new RuntimeException('Producto no encontrado.');
            $accion = (string)($_POST['accion'] ?? '');
            if ($accion === 'minimos') {
                exigir('full_planear');
                $cuenta = entero($_POST['cuenta'] ?? 0) ?: null;
                $n = aplicar_minimos_full($p, usuario(), $cuenta);
                flash($n ? "Mínimo en Full aplicado en $n publicación(es)." : 'Los mínimos ya estaban como los sugeridos.');
            } elseif ($accion === 'minimo_general') {
                exigir('editar_producto');
                $nuevo = analisis_modelo($p)['minimo_general'] ?: null;
                if ((string)$p['stock_min'] !== (string)$nuevo) {
                    q('UPDATE productos SET stock_min = ? WHERE id = ?', [$nuevo, $id]);
                    bitacora('producto_cambio', usuario()['nombre'] . " cambió el mínimo de bodega de {$p['nombre']} "
                        . antes_despues($p['stock_min'] ?? 'sin aviso', $nuevo ?? 'sin aviso') . ' (desde Full · Por modelo)', 'producto', $id);
                }
                flash('Mínimo de bodega: ' . ($nuevo ?? 'sin aviso') . '.');
            } elseif ($accion === 'actualizar') {
                exigir('full_planear');
                $leidas = 0;
                foreach (array_map('intval', array_column(filas("SELECT DISTINCT cuenta_ml_id FROM publicaciones WHERE origen = 'ml' AND producto_id = ? AND logistica = 'fulfillment'", [$id]), 'cuenta_ml_id')) as $cid) {
                    $leidas += (int)(ml_actualizar_stock_full(15.0, $cid)['leidas'] ?? 0);
                }
                flash($leidas ? "Se leyó el stock de Full de Mercado Libre ($leidas publicaciones)." : 'No se pudo leer de Mercado Libre: revisa que las cuentas estén conectadas en Integraciones.', $leidas ? 'ok' : 'error');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=full_sku&id=' . $id);
    }

    // Escanear o buscar: un solo resultado abre su análisis.
    $q = trim(is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '');
    if (!$id && $q !== '') {
        $hallados = modelo_por_codigo($q);
        if (count($hallados) === 1) redirigir('?p=full_sku&id=' . (int)$hallados[0]['id']);
    }

    if ($id) {
        $p = fila('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [$id]);
        if (!$p) { http_response_code(404); vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }
        vista('full_sku', ['titulo' => 'Full · ' . $p['nombre'], 'p' => $p, 'a' => analisis_modelo($p)]);
        return;
    }

    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('full-por-modelo-' . date('Y-m-d') . '.csv', ['Producto', 'SKU', 'Disponible en bodega', 'Minimo de bodega', 'Minimo de bodega sugerido',
            'Cuenta', 'Publicaciones', 'En Full', 'En camino', 'Vendidas 30 dias', 'De Full 30 dias', 'Dias de cobertura', 'Minimo en Full', 'Minimo en Full sugerido', 'Enviar']);
        foreach (filas('SELECT DISTINCT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . "
                         JOIN publicaciones pu ON pu.producto_id = p.id AND pu.origen = 'ml' WHERE p.activo = 1 ORDER BY p.nombre LIMIT 3000") as $p) {
            $a = analisis_modelo($p);
            foreach ($a['cuentas'] as $c) {
                fputcsv($out, array_map('celda_csv', [$p['nombre'], $p['sku'], $a['bolsas']['disponible'], $p['stock_min'] ?? '', $a['minimo_general'],
                    $c['alias'], implode(' ', array_column($c['pubs'], 'externo_id')), $c['es_full'] ? $c['full'] : '', $c['transito'] ?: '',
                    $c['v30'], $c['f30'], $c['dias'] === null ? '' : (int)floor($c['dias']), $c['minimo_full'] ?? '', $c['minimo_sugerido'] ?? '', $c['enviar'] ?: '']));
            }
        }
        exit;
    }

    // Lista: modelos con publicaciones en ML, los más vendidos en ML primero.
    $w = "p.activo = 1 AND EXISTS (SELECT 1 FROM publicaciones pu WHERE pu.producto_id = p.id AND pu.origen = 'ml')";
    $par = [];
    if ($q !== '') {
        $like = patron_like($q);
        $w .= ' AND (p.nombre LIKE ? OR p.sku LIKE ? OR EXISTS (SELECT 1 FROM publicaciones pu2 WHERE pu2.producto_id = p.id AND (pu2.externo_id LIKE ? OR pu2.titulo LIKE ?)))';
        array_push($par, $like, $like, $like, $like);
    }
    $solo_full = ($_GET['ver'] ?? '') === 'full';
    if ($solo_full) $w .= " AND EXISTS (SELECT 1 FROM publicaciones pf WHERE pf.producto_id = p.id AND pf.origen = 'ml' AND pf.logistica = 'fulfillment')";
    $vendidas = "(SELECT COALESCE(SUM(vp.cantidad), 0) FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id
                   WHERE vp.producto_id = p.id AND v.cuenta_ml_id IS NOT NULL AND v.estado <> 'cancelada' AND v.fecha_venta >= CURDATE() - INTERVAL 30 DAY)";
    $pg = paginar("SELECT COUNT(*) FROM productos p WHERE $w",
        'SELECT ' . SQL_PRODUCTO_CAMPOS . ", $vendidas v30 FROM productos p" . SQL_PRODUCTO_UNIONES . " WHERE $w ORDER BY v30 DESC, p.nombre", $par, 20);
    foreach ($pg['filas'] as &$r) $r['a'] = analisis_modelo($r);
    unset($r);
    vista('full_modelos', ['titulo' => 'Full · Por modelo', 'pg' => $pg, 'q' => $q, 'solo_full' => $solo_full,
        'hallados' => $q !== '' ? count($pg['filas']) : null]);
}
