<?php
declare(strict_types=1);

/* ---------- Notas de venta · ?p=notas (migración 007) ----------
   ?p=notas              lista de notas con búsqueda y filtro por estado
   ?p=notas&tab=apartados  apartados sin surtir: cuánto falta liquidar y si ya llegó el producto
   ?p=notas&tab=resumen  ventas y pagos por vendedor, teléfono de venta y tarjeta en un periodo (&csv=1 para Excel)
   ?p=nota_nueva         crear: cliente, productos con precio, condiciones, envío, descuento, IVA, anticipo
   ?p=nota_editar&id=N   editar mientras está pendiente de surtir (igual que una venta)
   ?p=clientes           catálogo de clientes
   La nota es una venta con folio N-: su ficha, validación, surtido y despacho son los de ?p=venta.
   Son las ventas de WhatsApp: ese canal viene elegido y el teléfono sale del cliente si no se escribe.
   Se imprime en ?p=nota_venta&id=N. */

function pagina_notas(string $metodo): void
{
    exigir('ventas_registrar');
    if (($_GET['tab'] ?? '') === 'resumen') { pantalla_resumen_notas(); return; }
    if (($_GET['tab'] ?? '') === 'apartados') {
        vista('notas_apartados', ['titulo' => 'Apartados', 'apartados' => apartados_abiertos()]);
        return;
    }
    $w = ['v.es_nota = 1'];
    $par = [];
    $estado = is_string($_GET['estado'] ?? null) && isset(ESTADOS_VENTA[$_GET['estado']]) ? $_GET['estado'] : '';
    if ($estado !== '') { $w[] = 'v.estado = ?'; $par[] = $estado; }
    $cli = entero($_GET['cliente'] ?? 0);
    if ($cli) { $w[] = 'v.cliente_id = ?'; $par[] = $cli; }
    $reg = entero($_GET['registro'] ?? 0);
    if ($reg) { $w[] = 'v.registrada_por = ?'; $par[] = $reg; }
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $w[] = '(v.folio LIKE ? OR c.nombre LIKE ? OR c.rfc LIKE ?)';
        array_push($par, patron_like($q), patron_like($q), patron_like($q));
    }
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM ventas v LEFT JOIN clientes c ON c.id = v.cliente_id WHERE $where",
        "SELECT v.id, v.folio, v.estado, v.es_apartado, v.fecha_venta, v.condiciones, v.costo_envio, v.descuento, v.iva_tasa, v.anticipo,
                c.nombre cliente, tv.nombre vendedor, ur.nombre registro, uc.nombre cancelo,
                (SELECT COALESCE(SUM(vp.cantidad * COALESCE(vp.precio_unitario, 0)), 0) FROM venta_partidas vp WHERE vp.venta_id = v.id) subtotal,
                (SELECT COALESCE(SUM(vp.cantidad), 0) FROM venta_partidas vp WHERE vp.venta_id = v.id) piezas
           FROM ventas v LEFT JOIN clientes c ON c.id = v.cliente_id LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
                LEFT JOIN usuarios ur ON ur.id = v.registrada_por LEFT JOIN usuarios uc ON uc.id = v.cancelada_por
          WHERE $where ORDER BY v.id DESC",
        $par, 25
    );
    vista('notas', [
        'titulo' => 'Notas de venta',
        'pg' => $pg,
        'filtros' => [
            ['nombre' => 'estado', 'etiqueta' => 'Estado', 'opciones' => ESTADOS_VENTA],
            ['nombre' => 'cliente', 'etiqueta' => 'Cliente', 'opciones' => todos_lista('cliente')],
            ['nombre' => 'registro', 'etiqueta' => 'Registró (usuario)', 'opciones' => array_column(filas('SELECT id, nombre FROM usuarios ORDER BY nombre'), 'nombre', 'id')],
        ],
    ]);
}

/** Resumen del periodo (por día de la venta; sin canceladas). Por omisión, el mes en curso. */
function pantalla_resumen_notas(): void
{
    $fecha = fn(string $k, string $def) => is_string($_GET[$k] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET[$k]) ? $_GET[$k] : $def;
    $desde = $fecha('desde', date('Y-m-01'));
    $hasta = $fecha('hasta', date('Y-m-d'));
    if ($hasta < $desde) [$desde, $hasta] = [$hasta, $desde];
    $notas = notas_del_periodo($desde, $hasta);
    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga("notas-$desde-a-$hasta.csv", ['Folio', 'Dia', 'Cliente', 'Vendedor', 'Telefono de venta', 'Tarjeta del pago', 'Piezas', 'Total', 'Pagado', 'Saldo', 'Estado']);
        foreach ($notas as $n) {
            fputcsv($out, array_map('celda_csv', [$n['folio'], date('d/m/Y', strtotime($n['fecha_venta'])), $n['cliente'] ?? '', $n['vendedor'] ?? '',
                $n['texto_linea'], $n['texto_tarjeta'], $n['piezas'], number_format($n['totales']['total'], 2, '.', ''),
                number_format($n['totales']['anticipo'], 2, '.', ''), number_format($n['totales']['saldo'], 2, '.', ''), etiqueta_estado_venta($n['estado'])]));
        }
        exit;
    }
    vista('notas_resumen', [
        'titulo' => 'Resumen de notas de venta',
        'desde' => $desde,
        'hasta' => $hasta,
        'res' => resumen_notas($notas),
        'tarjetas' => pagos_por_tarjeta(pagos_del_periodo($desde, $hasta)),
    ]);
}

