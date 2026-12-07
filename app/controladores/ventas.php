<?php
declare(strict_types=1);

/* ---------- Pedidos (antes "Salidas") · ?p=salidas (5.4) ----------
   "Revisa en la puerta que salga únicamente lo que está en la venta."
   La lógica vive en app/ventas.php; aquí solo pantallas, permisos y formularios. */

const PESTANAS_VENTAS = [
    'pendiente_surtir' => 'Por surtir',
    'surtida' => 'Por empacar',
    'empacada' => 'Por entregar',
    'despachada' => 'Entregados',
    'cancelada' => 'Cancelados',
];

function exigir_ver_ventas(): void
{
    if (!usuario()) redirigir('?p=login');
    if (!puede_alguno('ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar')) exigir('ventas_registrar');
}

/** WHERE de la lista de ventas (pestaña + buscador + filtros). */
function filtros_ventas(string $estado): array
{
    $w = ['v.estado = ?'];
    $par = [$estado];
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $like = patron_like($q);
        $w[] = '(v.folio LIKE ? OR v.numero_venta LIKE ? OR v.telefono LIKE ? OR v.guia LIKE ?
                 OR EXISTS (SELECT 1 FROM venta_partidas vp JOIN productos p ON p.id = vp.producto_id
                             WHERE vp.venta_id = v.id AND (p.nombre LIKE ? OR p.sku LIKE ?
                                   OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo = ?))))';
        array_push($par, $like, $like, $like, $like, $like, $like, limpiar_codigo($q));
    }
    foreach (['canal' => 'v.canal_id', 'cuenta_ml' => 'v.cuenta_ml_id', 'vendedor' => 'v.vendedor_id', 'surtidor' => 'v.surtidor_id'] as $k => $col) {
        $id = entero($_GET[$k] ?? 0);
        if ($id > 0) { $w[] = "$col = ?"; $par[] = $id; }
    }
    // Entregados sin las 6 fotos de evidencia (bajada + empaque). Full no se empaca aquí.
    if (($_GET['evidencia'] ?? '') === 'incompleta') $w[] = 'v.es_full = 0 AND ' . SQL_EVIDENCIA_INCOMPLETA;
    $desde = fecha_get('desde', '');
    $hasta = fecha_get('hasta', '');
    if ($desde !== '') { $w[] = 'v.fecha_venta >= ?'; $par[] = $desde; }
    if ($hasta !== '') { $w[] = 'v.fecha_venta <= ?'; $par[] = $hasta; }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pagina_salidas(string $metodo): void
{
    exigir_ver_ventas();
    $estado = is_string($_GET['estado'] ?? null) && isset(PESTANAS_VENTAS[$_GET['estado']]) ? $_GET['estado'] : 'pendiente_surtir';

    // Acción masiva: marcar empacadas
    if ($metodo === 'POST') {
        exigir('ventas_empacar_despachar');
        $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
        $ok = 0;
        $errores = [];
        foreach ($ids as $id) {
            try { marcar_empacada($id, usuario()); $ok++; }
            catch (Throwable $ex) { $errores[] = mensaje_error($ex); }
        }
        if ($ok) flash("$ok venta(s) marcadas como empacadas.");
        if ($errores) flash(implode(' ', array_unique($errores)), 'error');
        if (!$ids) flash('Marca al menos una venta.', 'aviso');
        redirigir('?p=salidas&estado=' . $estado);
    }

    [$w, $par, $desde, $hasta] = filtros_ventas($estado);
    if (($_GET['csv'] ?? '') === '1') exportar_ventas($w, $par, $estado);
    // Por surtir, por empacar y por entregar: primero lo que sale antes (hora máxima de despacho de ML).
    $urgencia = in_array($estado, ['pendiente_surtir', 'surtida', 'empacada'], true);
    $pg = paginar("SELECT COUNT(*) FROM ventas v WHERE $w", SQL_VENTA . " WHERE $w ORDER BY " . ($urgencia ? 'v.fecha_limite_despacho IS NULL, v.fecha_limite_despacho, v.id' : 'v.id DESC'), $par, 15);
    // Renglones "30 × Audífonos" de las ventas de la página, en una sola consulta.
    $partidas = [];
    if ($pg['filas']) {
        $ids = implode(',', array_map(fn($v) => (int)$v['id'], $pg['filas']));
        foreach (filas("SELECT vp.venta_id, vp.cantidad, vp.sku_externo, p.nombre FROM venta_partidas vp
                          LEFT JOIN productos p ON p.id = vp.producto_id WHERE vp.venta_id IN ($ids) ORDER BY vp.id") as $r) {
            $partidas[(int)$r['venta_id']][] = $r;
        }
    }
    $contadores = [];
    foreach (filas("SELECT estado, COUNT(*) n FROM ventas WHERE estado IN ('pendiente_surtir','surtida','empacada') GROUP BY estado") as $r) {
        $contadores[$r['estado']] = (int)$r['n'];
    }
    vista('salidas', [
        'titulo' => 'Pedidos',
        'estado' => $estado,
        'pg' => $pg,
        'partidas' => $partidas,
        'evidencia' => conteo_evidencias(array_column($pg['filas'], 'id')),
        'envios_ml' => conteo_envios_ml(array_column($pg['filas'], 'id')),
        'contadores' => $contadores,
        'guias_listas' => puede('ventas_empacar_despachar') ? count(ventas_con_guia(['solo_nuevas' => true], 999)) : 0,
        'desde' => $desde,
        'hasta' => $hasta,
        'filtros' => array_merge([
            ['nombre' => 'canal', 'etiqueta' => 'Canal', 'opciones' => todos_lista('canal')],
            ['nombre' => 'cuenta_ml', 'etiqueta' => 'Cuenta de Mercado Libre', 'opciones' => todos_lista('cuenta_ml')],
            ['nombre' => 'vendedor', 'etiqueta' => 'Vendedor', 'opciones' => todos_lista('trabajador')],
            ['nombre' => 'surtidor', 'etiqueta' => 'Quién saca', 'opciones' => todos_lista('trabajador')],
            ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => $desde],
            ['nombre' => 'hasta', 'etiqueta' => 'Hasta', 'tipo' => 'fecha', 'valor' => $hasta],
        ], $estado === 'despachada' ? [['nombre' => 'evidencia', 'etiqueta' => 'Evidencia', 'opciones' => ['incompleta' => 'Sin evidencia completa']]] : []),
    ]);
}

