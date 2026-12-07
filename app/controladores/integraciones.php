<?php
declare(strict_types=1);

/* ---------- Integraciones · ?p=integraciones (7.8) ----------
   Pestañas: resumen (tarjetas por cuenta y tienda, requisitos, cron), sin_ligar, eventos, diferencias,
   revision (ventas que requieren revisión), log (llamadas a las APIs) y tiendas (alta de WooCommerce).
   Admin ('integraciones') ve todo. Compras ('ligar_publicaciones') solo ve "Publicaciones sin ligar".
   ?p=integraciones&ligar=N  ficha de una publicación: ligar a mano (con escaneo), colchón y tope. */

const PESTANAS_INTEGRACIONES = [
    'resumen' => 'Resumen',
    'sin_ligar' => 'Publicaciones sin ligar',
    'eventos' => 'Eventos con error',
    'diferencias' => 'Diferencias de stock',
    'avisos' => 'Avisos',
    'revision' => 'Ventas por revisar',
    'sombra' => 'Modo sombra',
    'log' => 'Log de llamadas',
    'tiendas' => 'Tiendas WooCommerce',
    'api' => 'API',
];

/** Cron que se vigilan: nombre => [texto, minutos máximos sin latido antes de ponerse en rojo]. */
const CRON_VIGILADOS = [
    'procesar_eventos' => ['Procesar eventos (cada minuto)', 5],
    'sincronizar_stock' => ['Sincronizar stock (cada minuto)', 5],
    'renovar_tokens_ml' => ['Renovar tokens de ML (cada 10 min)', 25],
    'importar_publicaciones_ml' => ['Importar publicaciones de ML (cada noche)', 26 * 60],
    'reconciliar_ordenes' => ['Reconciliar órdenes y pedidos (cada 15 min)', 40],
    'reconciliar_stock' => ['Reconciliar stock (de noche, varias vueltas)', 26 * 60],
    'purgar_logs' => ['Purgar logs (cada noche)', 26 * 60],
    'stock_full' => ['Stock en Full (cada hora)', 130],
    'ml_cada_hora' => ['Reclamos, preguntas, métricas y visitas de ML (cada hora)', 130],
];

const ESTADOS_WOO_VENTA = ['processing' => 'Procesando (pagado)', 'on-hold' => 'En espera (transferencia)', 'completed' => 'Completado'];

function pagina_integraciones(string $metodo): void
{
    if (!puede('integraciones')) exigir('ligar_publicaciones');
    $admin = puede('integraciones');
    if (!empty($_GET['ligar'])) { pantalla_ligar_publicacion(entero($_GET['ligar']), $metodo); return; }
    if (!empty($_GET['partida'])) { pantalla_resolver_partida(entero($_GET['partida']), $metodo); return; }

    $tab = is_string($_GET['tab'] ?? null) && isset(PESTANAS_INTEGRACIONES[$_GET['tab']]) ? $_GET['tab'] : ($admin ? 'resumen' : 'sin_ligar');
    if (!$admin) $tab = 'sin_ligar';
    if ($metodo === 'POST') { accion_integraciones($tab); return; }

    $datos = ['titulo' => 'Integraciones', 'tab' => $tab, 'admin' => $admin,
              'pestanas' => $admin ? PESTANAS_INTEGRACIONES : ['sin_ligar' => PESTANAS_INTEGRACIONES['sin_ligar']]];
    $datos += match ($tab) {
        'resumen' => datos_resumen_integraciones(),
        'sin_ligar' => datos_sin_ligar(),
        'eventos' => datos_eventos_error(),
        'diferencias' => datos_diferencias_stock(),
        'revision' => datos_ventas_revision(),
        'avisos' => datos_avisos(),
        'sombra' => datos_sombra(),
        'log' => datos_log_integracion(),
        'tiendas' => datos_tiendas_woo(),
        'api' => datos_llaves_api(),
    };
    vista('integraciones', $datos);
}

