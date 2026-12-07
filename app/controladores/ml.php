<?php
declare(strict_types=1);

/* ---------- Pantallas de Mercado Libre (Fases B a E) ----------
   Pedidos → Imprimir guías (?p=guias), Reclamos y devoluciones (?p=posventa), Preguntas (?p=preguntas),
   factura de una venta (?p=factura_ml) y fotos de evidencia (?p=evidencia).
   Reportes → Cuentas ML (?p=cuentas_ml) y Conversión (?p=conversion). */

/** Manda un archivo al navegador y termina. */
function descargar_archivo(string $nombre, string $tipo, string $contenido): void
{
    header('Content-Type: ' . $tipo);
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $nombre) . '"');
    header('Content-Length: ' . strlen($contenido));
    header('Cache-Control: no-store');
    echo $contenido;
    exit;
}

/* ---------- B · Imprimir guías ---------- */

function pagina_guias(string $metodo): void
{
    exigir('ventas_empacar_despachar');
    $src = $metodo === 'POST' ? $_POST : $_GET;
    $f = [
        'cuenta' => max(0, entero($src['cuenta'] ?? 0)),
        'logistica' => isset(LOGISTICAS_GUIA[(string)($src['logistica'] ?? '')]) ? (string)$src['logistica'] : '',
        'solo_nuevas' => $metodo === 'POST' ? !empty($src['solo_nuevas']) : (($src['solo_nuevas'] ?? '1') === '1'),
    ];
    if ($metodo === 'POST') {
        $formato = ($_POST['formato'] ?? '') === 'zpl2' ? 'zpl2' : 'pdf';
        $ventas = ventas_con_guia($f);
        $elegidas = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($elegidas) $ventas = array_values(array_filter($ventas, fn($v) => in_array((int)$v['id'], $elegidas, true)));
        if (!$ventas) { flash('No hay guías listas con esos filtros.', 'aviso'); redirigir('?p=guias&' . http_build_query(['cuenta' => $f['cuenta'], 'logistica' => $f['logistica'], 'solo_nuevas' => $f['solo_nuevas'] ? '1' : '0'])); }
        try {
            $r = ml_descargar_guias($ventas, $formato);
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            redirigir('?p=guias');
        }
        if (!$r['contenido']) { flash(implode(' ', $r['errores']), 'error'); redirigir('?p=guias'); }
        marcar_guias_impresas($r['impresas'], usuario(), $r['envios'] ?? []);
        if ($r['errores']) error_log('Guías ML: ' . implode(' | ', $r['errores']));
        descargar_archivo($r['nombre'], $r['tipo'], $r['contenido']);
    }
    vista('guias', ['titulo' => 'Imprimir guías', 'f' => $f, 'ventas' => ventas_con_guia($f, 300),
        'cuentas' => filas("SELECT id, alias FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') ORDER BY alias")]);
}

/* ---------- C · Reclamos y devoluciones ---------- */