/* ---------- Registrar / editar ---------- */

function opciones_formulario_venta(?array $v): array
{
    return [
        'trabajadores' => opciones_lista('trabajador', $v ? (int)$v['vendedor_id'] : null) + ($v && $v['surtidor_id'] ? opciones_lista('trabajador', (int)$v['surtidor_id']) : []),
        'canales' => canales_activos($v ? (int)$v['canal_id'] : null),
        'cuentas_ml' => opciones_lista('cuenta_ml', $v ? (int)$v['cuenta_ml_id'] : null),
        'cuentas_pago' => opciones_cuentas_pago($v ? (int)$v['cuenta_pago_id'] : null),
        'lineas_venta' => opciones_lineas_venta($v ? (int)($v['linea_venta_id'] ?? 0) : null),
    ];
}

/**
 * Productos de la venta para pintar el formulario (al editar o si hubo error).
 * $propias: lo que esta misma venta ya tiene apartado; al editar se suma al disponible.
 */
function productos_para_formulario(array $partidas, array $propias = []): array
{
    $out = [];
    foreach ($partidas as $pid => $cant) {
        $p = producto((int)$pid);
        if (!$p) continue;
        $a = api_producto($p) + ['cantidad' => (int)$cant];
        if (!$p['es_kit']) $a['disponible'] += (int)($propias[(int)$pid] ?? 0);
        $out[] = $a;
    }
    return $out;
}