/** Todas las acciones POST de la pantalla. Cada una regresa a su pestaña. */
function accion_integraciones(string $tab): void
{
    $accion = (string)($_POST['accion'] ?? '');
    $u = usuario();
    $volver = '?p=integraciones&tab=' . $tab;
    try {
        switch ($accion) {
            case 'ligar_sugeridos':
                exigir('ligar_publicaciones');
                $n = ligar_por_sugerido((array)($_POST['ids'] ?? []), $u);
                flash($n ? "$n " . ($n === 1 ? 'publicación ligada' : 'publicaciones ligadas') . ' con su producto sugerido.' : 'Ninguna de las elegidas tenía producto sugerido.', $n ? 'ok' : 'error');
                break;
            case 'sincronizar':
                exigir('integraciones');
                cambiar_sincronizacion((string)($_POST['origen'] ?? ''), entero($_POST['id'] ?? 0), !empty($_POST['encender']), $u);
                break;
            case 'reintentar':
                exigir('integraciones');
                $ids = array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0]));
                $n = 0;
                foreach ($ids as $id) $n += reintentar_evento($id) ? 1 : 0;
                if ($n) bitacora('integracion', $u['nombre'] . " mandó a reintentar $n " . ($n === 1 ? 'evento' : 'eventos') . ' con error');
                flash($n ? "$n " . ($n === 1 ? 'evento vuelve' : 'eventos vuelven') . ' a la fila. El cron los procesa en el siguiente minuto.' : 'No había nada que reintentar.');
                break;
            case 'ml_conectar':
                exigir('integraciones');
                if ($p = problemas_integraciones()) throw new RuntimeException('No se puede conectar todavía: ' . implode(' ', $p));
                $cuenta = fila('SELECT id, activo FROM cuentas_ml WHERE id = ?', [entero($_POST['id'] ?? 0)]);
                if (!$cuenta || !$cuenta['activo']) throw new RuntimeException('Esa cuenta no existe o está desactivada.');
                redirigir_externo(ml_url_autorizacion((int)$cuenta['id']));
                break;
            case 'ml_importar':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                if (!valor("SELECT 1 FROM cuentas_ml WHERE id = ? AND estado_conexion IN ('conectada','pausada')", [$cid])) throw new RuntimeException('Primero conecta la cuenta.');
                $ev = ml_iniciar_importacion($cid);
                if ($ev === null) { flash('La importación de esa cuenta ya está en curso.'); break; }
                bitacora('integracion', $u['nombre'] . ' importó las publicaciones de la cuenta de ML ' . valor('SELECT alias FROM cuentas_ml WHERE id = ?', [$cid]), 'cuenta_ml', $cid);
                procesar_al_recibir();   // avanza lo que alcance ahora; el cron sigue con el resto
                $fin = ajuste_app_fresco("ml_importacion_{$cid}_fin");
                flash($fin !== '' && $fin >= ajuste_app_fresco("ml_importacion_{$cid}_inicio")
                    ? 'Publicaciones importadas: ' . (int)ajuste_app_fresco("ml_importacion_{$cid}_cuenta") . '. Revisa las que quedaron sin ligar.'
                    : 'Importación en curso: las publicaciones van apareciendo en los próximos minutos.');
                break;
            case 'ml_modo':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                $modo = in_array($_POST['modo'] ?? '', ['user_products', 'multiorigen'], true) ? (string)$_POST['modo'] : 'items';
                $antes = valor('SELECT modo_stock FROM cuentas_ml WHERE id = ?', [$cid]);
                if ($antes === null) throw new RuntimeException('Esa cuenta no existe.');
                if ($antes !== $modo) {
                    q('UPDATE cuentas_ml SET modo_stock = ? WHERE id = ?', [$modo, $cid]);
                    bitacora('integracion', $u['nombre'] . ' cambió el modo de stock de la cuenta de ML ' . valor('SELECT alias FROM cuentas_ml WHERE id = ?', [$cid]) . ' ' . antes_despues($antes, $modo), 'cuenta_ml', $cid);
                    reenviar_stock_cuenta_ml($cid);
                }
                flash('Modo de stock guardado.');
                break;
            case 'ml_detectar_modo':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                $c = fila("SELECT alias, modo_stock FROM cuentas_ml WHERE id = ? AND estado_conexion IN ('conectada','pausada')", [$cid]);
                if (!$c) throw new RuntimeException('Primero conecta la cuenta.');
                $modo = ml_detectar_modo($cid);
                if ($modo !== $c['modo_stock']) {
                    bitacora('integracion', $u['nombre'] . ' volvió a detectar el modo de stock de la cuenta de ML ' . $c['alias'] . ' ' . antes_despues($c['modo_stock'], $modo), 'cuenta_ml', $cid);
                    reenviar_stock_cuenta_ml($cid);
                }
                flash('Modo detectado: ' . (MODOS_STOCK_ML[$modo] ?? $modo) . '.');
                break;
            case 'ml_buscar_depositos':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                if (!valor("SELECT 1 FROM cuentas_ml WHERE id = ? AND estado_conexion IN ('conectada','pausada')", [$cid])) throw new RuntimeException('Primero conecta la cuenta.');
                $deps = ml_depositos($cid);
                $_SESSION['ml_depositos'][$cid] = $deps;
                flash($deps ? 'Elige cuál depósito es la bodega.' : 'Mercado Libre no regresó depósitos para esta cuenta.');
                break;
            case 'ml_deposito':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                $elegido = null;
                foreach ($_SESSION['ml_depositos'][$cid] ?? [] as $d) if ($d['store_id'] === (string)($_POST['store_id'] ?? '')) $elegido = $d;
                if (!$elegido) throw new RuntimeException('Vuelve a buscar los depósitos y elige uno de la lista.');
                $alias = valor('SELECT alias FROM cuentas_ml WHERE id = ?', [$cid]);
                q('UPDATE cuentas_ml SET ml_store_id = ?, ml_network_node_id = ?, ml_deposito = ? WHERE id = ?',
                    [$elegido['store_id'], $elegido['network_node_id'], $elegido['nombre'], $cid]);
                unset($_SESSION['ml_depositos'][$cid]);
                bitacora('integracion', $u['nombre'] . ' eligió el depósito "' . $elegido['nombre'] . '" para el stock de la cuenta de ML ' . $alias, 'cuenta_ml', $cid);
                reenviar_stock_cuenta_ml($cid);
                flash('Depósito guardado: el stock de la bodega se manda ahí.');
                break;
            case 'aviso_atender':
                exigir('integraciones');
                $n = 0;
                foreach (array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0])) as $aid) $n += atender_aviso($aid, $u, (string)($_POST['nota'] ?? '')) ? 1 : 0;
                flash($n ? ($n === 1 ? 'Aviso marcado como atendido.' : "$n avisos marcados como atendidos.") : 'No había avisos pendientes con esos datos.');
                break;
            case 'ml_modo_ventas':
                exigir('integraciones');
                $cid = entero($_POST['id'] ?? 0);
                $modo = ($_POST['modo'] ?? '') === 'real' ? 'real' : 'sombra';
                $c = fila('SELECT alias, modo_ventas FROM cuentas_ml WHERE id = ?', [$cid]);
                if (!$c) throw new RuntimeException('Esa cuenta no existe.');
                if ($c['modo_ventas'] !== $modo) {
                    q('UPDATE cuentas_ml SET modo_ventas = ? WHERE id = ?', [$modo, $cid]);
                    bitacora('integracion', $u['nombre'] . ' cambió las ventas de la cuenta de ML ' . $c['alias'] . ' a ' . ($modo === 'real' ? 'modo real (las órdenes crean ventas solas)' : 'modo sombra (solo se comparan)'), 'cuenta_ml', $cid);
                }
                flash($modo === 'real' ? 'Listo: las órdenes pagadas de ' . $c['alias'] . ' crean su venta solas. Ya no las capturen a mano.'
                                       : 'La cuenta ' . $c['alias'] . ' quedó en modo sombra: las órdenes solo se comparan contra lo que se captura a mano.');
                break;
            case 'tienda_guardar':
                exigir('integraciones');
                $id = guardar_tienda_woo($_POST, $u);
                [$ok, $msg] = woo_probar_conexion($id);
                flash('Tienda guardada. Sus llaves quedaron cifradas. ' . ($ok ? $msg : "Pero la prueba falló: $msg"), $ok ? 'ok' : 'error');
                $volver = '?p=integraciones&tab=tiendas&tienda=' . $id;
                break;
            case 'llave_crear':
                exigir('integraciones');
                $_SESSION['llave_api_nueva'] = crear_llave_api((string)($_POST['nombre'] ?? ''), (array)($_POST['permisos'] ?? []), $u);
                flash('Llave creada. Cópiala ahora: no se vuelve a mostrar.');
                break;
            case 'llave_revocar':
                exigir('integraciones');
                revocar_llave_api(entero($_POST['id'] ?? 0), $u);
                flash('Llave revocada: deja de funcionar de inmediato.');
                break;
            case 'tienda_probar':
                exigir('integraciones');
                $tid = entero($_POST['id'] ?? 0);
                if (!woo_tienda($tid)) throw new RuntimeException('Esa tienda no existe.');
                [$ok, $msg] = woo_probar_conexion($tid);
                flash($msg, $ok ? 'ok' : 'error');
                break;
            case 'woo_importar':
                exigir('integraciones');
                $tid = entero($_POST['id'] ?? 0);
                $t = woo_tienda($tid);
                if (!$t || !$t['activo']) throw new RuntimeException('La tienda no existe o está inactiva.');
                $ev = woo_iniciar_importacion($tid);
                if ($ev === null) { flash('La importación de esa tienda ya está en curso.'); break; }
                bitacora('integracion', $u['nombre'] . ' importó los productos de la tienda ' . $t['nombre'], 'tienda_woo', $tid);
                procesar_al_recibir();
                $fin = ajuste_app_fresco("woo_importacion_{$tid}_fin");
                flash($fin !== '' && $fin >= ajuste_app_fresco("woo_importacion_{$tid}_inicio")
                    ? 'Productos importados: ' . (int)ajuste_app_fresco("woo_importacion_{$tid}_cuenta") . '. Revisa los que quedaron sin ligar.'
                    : 'Importación en curso: los productos van apareciendo en los próximos minutos.');
                break;
            case 'reconciliar':
                exigir('integraciones');
                $origen = ($_POST['origen'] ?? '') === 'woo' ? 'woo' : 'ml';
                $id = entero($_POST['id'] ?? 0);
                $tabla = $origen === 'ml' ? 'cuentas_ml' : 'tiendas_woo';
                if (!valor("SELECT 1 FROM $tabla WHERE id = ? AND activo = 1 AND sincronizar_stock = 1", [$id])) throw new RuntimeException('Primero enciende la sincronización de stock.');
                // Se revisa todo de nuevo, aunque se haya revisado en la noche.
                q('UPDATE publicaciones SET revisado = NULL WHERE origen = ? AND ' . ($origen === 'ml' ? 'cuenta_ml_id' : 'tienda_woo_id') . ' = ?', [$origen, $id]);
                $r = $origen === 'ml' ? ml_reconciliar_stock(25.0, $id) : woo_reconciliar_stock(25.0, $id);
                $quedan = (int)valor('SELECT COUNT(*) FROM publicaciones WHERE origen = ? AND ' . ($origen === 'ml' ? 'cuenta_ml_id' : 'tienda_woo_id') . ' = ? AND producto_id IS NOT NULL AND sincroniza = 1 AND revisado IS NULL', [$origen, $id]);
                bitacora('integracion', $u['nombre'] . ' reconcilió el stock de ' . ($origen === 'ml' ? 'la cuenta de ML ' : 'la tienda ') . valor("SELECT " . ($origen === 'ml' ? 'alias' : 'nombre') . " FROM $tabla WHERE id = ?", [$id]), $origen === 'ml' ? 'cuenta_ml' : 'tienda_woo', $id);
                flash("Revisadas {$r['revisadas']}: {$r['diferentes']} con diferencia (ya se reenviaron)." . ($r['errores'] ? ' Hubo un error: revisa el último error de la tarjeta.' : '') . ($quedan ? " Faltan $quedan; se revisan en la noche." : ''), $r['errores'] ? 'error' : 'ok');
                break;
            default:
                throw new RuntimeException('Acción no válida.');
        }
    } catch (Throwable $ex) {
        flash(mensaje_error($ex), 'error');
    }
    redirigir($volver);
}