/** Canales para una nota: todos los activos menos los de Mercado Libre (esas ventas llegan solas). */
function canales_para_nota(?int $incluir_id): array
{
    return array_values(array_filter(canales_activos($incluir_id), fn($c) => !$c['pide_cuenta_ml'] || (int)$c['id'] === (int)$incluir_id));
}

/**
 * Cliente elegido en el formulario, o los datos validados de uno nuevo (cliente_id = "nuevo"; todavía sin id).
 * El nuevo se guarda hasta que todo lo demás es válido (guardar_cliente_nuevo).
 */
function cliente_de_formulario(array $post, ?int $actual): array
{
    if ((string)($post['cliente_id'] ?? '') === 'nuevo') {
        $datos = campos_lista_de_formulario('cliente', (array)($post['cliente'] ?? []), null);
        $ya = valor('SELECT nombre FROM clientes WHERE nombre = ?', [$datos['nombre']]);
        if ($ya) throw new RuntimeException("Ya existe el cliente \"$ya\": elígelo de la lista.");
        return ['id' => 0, 'nuevo' => true] + $datos;
    }
    $id = id_lista_valido($post['cliente_id'] ?? null, 'cliente', $actual, true, 'el cliente');
    return cliente((int)$id);
}

function guardar_cliente_nuevo(array $c): array
{
    unset($c['id'], $c['nuevo']);
    $cols = array_keys($c);
    q('INSERT INTO clientes (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($c));
    $id = (int)db()->lastInsertId();
    bitacora('listas', usuario()['nombre'] . " agregó cliente \"{$c['nombre']}\" (desde una nota de venta)", 'cliente', $id);
    return cliente($id);
}

/** Si no se escribió teléfono, usa el del cliente elegido (o el del cliente nuevo). */
function con_telefono_del_cliente(array $post): array
{
    if (trim((string)($post['telefono'] ?? '')) !== '') return $post;
    $sel = (string)($post['cliente_id'] ?? '');
    $tel = $sel === 'nuevo' ? (string)(((array)($post['cliente'] ?? []))['telefono'] ?? '')
        : (string)(valor('SELECT telefono FROM clientes WHERE id = ?', [entero($sel)]) ?? '');
    if ($tel !== '') $post['telefono'] = $tel;
    return $post;
}

/** Productos del formulario con su precio (al editar o si hubo error). */
function productos_nota_para_formulario(array $partidas, array $precios, array $propias = []): array
{
    $out = productos_para_formulario($partidas, $propias);
    foreach ($out as &$p) {
        if (isset($precios[$p['id']]) && is_scalar($precios[$p['id']]) && $precios[$p['id']] !== '') $p['precio'] = (float)str_replace([',', '$'], '', (string)$precios[$p['id']]);
    }
    return $out;
}

function pagina_nota_nueva(string $metodo): void
{
    exigir('ventas_registrar');
    pantalla_nota(null, $metodo);
}

function pagina_nota_editar(string $metodo): void
{
    exigir('ventas_registrar');
    $v = venta(entero($_GET['id'] ?? 0));
    if (!$v || !$v['es_nota']) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa nota de venta no existe.']); return; }
    if ($v['estado'] !== 'pendiente_surtir') {
        flash('Solo se edita una nota que está por surtir.', 'error');
        redirigir('?p=venta&id=' . $v['id']);
    }
    pantalla_nota($v, $metodo);
}

/** Formulario de la nota (nueva o editar). */
function pantalla_nota(?array $v, string $metodo): void
{
    $error = null;
    $propias = [];
    if ($v) {
        $form = $v;
        $partidas = $precios = [];
        foreach (partidas_venta((int)$v['id']) as $r) {
            if (!$r['producto_id']) continue;
            $partidas[(int)$r['producto_id']] = (int)$r['cantidad'];
            $precios[(int)$r['producto_id']] = $r['precio_unitario'];
        }
        $propias = array_column(filas('SELECT producto_id, requeridas FROM venta_avance WHERE venta_id = ?', [(int)$v['id']]), 'requeridas', 'producto_id');
        $productos = productos_nota_para_formulario($partidas, $precios, $propias);
    } else {
        $form = ['fecha_venta' => date('Y-m-d'), 'vendedor_id' => trabajador_de_usuario((int)usuario()['id']), 'condiciones' => 'CONTADO',
                 'iva_tasa' => '0', 'canal_id' => canal_whatsapp_id()];
        $productos = [];
    }

    if ($metodo === 'POST') {
        $form = $_POST + ($v ? ['folio' => $v['folio']] : []);
        $cliente_creado = null;
        try {
            $partidas = partidas_de_formulario($_POST, $v ? (int)$v['id'] : null);
            $productos = productos_nota_para_formulario($partidas, (array)($_POST['precios'] ?? []), $propias);
            $d = datos_venta_de_formulario(con_telefono_del_cliente($_POST), $v);
            $canal = fila('SELECT pide_cuenta_ml FROM canales_venta WHERE id = ?', [$d['canal_id']]);
            if ($canal['pide_cuenta_ml'] && (!$v || (int)$v['canal_id'] !== (int)$d['canal_id'])) throw new RuntimeException('Las ventas de Mercado Libre llegan solas: elige otro canal para la nota.');
            $cliente = cliente_de_formulario($_POST, $v ? (int)$v['cliente_id'] : null);
            $nota = datos_nota_de_formulario($_POST, $partidas, $cliente, $v);   // valida todo antes de guardar el cliente nuevo
            // Para registrar el pago: si ya pagó algo, se pide la tarjeta donde se recibió.
            if ((float)$nota['anticipo'] > 0 && !$d['cuenta_pago_id']) throw new RuntimeException('Elige la tarjeta donde se recibió el pago.');
            if (!empty($cliente['nuevo'])) {
                $cliente = $cliente_creado = guardar_cliente_nuevo($cliente);
                $nota = datos_nota_de_formulario($_POST, $partidas, $cliente, $v);
            }
            if ($v) {
                $avisos = editar_venta((int)$v['id'], $d, $partidas, (int)usuario()['id'], $nota);
                flash('Cambios guardados. Lo apartado se ajustó.');
                foreach ($avisos as $a) flash($a, 'aviso');
                redirigir('?p=venta&id=' . $v['id']);
            }
            $id = registrar_venta($d, $partidas, (int)usuario()['id'], id_cliente_valido($_POST['id_cliente'] ?? null), 'manual', $nota);
            flash('Nota de venta registrada. Las piezas quedan apartadas hasta que se validen en la puerta.');
            redirigir('?p=venta&id=' . $id);
        } catch (Throwable $ex) {
            $error = mensaje_error($ex);
            // Si el cliente nuevo ya se guardó, el formulario ya lo trae elegido (no se vuelve a crear).
            if ($cliente_creado) $form['cliente_id'] = (string)$cliente_creado['id'];
            if (!$productos) {
                $tmp = [];
                foreach ((array)($_POST['partidas'] ?? []) as $pid => $c) if ((int)$pid > 0 && entero($c) > 0) $tmp[(int)$pid] = entero($c);
                $productos = productos_nota_para_formulario($tmp, (array)($_POST['precios'] ?? []), $propias);
            }
        }
    }

    $opciones = opciones_formulario_venta($v);
    $opciones['canales'] = canales_para_nota($v ? (int)$v['canal_id'] : null);
    vista('venta_form', [
        'titulo' => $v ? 'Editar nota ' . $v['folio'] : 'Nueva nota de venta',
        'venta' => $v,
        'es_nota' => true,
        'form' => $form,
        'productos' => $productos,
        'error' => $error,
        'opciones' => $opciones,
        'clientes' => clientes_para_formulario($v ? (int)$v['cliente_id'] : null),
        'paqueterias' => opciones_lista('paqueteria'),
    ]);
}

/** Catálogo de clientes (misma mecánica que Listas: agregar, editar, desactivar; con notas no se borra). */
function pagina_clientes(string $metodo): void
{
    exigir('ventas_registrar');
    if ($metodo === 'POST') {
        try {
            accion_lista_registro('cliente', (string)($_POST['accion'] ?? ''));
        } catch (Throwable $ex) {
            if ($ex instanceof PDOException) error_log('Clientes: ' . $ex->getMessage());
            flash(es_duplicado($ex) ? 'Ya existe un cliente con ese nombre.' : ($ex instanceof PDOException ? 'No se pudo guardar. Intenta de nuevo.' : $ex->getMessage()), 'error');
        }
        redirigir('?p=clientes');
    }
    $buscar = is_scalar($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
    $where = '1=1';
    $par = [];
    if ($buscar !== '') {
        $where = '(x.nombre LIKE ? OR x.rfc LIKE ? OR x.telefono LIKE ?)';
        $par = [patron_like($buscar), patron_like($buscar), patron_like($buscar)];
    }
    $d = LISTAS_REGISTRO['cliente'];
    $pg = paginar(
        "SELECT COUNT(*) FROM clientes x WHERE $where",
        "SELECT x.*, ({$d['usos']}) usos FROM clientes x WHERE $where ORDER BY x.activo DESC, {$d['orden']}",
        $par, 25);
    vista('listas_registro', [
        'titulo' => 'Clientes',
        'tab' => 'cliente',
        'pg' => $pg,
        'editar' => entero($_GET['editar'] ?? 0),
        'usuarios' => [],
        'en_listas' => false,
    ]);
}