function pagina_venta_nueva(string $metodo): void
{
    exigir('ventas_registrar');
    $form = ['fecha_venta' => date('Y-m-d'), 'vendedor_id' => trabajador_de_usuario((int)usuario()['id'])];
    $productos = [];
    $error = null;
    if ($metodo === 'POST') {
        $form = $_POST;
        try {
            $partidas = partidas_de_formulario($_POST);
            $productos = productos_para_formulario($partidas);
            $d = datos_venta_de_formulario($_POST, null);
            $id = registrar_venta($d, $partidas, (int)usuario()['id'], id_cliente_valido($_POST['id_cliente'] ?? null));
            flash('Venta registrada. Las piezas quedan apartadas hasta que se validen en la puerta.');
            redirigir('?p=venta&id=' . $id);
        } catch (Throwable $ex) {
            $error = mensaje_error($ex);
            if (!$productos) {
                // Si falló la lectura de productos, se vuelven a mostrar los que se pueda.
                $tmp = [];
                foreach ((array)($_POST['partidas'] ?? []) as $pid => $c) if ((int)$pid > 0 && entero($c) > 0) $tmp[(int)$pid] = entero($c);
                $productos = productos_para_formulario($tmp);
            }
        }
    }
    vista('venta_form', [
        'titulo' => 'Registrar venta',
        'venta' => null,
        'form' => $form,
        'productos' => $productos,
        'error' => $error,
        'opciones' => opciones_formulario_venta(null),
    ]);
}

function pagina_venta_editar(string $metodo): void
{
    exigir('ventas_registrar');
    $v = venta(entero($_GET['id'] ?? 0));
    if (!$v) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa venta no existe.']); return; }
    if ($v['es_nota']) redirigir('?p=nota_editar&id=' . $v['id']);   // la nota se edita con sus precios
    if ($v['estado'] !== 'pendiente_surtir') {
        flash('Solo se edita un pedido que está por surtir.', 'error');
        redirigir('?p=venta&id=' . $v['id']);
    }
    $form = $v;
    $partidas = [];
    foreach (partidas_venta((int)$v['id']) as $r) if ($r['producto_id']) $partidas[(int)$r['producto_id']] = (int)$r['cantidad'];
    $propias = array_column(filas('SELECT producto_id, requeridas FROM venta_avance WHERE venta_id = ?', [(int)$v['id']]), 'requeridas', 'producto_id');
    $productos = productos_para_formulario($partidas, $propias);
    $error = null;
    if ($metodo === 'POST') {
        $form = $_POST + ['folio' => $v['folio']];
        try {
            $nuevas = partidas_de_formulario($_POST, (int)$v['id']);
            $productos = productos_para_formulario($nuevas, $propias);
            $d = datos_venta_de_formulario($_POST, $v);
            $avisos = editar_venta((int)$v['id'], $d, $nuevas, (int)usuario()['id']);
            flash('Cambios guardados. Lo apartado se ajustó.');
            foreach ($avisos as $a) flash($a, 'aviso');
            redirigir('?p=venta&id=' . $v['id']);
        } catch (Throwable $ex) {
            $error = mensaje_error($ex);
        }
    }
    vista('venta_form', [
        'titulo' => 'Editar venta ' . $v['folio'],
        'venta' => $v,
        'form' => $form,
        'productos' => $productos,
        'error' => $error,
        'opciones' => opciones_formulario_venta($v),
    ]);
}

/* ---------- Detalle y acciones ---------- */