/* ---------- Resumen ---------- */

function datos_resumen_integraciones(): array
{
    $pubs = [];
    foreach (filas("SELECT origen, IF(origen = 'ml', cuenta_ml_id, tienda_woo_id) destino,
                           SUM(producto_id IS NOT NULL) ligadas, SUM(producto_id IS NULL) sin_ligar,
                           SUM(COALESCE(logistica, '') = 'fulfillment') en_full, SUM(error IS NOT NULL) con_error
                      FROM publicaciones GROUP BY origen, destino") as $r) {
        $pubs[$r['origen'] . (int)$r['destino']] = $r;
    }
    $ventas_hoy = [];
    foreach (filas("SELECT IF(origen = 'api_ml', 'ml', 'woo') o, IF(origen = 'api_ml', cuenta_ml_id, tienda_woo_id) d, COUNT(*) n
                      FROM ventas WHERE origen IN ('api_ml','woo') AND creado >= CURDATE() GROUP BY o, d") as $r) {
        $ventas_hoy[$r['o'] . (int)$r['d']] = (int)$r['n'];
    }
    // Full por cuenta: piezas en Full, en tránsito y envíos con diferencias sin cerrar.
    $full = [];
    foreach (filas('SELECT cuenta_ml_id, SUM(disponible) piezas FROM stock_full GROUP BY cuenta_ml_id') as $r) $full[(int)$r['cuenta_ml_id']]['piezas'] = (int)$r['piezas'];
    foreach (en_transito_full(null, true) as $k => $n) { $cid = (int)explode('|', (string)$k)[0]; $full[$cid]['transito'] = ($full[$cid]['transito'] ?? 0) + $n; }
    foreach (filas("SELECT cuenta_ml_id, COUNT(*) n FROM envios_full WHERE estado = 'con_diferencias' AND cerrado IS NULL GROUP BY cuenta_ml_id") as $r) $full[(int)$r['cuenta_ml_id']]['diferencias'] = (int)$r['n'];
    $cuentas = filas('SELECT id, alias, ml_user_id, nickname, activo, token_expira, estado_conexion, modo_stock, tags_ml, ml_store_id, ml_deposito, modo_ventas, sincronizar_stock,
                             ultimo_error, ultima_notificacion, ultima_reconciliacion FROM cuentas_ml ORDER BY activo DESC, alias');
    foreach ($cuentas as &$c) {
        $c['pubs'] = $pubs['ml' . $c['id']] ?? null;
        $c['ventas_hoy'] = $ventas_hoy['ml' . $c['id']] ?? 0;
        $c['sin_ligar_activas'] = sin_ligar_activas('ml', (int)$c['id']);
        $c['full'] = $full[(int)$c['id']] ?? [];
        $c['depositos'] = $_SESSION['ml_depositos'][(int)$c['id']] ?? null;
        $c['importacion'] = [
            'inicio' => ajuste_app("ml_importacion_{$c['id']}_inicio", ''),
            'fin' => ajuste_app("ml_importacion_{$c['id']}_fin", ''),
            'cuenta' => (int)ajuste_app("ml_importacion_{$c['id']}_cuenta", 0),
            'en_curso' => (bool)valor("SELECT 1 FROM eventos_entrantes WHERE origen = 'ml' AND cuenta_ml_id = ? AND tema = 'importar_publicaciones' AND estado IN ('pendiente','procesando') LIMIT 1", [(int)$c['id']]),
        ];
    }
    unset($c);
    $tiendas = filas('SELECT t.id, t.nombre, t.url_base, t.activo, t.sincronizar_stock, t.ultimo_error, t.ultimo_webhook, t.ultima_reconciliacion, c.nombre canal
                        FROM tiendas_woo t JOIN canales_venta c ON c.id = t.canal_id ORDER BY t.activo DESC, t.nombre');
    foreach ($tiendas as &$t) {
        $t['pubs'] = $pubs['woo' . $t['id']] ?? null;
        $t['ventas_hoy'] = $ventas_hoy['woo' . $t['id']] ?? 0;
        $t['sin_ligar_activas'] = sin_ligar_activas('woo', (int)$t['id']);
        $t['importacion'] = [
            'inicio' => ajuste_app("woo_importacion_{$t['id']}_inicio", ''),
            'fin' => ajuste_app("woo_importacion_{$t['id']}_fin", ''),
            'cuenta' => (int)ajuste_app("woo_importacion_{$t['id']}_cuenta", 0),
            'en_curso' => (bool)valor("SELECT 1 FROM eventos_entrantes WHERE origen = 'woo' AND tienda_woo_id = ? AND tema = 'importar_productos' AND estado IN ('pendiente','procesando') LIMIT 1", [(int)$t['id']]),
        ];
    }
    unset($t);

    // Las tareas de ML no hacen falta mientras no haya ninguna cuenta conectada.
    $hay_ml = (bool)array_filter($cuentas, fn($c) => in_array($c['estado_conexion'], ['conectada', 'pausada', 'reautorizar'], true));
    $de_ml = ['renovar_tokens_ml', 'importar_publicaciones_ml', 'stock_full', 'ml_cada_hora'];
    $hay_woo = (bool)array_filter($tiendas, fn($t) => $t['activo']);
    if (!$hay_woo) array_push($de_ml, 'reconciliar_ordenes', 'reconciliar_stock');
    $cron = [];
    foreach (CRON_VIGILADOS as $nombre => [$texto, $max]) {
        $ultimo = ajuste_app("cron_{$nombre}_ultimo", '');
        $min = $ultimo !== '' ? (int)floor((time() - strtotime($ultimo)) / 60) : null;
        $no_hace_falta = !$hay_ml && in_array($nombre, $de_ml, true) && $min === null;
        $cron[$nombre] = ['texto' => $texto, 'ultimo' => $ultimo, 'minutos' => $min, 'rojo' => !$no_hace_falta && ($min === null || $min > $max), 'no_hace_falta' => $no_hace_falta];
    }
    return [
        'cuentas' => $cuentas,
        'tiendas' => $tiendas,
        'requisitos' => problemas_integraciones(),
        'cron' => $cron,
        'cola' => fila('SELECT COUNT(*) total, COALESCE(SUM(intentos > 0), 0) con_error, MIN(solicitado) mas_vieja FROM cola_stock'),
        'eventos' => fila("SELECT COALESCE(SUM(estado = 'pendiente'), 0) pendientes, COALESCE(SUM(estado = 'error'), 0) errores,
                                  COALESCE(SUM(estado = 'pendiente' AND error IS NOT NULL), 0) en_espera FROM eventos_entrantes
                            WHERE estado IN ('pendiente','error')"),
        'por_revisar' => (int)valor("SELECT COUNT(*) FROM ventas WHERE requiere_revision = 1 AND estado <> 'cancelada'"),
        'avisos' => (int)valor('SELECT COUNT(*) FROM avisos_integracion WHERE atendido IS NULL'),
        'avisos_urgentes' => (int)valor('SELECT COUNT(*) FROM avisos_integracion WHERE atendido IS NULL AND urgente = 1'),
        'llamadas_ml' => ml_resumen_llamadas(),
    ];
}

/**
 * Enciende o pausa la sincronización de stock de una cuenta o tienda. No se enciende si hay
 * publicaciones activas sin ligar (7.4). Al encender se reencola todo lo ligado a ese destino.
 */
function cambiar_sincronizacion(string $origen, int $id, bool $encender, array $u): void
{
    if (!in_array($origen, ['ml', 'woo'], true)) throw new RuntimeException('Destino no válido.');
    $tabla = $origen === 'ml' ? 'cuentas_ml' : 'tiendas_woo';
    $d = fila("SELECT * FROM $tabla WHERE id = ?", [$id]);
    if (!$d) throw new RuntimeException('Esa cuenta o tienda no existe.');
    $nombre = $origen === 'ml' ? 'la cuenta ' . $d['alias'] : 'la tienda ' . $d['nombre'];
    if ($encender) {
        if (!$d['activo']) throw new RuntimeException("Primero activa $nombre.");
        if ($origen === 'ml' && $d['estado_conexion'] !== 'conectada') throw new RuntimeException("Primero conecta $nombre con Mercado Libre.");
        if ($origen === 'ml' && $d['modo_ventas'] !== 'real') throw new RuntimeException("Primero pasa $nombre a modo real: mientras las ventas no entran solas, mandar stock arriesga sobreventas.");
        if ($p = problemas_integraciones()) throw new RuntimeException('No se puede sincronizar todavía: ' . implode(' ', $p));
        $faltan = sin_ligar_activas($origen, $id);
        if ($faltan) throw new RuntimeException("No se puede encender: $nombre tiene $faltan " . ($faltan === 1 ? 'publicación activa sin ligar' : 'publicaciones activas sin ligar') . '. Lígalas primero.');
    }
    q("UPDATE $tabla SET sincronizar_stock = ? WHERE id = ?", [$encender ? 1 : 0, $id]);
    $n = $encender ? reencolar_destino($origen, $id) : 0;
    bitacora('integracion', $u['nombre'] . ($encender ? ' encendió' : ' pausó') . " la sincronización de stock de $nombre", $tabla, $id);
    flash($encender ? "Sincronización encendida para $nombre. Se van a mandar $n " . ($n === 1 ? 'producto' : 'productos') . ' en los próximos minutos.'
                    : "Sincronización pausada para $nombre. Las ventas siguen entrando; solo deja de mandarse el stock.");
}

/* ---------- Publicaciones sin ligar ---------- */

function datos_sin_ligar(): array
{
    $w = ['pu.producto_id IS NULL'];
    $par = [];
    $destino = is_string($_GET['destino'] ?? null) ? $_GET['destino'] : '';
    if (preg_match('/^(ml|woo)(\d+)$/', $destino, $m)) {
        $w[] = 'pu.origen = ? AND ' . ($m[1] === 'ml' ? 'pu.cuenta_ml_id' : 'pu.tienda_woo_id') . ' = ?';
        array_push($par, $m[1], (int)$m[2]);
    }
    $estado = is_string($_GET['estado'] ?? null) ? $_GET['estado'] : '';
    if ($estado === 'activas') $w[] = "pu.estado_externo IN ('active','publish')";
    elseif ($estado === 'otras') $w[] = "COALESCE(pu.estado_externo, '') NOT IN ('active','publish')";
    if (($_GET['sugerido'] ?? '') === '1') $w[] = 'pu.sugerido_id IS NOT NULL';
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $w[] = '(pu.externo_id LIKE ? OR pu.sku_externo LIKE ? OR pu.titulo LIKE ?)';
        array_push($par, patron_like($q), patron_like($q), patron_like($q));
    }
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM publicaciones pu WHERE $where",
        "SELECT pu.*, c.alias cuenta, t.nombre tienda, s.nombre sugerido_nombre, s.sku sugerido_sku
           FROM publicaciones pu
           LEFT JOIN cuentas_ml c ON pu.origen = 'ml' AND c.id = pu.cuenta_ml_id
           LEFT JOIN tiendas_woo t ON pu.origen = 'woo' AND t.id = pu.tienda_woo_id
           LEFT JOIN productos s ON s.id = pu.sugerido_id
          WHERE $where ORDER BY pu.estado_externo IN ('active','publish') DESC, pu.sugerido_id IS NULL, pu.id DESC",
        $par, 30
    );
    return ['pg' => $pg, 'filtros' => [
        ['nombre' => 'destino', 'etiqueta' => 'Cuenta o tienda', 'opciones' => opciones_destinos()],
        ['nombre' => 'estado', 'etiqueta' => 'Estado', 'opciones' => ['activas' => 'Activas', 'otras' => 'Pausadas o cerradas']],
        ['nombre' => 'sugerido', 'etiqueta' => 'Sugerencia', 'opciones' => ['1' => 'Con producto sugerido']],
    ]];
}

/** ['ml3' => 'ML · Cuenta X', 'woo1' => 'Página · Tienda'] */
function opciones_destinos(): array
{
    $o = [];
    foreach (filas('SELECT id, alias FROM cuentas_ml ORDER BY alias') as $c) $o['ml' . $c['id']] = 'ML · ' . $c['alias'];
    foreach (filas('SELECT id, nombre FROM tiendas_woo ORDER BY nombre') as $t) $o['woo' . $t['id']] = 'Página · ' . $t['nombre'];
    return $o;
}

/** Ficha de una publicación: ligar o desligar a mano, colchón, tope y si se sincroniza. */
function pantalla_ligar_publicacion(int $id, string $metodo): void
{
    exigir('ligar_publicaciones');
    $pub = fila("SELECT pu.*, c.alias cuenta, t.nombre tienda FROM publicaciones pu
                   LEFT JOIN cuentas_ml c ON pu.origen = 'ml' AND c.id = pu.cuenta_ml_id
                   LEFT JOIN tiendas_woo t ON pu.origen = 'woo' AND t.id = pu.tienda_woo_id WHERE pu.id = ?", [$id]);
    if (!$pub) { http_response_code(404); vista('error', ['titulo' => 'No encontrada', 'mensaje' => 'Esa publicación no existe.']); return; }
    $volver = '?p=integraciones&ligar=' . $id;
    if ($metodo === 'POST') {
        try {
            $accion = (string)($_POST['accion'] ?? '');
            if ($accion === 'ligar') {
                ligar_publicacion($id, entero($_POST['producto_id'] ?? 0) ?: throw new RuntimeException('Elige un producto.'), usuario());
                flash('Publicación ligada. Su stock se manda en cuanto la sincronización esté encendida.');
                redirigir(puede('integraciones') ? '?p=integraciones&tab=sin_ligar' : $volver);
            } elseif ($accion === 'desligar') {
                ligar_publicacion($id, null, usuario());
                flash('Publicación desligada. Ya no se le manda stock.');
            } elseif ($accion === 'ajustes') {
                $colchon = max(0, min(100000, entero($_POST['colchon'] ?? 0)));
                $tope_txt = trim((string)($_POST['tope'] ?? ''));
                $tope = $tope_txt === '' ? null : max(0, min(100000, entero($tope_txt)));
                $sincroniza = !empty($_POST['sincroniza']) && ($pub['logistica'] ?? '') !== 'fulfillment' ? 1 : 0;
                $cambios = cambios_campos(
                    ['colchón' => (int)$pub['colchon'], 'tope' => $pub['tope'] === null ? 'sin tope' : (int)$pub['tope'], 'sincroniza' => (int)$pub['sincroniza'] ? 'sí' : 'no'],
                    ['colchón' => $colchon, 'tope' => $tope === null ? 'sin tope' : $tope, 'sincroniza' => $sincroniza ? 'sí' : 'no']
                );
                if ($cambios) {
                    q('UPDATE publicaciones SET colchon = ?, tope = ?, sincroniza = ? WHERE id = ?', [$colchon, $tope, $sincroniza, $id]);
                    bitacora('publicacion', usuario()['nombre'] . ' cambió la publicación ' . texto_publicacion($pub) . ': ' . $cambios, 'publicacion', $id);
                    if ($pub['producto_id']) encolar_stock([(int)$pub['producto_id']], true);
                    flash('Cambios guardados.');
                } else {
                    flash('No había cambios.');
                }
            } else {
                throw new RuntimeException('Acción no válida.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir($volver);
    }

    $buscado = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $resultados = $buscado !== '' ? buscar_productos($buscado, 20) : [];
    vista('publicacion_ligar', [
        'titulo' => 'Ligar publicación',
        'pub' => $pub,
        'producto' => $pub['producto_id'] ? producto((int)$pub['producto_id']) : null,
        'sugerido' => $pub['sugerido_id'] ? producto((int)$pub['sugerido_id']) : null,
        'publicado' => disponible_para($pub),
        'resultados' => $resultados,
        'buscado' => $buscado,
        'otras' => $pub['producto_id'] ? filas("SELECT pu.id, pu.origen, pu.externo_id, pu.variacion_id, pu.titulo, pu.ultimo_enviado, c.alias cuenta, t.nombre tienda
                                                  FROM publicaciones pu
                                                  LEFT JOIN cuentas_ml c ON pu.origen = 'ml' AND c.id = pu.cuenta_ml_id
                                                  LEFT JOIN tiendas_woo t ON pu.origen = 'woo' AND t.id = pu.tienda_woo_id
                                                 WHERE pu.producto_id = ? AND pu.id <> ? ORDER BY pu.origen, c.alias, t.nombre LIMIT 50",
                                                [(int)$pub['producto_id'], $id]) : [],
    ]);
}

/* ---------- Eventos con error ---------- */

function datos_eventos_error(): array
{
    $w = ["(e.estado = 'error' OR (e.estado = 'pendiente' AND e.error IS NOT NULL))"];
    $par = [];
    $origen = is_string($_GET['origen'] ?? null) && in_array($_GET['origen'], ['ml', 'woo'], true) ? $_GET['origen'] : '';
    if ($origen !== '') { $w[] = 'e.origen = ?'; $par[] = $origen; }
    if (($_GET['solo'] ?? '') === 'error') $w[] = "e.estado = 'error'";
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM eventos_entrantes e WHERE $where",
        "SELECT e.*, c.alias cuenta, t.nombre tienda FROM eventos_entrantes e
           LEFT JOIN cuentas_ml c ON c.id = e.cuenta_ml_id LEFT JOIN tiendas_woo t ON t.id = e.tienda_woo_id
          WHERE $where ORDER BY e.estado = 'error' DESC, e.recibido DESC",
        $par, 25
    );
    return ['pg' => $pg, 'filtros' => [
        ['nombre' => 'origen', 'etiqueta' => 'Origen', 'opciones' => ['ml' => 'Mercado Libre', 'woo' => 'WooCommerce']],
        ['nombre' => 'solo', 'etiqueta' => 'Estado', 'opciones' => ['error' => 'Solo los que se rindieron (6 intentos)']],
    ]];
}

/* ---------- Diferencias de stock publicado ---------- */

function datos_diferencias_stock(): array
{
    $pg = paginar(
        'SELECT COUNT(*) FROM publicaciones WHERE diferencias_seguidas > 0 AND producto_id IS NOT NULL',
        "SELECT pu.*, p.nombre producto, p.sku, c.alias cuenta, t.nombre tienda FROM publicaciones pu
           JOIN productos p ON p.id = pu.producto_id
           LEFT JOIN cuentas_ml c ON pu.origen = 'ml' AND c.id = pu.cuenta_ml_id
           LEFT JOIN tiendas_woo t ON pu.origen = 'woo' AND t.id = pu.tienda_woo_id
          WHERE pu.diferencias_seguidas > 0 ORDER BY pu.diferencias_seguidas DESC, pu.revisado DESC",
        [], 30
    );
    foreach ($pg['filas'] as &$f) $f['deberia'] = disponible_para($f);
    unset($f);
    return ['pg' => $pg];
}

/* ---------- Ventas que requieren revisión ---------- */

function datos_ventas_revision(): array
{
    $pg = paginar(
        "SELECT COUNT(*) FROM ventas WHERE requiere_revision = 1 AND estado <> 'cancelada'",
        "SELECT v.id, v.folio, v.numero_venta, v.ml_pack_id, v.estado, v.origen, v.fecha_venta, v.creado, c.alias cuenta, t.nombre tienda,
                (SELECT GROUP_CONCAT(CONCAT(vp.id, '|', vp.cantidad, '|', COALESCE(vp.sku_externo, '¿?')) SEPARATOR '\n') FROM venta_partidas vp WHERE vp.venta_id = v.id AND vp.producto_id IS NULL) sin_ligar
           FROM ventas v LEFT JOIN cuentas_ml c ON c.id = v.cuenta_ml_id LEFT JOIN tiendas_woo t ON t.id = v.tienda_woo_id
          WHERE v.requiere_revision = 1 AND v.estado <> 'cancelada' ORDER BY v.creado DESC",
        [], 25
    );
    return ['pg' => $pg];
}

/* ---------- Log de llamadas ---------- */

function datos_log_integracion(): array
{
    $w = ['1=1'];
    $par = [];
    $destino = is_string($_GET['destino'] ?? null) ? $_GET['destino'] : '';
    if (preg_match('/^(ml|woo)(\d+)$/', $destino, $m)) {
        $w[] = 'l.origen = ? AND ' . ($m[1] === 'ml' ? 'l.cuenta_ml_id' : 'l.tienda_woo_id') . ' = ?';
        array_push($par, $m[1], (int)$m[2]);
    }
    $res = is_string($_GET['resultado'] ?? null) ? $_GET['resultado'] : '';
    if ($res === 'error') $w[] = '(l.error IS NOT NULL OR l.http IS NULL OR l.http >= 400)';
    elseif ($res === '429') $w[] = 'l.http = 429';
    $ruta = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($ruta !== '') { $w[] = 'l.ruta LIKE ?'; $par[] = patron_like($ruta); }
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM log_integracion l WHERE $where",
        "SELECT l.*, c.alias cuenta, t.nombre tienda FROM log_integracion l
           LEFT JOIN cuentas_ml c ON c.id = l.cuenta_ml_id LEFT JOIN tiendas_woo t ON t.id = l.tienda_woo_id
          WHERE $where ORDER BY l.id DESC",
        $par, 50
    );
    return ['pg' => $pg, 'filtros' => [
        ['nombre' => 'destino', 'etiqueta' => 'Cuenta o tienda', 'opciones' => opciones_destinos()],
        ['nombre' => 'resultado', 'etiqueta' => 'Resultado', 'opciones' => ['error' => 'Con error', '429' => 'Demasiadas llamadas (429)']],
    ]];
}

/* ---------- Tiendas WooCommerce ---------- */

function datos_tiendas_woo(): array
{
    $editar = entero($_GET['tienda'] ?? 0);
    $t = $editar ? fila('SELECT id, nombre, url_base, estados_que_crean_venta, activo, canal_id FROM tiendas_woo WHERE id = ?', [$editar]) : null;
    return [
        'tiendas' => filas('SELECT t.id, t.nombre, t.url_base, t.activo, t.sincronizar_stock, t.estados_que_crean_venta, t.ultimo_webhook, c.nombre canal
                              FROM tiendas_woo t JOIN canales_venta c ON c.id = t.canal_id ORDER BY t.nombre'),
        'tienda' => $t,
        'url_app' => rtrim((string)config('url', ''), '/'),
        'requisitos' => problemas_integraciones(),
    ];
}

/**
 * Alta o edición de una tienda. Llaves y secreto se guardan cifrados; en la edición, un campo vacío
 * conserva el valor guardado (nunca se muestran de regreso). El alta crea el canal "Página: nombre".
 */
function guardar_tienda_woo(array $f, array $u): int
{
    if ($p = problemas_integraciones()) throw new RuntimeException('No se pueden guardar llaves todavía: ' . implode(' ', $p));
    $id = entero($f['id'] ?? 0);
    $actual = $id ? fila('SELECT * FROM tiendas_woo WHERE id = ?', [$id]) : null;
    if ($id && !$actual) throw new RuntimeException('Esa tienda no existe.');

    $nombre = mb_substr(trim((string)($f['nombre'] ?? '')), 0, 60);
    if ($nombre === '') throw new RuntimeException('Escribe el nombre de la tienda.');
    $url = rtrim(trim((string)($f['url_base'] ?? '')), '/');
    if (!preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}(/[\w./-]*)?$#i', $url)) throw new RuntimeException('La dirección debe empezar con https:// (por ejemplo https://xtremechiwas.com).');
    $estados = array_values(array_intersect(array_keys(ESTADOS_WOO_VENTA), array_map('strval', (array)($f['estados'] ?? []))));
    if (!$estados) throw new RuntimeException('Elige al menos un estado de pedido que crea venta.');
    $secretos = [];
    foreach (['consumer_key' => 'la consumer key', 'consumer_secret' => 'el consumer secret', 'webhook_secret' => 'el secreto del webhook'] as $campo => $texto) {
        $v = trim((string)($f[$campo] ?? ''));
        if ($v === '' && !$actual) throw new RuntimeException("Falta $texto.");
        if ($v !== '') {
            if (mb_strlen($v) > 200) throw new RuntimeException('Revisa ' . $texto . ': es demasiado largo.');
            if ($campo === 'consumer_key' && !str_starts_with($v, 'ck_')) throw new RuntimeException('La consumer key de WooCommerce empieza con ck_.');
            if ($campo === 'consumer_secret' && !str_starts_with($v, 'cs_')) throw new RuntimeException('El consumer secret de WooCommerce empieza con cs_.');
            $secretos[$campo . '_cifrado'] = cifrar($v);
        }
    }
    $activo = !empty($f['activo']) || !$actual ? 1 : 0;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($actual) {
            $sets = ['nombre' => $nombre, 'url_base' => $url, 'estados_que_crean_venta' => implode(',', $estados), 'activo' => $activo] + $secretos;
            if (!$activo) $sets['sincronizar_stock'] = 0;
            q('UPDATE tiendas_woo SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($sets))) . ' WHERE id = ?', array_merge(array_values($sets), [$id]));
            if ($nombre !== $actual['nombre']) q('UPDATE canales_venta SET nombre = ? WHERE id = ?', [mb_substr('Página: ' . $nombre, 0, 60), (int)$actual['canal_id']]);
            $cambios = cambios_campos(
                ['nombre' => $actual['nombre'], 'dirección' => $actual['url_base'], 'estados' => $actual['estados_que_crean_venta'], 'activa' => $actual['activo'] ? 'sí' : 'no'],
                ['nombre' => $nombre, 'dirección' => $url, 'estados' => implode(',', $estados), 'activa' => $activo ? 'sí' : 'no']
            );
            if ($secretos) $cambios .= ($cambios ? '; ' : '') . 'cambió ' . implode(', ', array_map(fn($k) => str_replace(['_cifrado', '_'], ['', ' '], $k), array_keys($secretos)));
            bitacora('integracion', $u['nombre'] . ' editó la tienda ' . $nombre . ($cambios ? ": $cambios" : ''), 'tienda_woo', $id);
        } else {
            $canal = mayus(mb_substr('Página: ' . $nombre, 0, 60));
            $canal_id = (int)valor('SELECT id FROM canales_venta WHERE nombre = ?', [$canal]);
            if (!$canal_id) {
                q('INSERT INTO canales_venta (nombre, pide_numero_venta, orden) VALUES (?, 1, (SELECT o FROM (SELECT COALESCE(MAX(orden), 0) + 1 o FROM canales_venta) x))', [$canal]);
                $canal_id = (int)$pdo->lastInsertId();
            }
            q('INSERT INTO tiendas_woo (nombre, url_base, canal_id, consumer_key_cifrado, consumer_secret_cifrado, webhook_secret_cifrado, estados_que_crean_venta)
               VALUES (?,?,?,?,?,?,?)',
                [$nombre, $url, $canal_id, $secretos['consumer_key_cifrado'], $secretos['consumer_secret_cifrado'], $secretos['webhook_secret_cifrado'], implode(',', $estados)]);
            $id = (int)$pdo->lastInsertId();
            bitacora('integracion', $u['nombre'] . " dio de alta la tienda $nombre ($url) con su canal \"$canal\"", 'tienda_woo', $id);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        if ($ex instanceof PDOException && str_contains($ex->getMessage(), '1062')) throw new RuntimeException('Ya hay una tienda o un canal con ese nombre.');
        throw $ex;
    }
    return $id;
}

/** "colchón de "0" a "2", tope de "sin tope" a "5"" solo con los campos que cambiaron ('' si ninguno). */
function cambios_campos(array $antes, array $despues): string
{
    $out = [];
    foreach ($despues as $k => $v) if ((string)($antes[$k] ?? '') !== (string)$v) $out[] = $k . ' ' . antes_despues($antes[$k] ?? null, $v);
    return implode(', ', $out);
}


/** Redirección a otro sitio (Mercado Libre). Solo https. */
function redirigir_externo(string $url): void
{
    if (!str_starts_with($url, 'https://')) throw new RuntimeException('Dirección no válida.');
    header('Location: ' . $url, true, 303);
    exit;
}

/* ---------- Regreso de la autorización de Mercado Libre · ?p=ml_callback ---------- */

function pagina_ml_callback(string $metodo): void
{
    exigir('integraciones');
    $error = (string)($_GET['error'] ?? '');
    try {
        if ($error !== '') throw new RuntimeException('Mercado Libre no autorizó la conexión' . ($error === 'access_denied' ? ' (se canceló).' : ': ' . mb_substr($error, 0, 60)));
        $c = ml_completar_conexion((string)($_GET['state'] ?? ''), (string)($_GET['code'] ?? ''), usuario());
        $ev = ml_iniciar_importacion((int)$c['id']);
        flash('Cuenta ' . $c['alias'] . ' conectada como ' . ($c['nickname'] ?: $c['ml_user_id']) . '.'
            . ($ev ? ' Sus publicaciones se están importando.' : '') . ' La sincronización de stock sigue apagada hasta que la enciendas.');
    } catch (Throwable $ex) {
        flash(mensaje_error($ex), 'error');
    }
    redirigir('?p=integraciones');
}

/* ---------- Avisos ---------- */

const TIPOS_AVISO = [
    'cancelada_armada' => 'Cancelada pero ya armada',
    'cancelada_despachada' => 'Cancelada ya despachada',
    'salio_sin_proceso' => 'Salió sin completar en bodega',
    'sobreventa' => 'Sobreventa',
    'venta_sin_ligar' => 'Renglón sin producto',
    'pack_cancelado_parcial' => 'Carrito cancelado en parte',
    'pack_orden_nueva' => 'Carrito con orden nueva',
    'sombra_cancelada' => 'Cancelada en ML (sombra)',
    'stock_diferente' => 'Stock distinto 3 noches',
    'reembolso_parcial' => 'Reembolso parcial en la tienda',
];

function datos_avisos(): array
{
    $ver = ($_GET['ver'] ?? '') === 'atendidos' ? 'atendidos' : 'pendientes';
    $w = $ver === 'atendidos' ? 'a.atendido IS NOT NULL' : 'a.atendido IS NULL';
    $pg = paginar(
        "SELECT COUNT(*) FROM avisos_integracion a WHERE $w",
        "SELECT a.*, v.folio, v.estado venta_estado, u.nombre atendido_nombre, c.alias cuenta, t.nombre tienda
           FROM avisos_integracion a LEFT JOIN ventas v ON v.id = a.venta_id LEFT JOIN usuarios u ON u.id = a.atendido_por
           LEFT JOIN cuentas_ml c ON c.id = a.cuenta_ml_id LEFT JOIN tiendas_woo t ON t.id = a.tienda_woo_id
          WHERE $w ORDER BY " . ($ver === 'atendidos' ? 'a.atendido DESC' : 'a.urgente DESC, a.creado'),
        [], 30
    );
    return ['pg' => $pg, 'ver' => $ver];
}

/* ---------- Modo sombra ---------- */

function datos_sombra(): array
{
    $w = ['1=1'];
    $par = [];
    $destino = is_string($_GET['destino'] ?? null) ? $_GET['destino'] : '';
    if (preg_match('/^ml(\d+)$/', $destino, $m)) { $w[] = 's.cuenta_ml_id = ?'; $par[] = (int)$m[1]; }
    $res = is_string($_GET['resultado'] ?? null) ? $_GET['resultado'] : '';
    if ($res === 'falta') $w[] = "s.venta_id IS NULL AND COALESCE(s.estado_externo, '') <> 'cancelled' AND s.es_full = 0";
    elseif ($res === 'diferente') $w[] = 's.diferencia IS NOT NULL';
    elseif ($res === 'coincide') $w[] = 's.venta_id IS NOT NULL AND s.diferencia IS NULL';
    $where = implode(' AND ', $w);
    $pg = paginar(
        "SELECT COUNT(*) FROM ml_sombra s WHERE $where",
        "SELECT s.*, c.alias cuenta, v.folio, v.estado venta_estado FROM ml_sombra s JOIN cuentas_ml c ON c.id = s.cuenta_ml_id
           LEFT JOIN ventas v ON v.id = s.venta_id WHERE $where ORDER BY s.fecha_venta DESC, s.id DESC",
        $par, 30
    );
    $hace = date('Y-m-d H:i:s', time() - 7 * 86400);
    $resumen = filas("SELECT c.id, c.alias, c.modo_ventas,
                             COUNT(s.id) ordenes,
                             COALESCE(SUM(s.venta_id IS NOT NULL AND s.diferencia IS NULL), 0) coinciden,
                             COALESCE(SUM(s.diferencia IS NOT NULL), 0) diferentes,
                             COALESCE(SUM(s.venta_id IS NULL AND COALESCE(s.estado_externo, '') <> 'cancelled' AND s.es_full = 0), 0) sin_captura,
                             COALESCE(SUM(s.sin_ligar > 0), 0) con_sin_ligar
                        FROM cuentas_ml c LEFT JOIN ml_sombra s ON s.cuenta_ml_id = c.id AND s.creado >= ?
                       WHERE c.estado_conexion IN ('conectada','pausada')
                       GROUP BY c.id, c.alias, c.modo_ventas ORDER BY c.alias", [$hace]);
    // Ventas de ML capturadas a mano en 7 días que ML no reportó (posible número mal escrito o venta de otra cuenta).
    $sin_orden = filas("SELECT v.id, v.folio, v.numero_venta, v.fecha_venta, c.alias cuenta FROM ventas v JOIN cuentas_ml c ON c.id = v.cuenta_ml_id
                         WHERE c.modo_ventas = 'sombra' AND c.estado_conexion IN ('conectada','pausada') AND v.origen = 'manual' AND v.estado <> 'cancelada'
                           AND v.creado >= ? AND v.creado < NOW() - INTERVAL 2 HOUR
                           AND NOT EXISTS (SELECT 1 FROM ml_sombra s WHERE s.venta_id = v.id)
                         ORDER BY v.creado DESC LIMIT 50", [$hace]);
    return ['pg' => $pg, 'resumen' => $resumen, 'sin_orden' => $sin_orden, 'filtros' => [
        ['nombre' => 'destino', 'etiqueta' => 'Cuenta', 'opciones' => array_filter(opciones_destinos(), fn($k) => str_starts_with($k, 'ml'), ARRAY_FILTER_USE_KEY)],
        ['nombre' => 'resultado', 'etiqueta' => 'Resultado', 'opciones' => ['falta' => 'Sin capturar a mano', 'diferente' => 'Con piezas distintas', 'coincide' => 'Coinciden']],
    ]];
}

/* ---------- Resolver un renglón sin producto · ?p=integraciones&partida=N ---------- */

function pantalla_resolver_partida(int $partida_id, string $metodo): void
{
    exigir('integraciones');
    $pa = fila("SELECT vp.*, v.folio, v.estado, v.es_full, v.origen, pu.titulo pub_titulo, pu.externo_id, pu.producto_id pub_producto
                  FROM venta_partidas vp JOIN ventas v ON v.id = vp.venta_id LEFT JOIN publicaciones pu ON pu.id = vp.publicacion_id WHERE vp.id = ?", [$partida_id]);
    if (!$pa) { http_response_code(404); vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese renglón no existe.']); return; }
    if ($metodo === 'POST') {
        try {
            resolver_partida_externa($partida_id, entero($_POST['producto_id'] ?? 0), usuario(), !empty($_POST['ligar_publicacion']));
            flash('Listo: el renglón ya tiene producto' . (!$pa['es_full'] && $pa['estado'] === 'pendiente_surtir' ? ' y sus piezas quedaron apartadas.' : '.'));
            redirigir('?p=integraciones&tab=revision');
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            redirigir('?p=integraciones&partida=' . $partida_id);
        }
    }
    $buscado = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($buscado === '' && $pa['sku_externo']) $buscado = (string)$pa['sku_externo'];
    vista('partida_resolver', [
        'titulo' => 'Renglón sin producto',
        'pa' => $pa,
        'buscado' => $buscado,
        'resultados' => $buscado !== '' ? buscar_productos($buscado, 20) : [],
    ]);
}

/* ---------- API: llaves ---------- */

function datos_llaves_api(): array
{
    // La llave recién creada se muestra una sola vez.
    $nueva = $_SESSION['llave_api_nueva'] ?? null;
    unset($_SESSION['llave_api_nueva']);
    return [
        'llaves' => filas('SELECT l.*, u.nombre creada_por_nombre, (SELECT COALESCE(SUM(peticiones), 0) FROM api_uso WHERE llave_id = l.id AND minuto >= NOW() - INTERVAL 1 DAY) uso_dia
                             FROM llaves_api l LEFT JOIN usuarios u ON u.id = l.creada_por ORDER BY l.activa DESC, l.nombre'),
        'llave_nueva' => is_string($nueva) ? $nueva : null,
        'url_app' => rtrim((string)config('url', ''), '/'),
    ];
}