function pagina_posventa(string $metodo): void
{
    exigir('posventa');
    $tab = ($_GET['tab'] ?? '') === 'devoluciones' ? 'devoluciones' : 'reclamos';
    $id = entero($_GET['id'] ?? 0);
    if ($tab === 'devoluciones' && $id) {
        $d = fila('SELECT d.*, c.alias cuenta, v.folio, v.estado estado_venta, u.nombre revisor FROM devoluciones_ml d JOIN cuentas_ml c ON c.id = d.cuenta_ml_id
                     LEFT JOIN ventas v ON v.id = d.venta_id LEFT JOIN usuarios u ON u.id = d.revisado_por WHERE d.id = ?', [$id]);
        if (!$d) { flash('Esa devolución no existe.', 'error'); redirigir('?p=posventa&tab=devoluciones'); }
        if ($metodo === 'POST') {
            $accion = (string)($_POST['accion'] ?? '');
            try {
                if ($accion === 'reintentar') {
                    $err = enviar_revision_ml($id);
                    flash($err ? 'Mercado Libre no aceptó la revisión: ' . $err : 'Revisión enviada a Mercado Libre.', $err ? 'error' : 'ok');
                } elseif ($accion === 'motivos') {
                    ml_motivos_falla($d, true);
                    flash('Se volvieron a pedir los motivos a Mercado Libre.');
                } else {
                    $err = revisar_devolucion_ml($id, [
                        'resultado' => (string)($_POST['resultado'] ?? ''), 'motivo_ml' => (string)($_POST['motivo_ml'] ?? ''),
                        'mensaje' => (string)($_POST['mensaje'] ?? ''), 'inventario' => (string)($_POST['inventario'] ?? ''),
                        'cantidades' => array_map('intval', (array)($_POST['cantidad'] ?? [])), 'nota' => (string)($_POST['nota'] ?? ''),
                        'evidencias' => (array)($_POST['evidencias'] ?? []),
                    ], archivos_subidos('fotos'), usuario());
                    flash('Devolución guardada.' . ($err ? ' Mercado Libre no aceptó la revisión: ' . $err : ''), $err ? 'aviso' : 'ok');
                }
            } catch (Throwable $ex) {
                flash(mensaje_error($ex), 'error');
            }
            redirigir("?p=posventa&tab=devoluciones&id=$id");
        }
        $partidas = $d['venta_id'] ? filas('SELECT vp.producto_id, vp.cantidad, p.nombre, p.sku FROM venta_partidas vp JOIN productos p ON p.id = vp.producto_id WHERE vp.venta_id = ?', [(int)$d['venta_id']]) : [];
        // Lo que ML permite hoy (en vivo) y sus motivos de falla: solo si falta mandarle la revisión.
        $permitidas = null;
        $motivos = [];
        if (!$d['revisado_ml']) {
            try {
                $permitidas = ml_revisiones_permitidas((int)$d['cuenta_ml_id'], (string)$d['claim_id']);
                $motivos = ml_motivos_falla($d);
            } catch (Throwable $ex) {
                error_log('Devolución ML: ' . $ex->getMessage());
            }
        }
        vista('posventa_devolucion', ['titulo' => 'Devolución ' . $d['return_id'], 'd' => $d, 'partidas' => $partidas,
            'fotos' => json_decode((string)$d['fotos'], true) ?: [], 'permitidas' => $permitidas, 'motivos' => $motivos,
            'triage' => json_decode((string)$d['triage'], true) ?: [],
            'evidencias' => function_exists('evidencias_de_devolucion') ? evidencias_de_devolucion($d) : []]);
        return;
    }
    $cuenta = max(0, entero($_GET['cuenta'] ?? 0));
    $wc = $cuenta ? ' AND x.cuenta_ml_id = ' . $cuenta : '';
    if ($tab === 'reclamos') {
        $abiertos = ($_GET['estado'] ?? 'opened') !== 'todos';
        $pg = paginar("SELECT COUNT(*) FROM reclamos_ml x WHERE 1=1$wc" . ($abiertos ? " AND x.estado = 'opened'" : ''),
            "SELECT x.*, c.alias cuenta, v.folio FROM reclamos_ml x JOIN cuentas_ml c ON c.id = x.cuenta_ml_id LEFT JOIN ventas v ON v.id = x.venta_id
              WHERE 1=1$wc" . ($abiertos ? " AND x.estado = 'opened'" : '') . ' ORDER BY x.estado = \'opened\' DESC, x.actualizado_ml DESC, x.id DESC', [], 25);
    } else {
        $pendientes = ($_GET['estado'] ?? 'pendiente') !== 'todas';
        $wp = $pendientes ? ' AND ' . SQL_DEVOLUCION_PENDIENTE : '';
        $pg = paginar("SELECT COUNT(*) FROM devoluciones_ml x WHERE 1=1$wc$wp",
            "SELECT x.*, c.alias cuenta, v.folio FROM devoluciones_ml x JOIN cuentas_ml c ON c.id = x.cuenta_ml_id LEFT JOIN ventas v ON v.id = x.venta_id
              WHERE 1=1$wc$wp ORDER BY " . SQL_DEVOLUCION_PENDIENTE . ' DESC, x.leido DESC, x.id DESC', [], 25);
    }
    vista('posventa', ['titulo' => 'Reclamos y devoluciones', 'tab' => $tab, 'pg' => $pg, 'cuenta' => $cuenta,
        'cuentas' => filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias'),
        'n' => ['reclamos' => (int)valor("SELECT COUNT(*) FROM reclamos_ml WHERE estado = 'opened'"),
                'devoluciones' => (int)valor('SELECT COUNT(*) FROM devoluciones_ml x WHERE ' . SQL_DEVOLUCION_PENDIENTE)]]);
}

/** Foto de evidencia de una devolución (fuera de la carpeta pública: solo con permiso). */
function pagina_evidencia(string $metodo): void
{
    exigir('posventa');
    $d = fila('SELECT fotos FROM devoluciones_ml WHERE id = ?', [entero($_GET['d'] ?? 0)]);
    $fotos = $d ? (json_decode((string)$d['fotos'], true) ?: []) : [];
    $ruta = $fotos[entero($_GET['n'] ?? 0)] ?? null;
    if (!$ruta || !str_starts_with($ruta, CARPETA_EVIDENCIAS . '/') || str_contains($ruta, '..') || !is_file(BASE_DIR . '/' . $ruta)) {
        http_response_code(404);
        exit('No encontrada');
    }
    $tipo = (new finfo(FILEINFO_MIME_TYPE))->file(BASE_DIR . '/' . $ruta);
    header('Content-Type: ' . $tipo);
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile(BASE_DIR . '/' . $ruta);
    exit;
}

/* ---------- E · Preguntas ---------- */

function pagina_preguntas(string $metodo): void
{
    exigir('preguntas');
    if ($metodo === 'POST') {
        try {
            responder_pregunta_ml(entero($_POST['id'] ?? 0), (string)($_POST['respuesta'] ?? ''), usuario());
            flash('Respuesta enviada a Mercado Libre.');
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir(url_pagina());
    }
    $cuenta = max(0, entero($_GET['cuenta'] ?? 0));
    $todas = ($_GET['estado'] ?? '') === 'todas';
    $w = ($todas ? '1=1' : "x.estado = 'UNANSWERED'") . ($cuenta ? ' AND x.cuenta_ml_id = ' . $cuenta : '');
    $pg = paginar("SELECT COUNT(*) FROM preguntas_ml x WHERE $w",
        "SELECT x.*, c.alias cuenta,
                (SELECT MAX(pu.titulo) FROM publicaciones pu WHERE pu.origen = 'ml' AND pu.cuenta_ml_id = x.cuenta_ml_id AND pu.externo_id = x.item_id) titulo,
                (SELECT MAX(p.stock - p.reservado) FROM publicaciones pu JOIN productos p ON p.id = pu.producto_id
                  WHERE pu.origen = 'ml' AND pu.cuenta_ml_id = x.cuenta_ml_id AND pu.externo_id = x.item_id) disponible
           FROM preguntas_ml x JOIN cuentas_ml c ON c.id = x.cuenta_ml_id WHERE $w ORDER BY x.estado = 'UNANSWERED' DESC, x.creada ASC", [], 20);
    vista('preguntas', ['titulo' => 'Preguntas de Mercado Libre', 'pg' => $pg, 'cuenta' => $cuenta, 'todas' => $todas,
        'cuentas' => filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias'),
        'sin_responder' => (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'")]);
}

/* ---------- D · Factura de ML ---------- */

function pagina_factura_ml(string $metodo): void
{
    exigir_ver_ventas();
    $id = entero($_GET['venta'] ?? 0);
    try {
        $f = ml_factura_venta($id, (string)($_GET['formato'] ?? 'pdf'));
    } catch (Throwable $ex) {
        flash(mensaje_error($ex), 'error');
        redirigir("?p=venta&id=$id");
    }
    descargar_archivo($f['nombre'], $f['tipo'], $f['contenido']);
}

/* ---------- E · Tablero por cuenta y conversión ---------- */

function pagina_cuentas_ml(string $metodo): void
{
    exigir('dashboard');
    if ($metodo === 'POST' && puede('integraciones')) {
        $r = ml_leer_metricas_cuentas(25.0, true);
        flash("Métricas actualizadas de {$r['cuentas']} cuentas" . ($r['errores'] ? " ({$r['errores']} con error)" : '') . '.');
        redirigir('?p=cuentas_ml');
    }
    vista('cuentas_ml', ['titulo' => 'Cuentas de Mercado Libre', 'cuentas' => tablero_cuentas_ml()]);
}

function pagina_conversion(string $metodo): void
{
    exigir('dashboard');
    $cuenta = max(0, entero($_GET['cuenta'] ?? 0));
    $orden = ($_GET['orden'] ?? '') === 'conversion' ? 'conversion' : 'visitas';
    $rows = conversion_publicaciones($cuenta, $orden);
    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('conversion-ml-' . date('Y-m-d') . '.csv', ['Cuenta', 'Publicación', 'Título', 'SKU', 'Visitas 30 días', 'Piezas vendidas 30 días', 'Conversión %']);
        foreach ($rows as $x) fputcsv($out, array_map('celda_csv', [$x['cuenta'], $x['externo_id'], $x['titulo'], $x['sku'], $x['visitas'], $x['vendidas'], $x['conversion'] ?? '']));
        exit;
    }
    vista('conversion', ['titulo' => 'Conversión por publicación', 'rows' => $rows, 'cuenta' => $cuenta, 'orden' => $orden,
        'cuentas' => filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias')]);
}