function pagina_venta(string $metodo): void
{
    exigir_ver_ventas();
    $id = entero($_GET['id'] ?? 0);
    $v = venta($id);
    if (!$v) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa venta no existe.']); return; }

    if ($metodo === 'POST') {
        $u = usuario();
        try {
            switch ((string)($_POST['accion'] ?? '')) {
                case 'confirmar':
                    exigir('ventas_validar');
                    $forzar = isset($_POST['motivo_forzar']) ? (string)$_POST['motivo_forzar'] : null;
                    confirmar_salida_venta($id, $u, $forzar);
                    flash($forzar !== null ? 'Surtido con faltantes: se descontó solo lo escaneado.' : 'Pedido surtido: se descontaron las piezas. Ahora va a Por empacar.');
                    break;
                case 'reiniciar':
                    exigir('ventas_validar');
                    reiniciar_escaneo_venta($id, (int)$u['id']);
                    flash('Escaneo reiniciado.');
                    break;
                case 'empacar':
                    exigir('ventas_empacar_despachar');
                    marcar_empacada($id, $u);
                    flash('Pedido empacado: falta entregarlo a paquetería.');
                    break;
                case 'despachar':
                    exigir('ventas_empacar_despachar');
                    marcar_despachada($id, $u, $_POST['paqueteria_id'] ?? null, (string)($_POST['guia'] ?? ''));
                    flash('Pedido entregado a paquetería.');
                    break;
                case 'pago':
                    exigir('ventas_registrar');
                    $id_cli = isset($_POST['id_cliente']) ? id_cliente_valido($_POST['id_cliente']) : null;
                    $queda = registrar_pago_nota($id, $_POST['importe'] ?? '', $_POST['cuenta_pago_id'] ?? null, $_POST['fecha'] ?? '', (int)$u['id'], (string)($_POST['nota'] ?? ''), $id_cli);
                    flash($queda > 0 ? 'Pago registrado. Saldo: ' . texto_dinero($queda) . '.'
                        : ($v['es_apartado'] ? 'Pago registrado: el apartado quedó liquidado y ya se puede surtir.' : 'Pago registrado: la nota quedó pagada.'));
                    break;
                case 'anular_pago':
                    exigir('ventas_cancelar');
                    anular_pago_nota(entero($_POST['pago_id'] ?? 0), $u, (string)($_POST['motivo'] ?? ''));
                    flash('Pago anulado.');
                    break;
                case 'cancelar':
                    exigir('ventas_cancelar');
                    cancelar_venta($id, $u, (string)($_POST['motivo'] ?? ''));
                    flash('Venta cancelada.' . (in_array($v['estado'], ['surtida', 'empacada'], true) ? ' Las piezas regresaron al inventario.' : ' Lo apartado se liberó.'));
                    break;
                default:
                    throw new RuntimeException('Acción no válida.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=venta&id=' . $id);
    }

    $movs = marcar_revertidos(filas(sql_movimientos() . ' WHERE m.venta_id = ? ORDER BY m.id DESC', [$id]));
    vista('venta', [
        'titulo' => 'Venta ' . $v['folio'],
        'v' => $v,
        'partidas' => partidas_venta($id),
        'avance' => avance_venta($id),
        'envios_ml' => $v['cuenta_ml_id'] ? envios_ml_de_venta($id) : [],
        'movs' => $movs,
        'paqueterias' => opciones_lista('paqueteria'),
        'es_admin' => usuario()['rol'] === 'admin',
        'pagos' => $v['es_nota'] ? pagos_nota($id) : [],
        'totales_nota' => $v['es_nota'] ? totales_nota($v, filas('SELECT cantidad, precio_unitario FROM venta_partidas WHERE venta_id = ?', [$id])) : null,
        'cuentas_pago' => $v['es_nota'] ? opciones_cuentas_pago() : [],
        'sin_turno' => $v['estado'] === 'pendiente_surtir' ? piezas_sin_turno($id) : [],
        // Historial (quién hizo cada cosa en esta venta): solo administradores.
        'historial' => puede('seguridad') ? filas("SELECT b.creado, b.tipo, b.detalle, u.nombre FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id
                                                    WHERE b.entidad = 'venta' AND b.entidad_id = ? ORDER BY b.id DESC", [$id]) : [],
    ]);
}

/** Pantalla de validación en puerta (escanear cada pieza). */
function pagina_venta_validar(string $metodo): void
{
    exigir('ventas_validar');
    $v = venta(entero($_GET['id'] ?? 0));
    if (!$v) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa venta no existe.']); return; }
    if ($v['estado'] !== 'pendiente_surtir') redirigir('?p=venta&id=' . $v['id']);
    vista('venta_validar', [
        'titulo' => 'Validar ' . $v['folio'],
        'v' => $v,
        'avance' => avance_venta((int)$v['id']),
        'es_admin' => usuario()['rol'] === 'admin',
    ]);
}

/** POST ?p=api_venta_escanear · id, codigo, producto_id (si se eligió variante) */
function pagina_api_venta_escanear(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    if (!puede('ventas_validar')) json_respuesta(['error' => 'Tu rol no puede validar ventas.'], 403);
    try {
        $r = escanear_en_venta(entero($_POST['id'] ?? 0), (string)($_POST['codigo'] ?? ''), entero($_POST['producto_id'] ?? 0) ?: null, (int)usuario()['id']);
        json_respuesta($r);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}

/** GET ?p=api_venta_avance&id= · avance actual (para seguir desde otro celular). */
function pagina_api_venta_avance(string $metodo): void
{
    if (!puede('ventas_validar')) json_respuesta(['error' => 'Tu rol no puede validar ventas.'], 403);
    $id = entero($_GET['id'] ?? 0);
    $v = fila('SELECT estado FROM ventas WHERE id = ?', [$id]);
    if (!$v) json_respuesta(['error' => 'Venta no encontrada.'], 404);
    $av = array_map(fn($a) => ['producto_id' => (int)$a['producto_id'], 'escaneadas' => (int)$a['escaneadas'], 'requeridas' => (int)$a['requeridas']], avance_venta($id));
    json_respuesta(['estado' => $v['estado'], 'avance' => $av, 'completa' => venta_completa($id)]);
}

/**
 * Nota de venta imprimible, con formato de factura. En una nota de venta (es_nota) lleva cliente,
 * precios y totales; en las demás ventas solo productos y cantidades (sin precios, como antes).
 */
function pagina_nota_venta(string $metodo): void
{
    exigir_ver_ventas();
    $v = venta(entero($_GET['id'] ?? 0));
    if (!$v) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa venta no existe.']); return; }
    $partidas = partidas_venta((int)$v['id']);
    vista('nota_venta', [
        'titulo' => 'Nota ' . $v['folio'],
        'v' => $v,
        'partidas' => $partidas,
        'con_precios' => (bool)$v['es_nota'],
        'totales' => totales_nota($v, $partidas),
        'datos_empresa' => datos_empresa_nota(),
        'pagos' => $v['es_nota'] ? array_values(array_filter(pagos_nota((int)$v['id']), fn($p) => !$p['anulado'])) : [],
        'empresa' => empresa_nombre(),
        'logo' => logo_empresa(),
        'sin_menu' => true,
        'sin_plantilla' => true,
    ]);
}

/** CSV de ventas con los mismos filtros de la lista: un renglón por producto de cada venta. */
function exportar_ventas(string $w, array $par, string $estado): void
{
    $out = csv_descarga('ventas-' . $estado . '-' . date('Y-m-d') . '.csv',
        ['Folio', 'Estado', 'Dia de venta', 'Canal', 'Cuenta ML', 'Numero de venta', 'Telefono', 'Cuenta de pago', 'Vendedor', 'Saca',
         'Producto', 'SKU', 'Cantidad', 'Registrada', 'Surtido', 'Empacado', 'Entregado', 'Paqueteria', 'Guia', 'Nota']);
    $st = q("SELECT v.*, c.nombre canal, cm.alias cuenta_ml, cp.nombre cuenta_pago, tv.nombre vendedor, ts.nombre surtidor, pq.nombre paqueteria,
                    vp.cantidad, vp.sku_externo, p.nombre producto, p.sku
               FROM ventas v
               JOIN canales_venta c ON c.id = v.canal_id
               LEFT JOIN cuentas_ml cm ON cm.id = v.cuenta_ml_id
               LEFT JOIN cuentas_pago cp ON cp.id = v.cuenta_pago_id
               LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
               LEFT JOIN trabajadores ts ON ts.id = v.surtidor_id
               LEFT JOIN paqueterias pq ON pq.id = v.paqueteria_id
               JOIN venta_partidas vp ON vp.venta_id = v.id
               LEFT JOIN productos p ON p.id = vp.producto_id
              WHERE $w ORDER BY v.id DESC, vp.id", $par);
    while ($r = $st->fetch()) {
        fputcsv($out, array_map('celda_csv', [$r['folio'], etiqueta_estado_venta($r['estado']), $r['fecha_venta'], $r['canal'], $r['cuenta_ml'],
            $r['numero_venta'], $r['telefono'], $r['cuenta_pago'], $r['vendedor'], $r['surtidor'],
            $r['producto'] ?? ('SKU ' . $r['sku_externo'] . ' (sin ligar)'), $r['sku'], $r['cantidad'],
            $r['creado'], $r['validada'], $r['empacada'], $r['despachada'], $r['paqueteria'], $r['guia'], $r['nota']]));
    }
    exit;
}
