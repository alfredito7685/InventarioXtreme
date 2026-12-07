<?php
declare(strict_types=1);

// Controladores por área (sección 6): este archivo carga los demás.
require __DIR__ . '/controladores/productos.php';
require __DIR__ . '/controladores/listas.php';
require __DIR__ . '/controladores/movimientos.php';
require __DIR__ . '/controladores/ventas.php';
require __DIR__ . '/controladores/notas.php';
require __DIR__ . '/controladores/resurtir.php';
require __DIR__ . '/controladores/cuentas.php';
require __DIR__ . '/controladores/compras.php';
require __DIR__ . '/controladores/conteo.php';
require __DIR__ . '/controladores/integraciones.php';
require __DIR__ . '/controladores/ml.php';
require __DIR__ . '/controladores/telegram.php';
require __DIR__ . '/controladores/full.php';
require __DIR__ . '/controladores/guia.php';
require __DIR__ . '/controladores/secciones.php';

/* ---------- Acceso ---------- */

function pagina_primer_admin(string $metodo): void
{
    if ((int)valor('SELECT COUNT(*) FROM usuarios') > 0) redirigir('?p=login');
    $error = null;
    if ($metodo === 'POST') {
        $nombre = trim($_POST['nombre'] ?? '');
        $usuario = mb_strtolower(trim($_POST['usuario'] ?? ''));
        $pass = (string)($_POST['pass'] ?? '');
        if ($nombre === '' || !preg_match('/^[a-z0-9._-]{3,50}$/', $usuario)) $error = 'Escribe nombre y un usuario de 3 a 50 letras o números, sin espacios.';
        elseif (strlen($pass) < 10) $error = 'La contraseña debe tener al menos 10 caracteres.';
        else {
            q('INSERT INTO usuarios (nombre, usuario, email, pass_hash, rol) VALUES (?,?,?,?,?)',
                [$nombre, $usuario, trim($_POST['email'] ?? '') ?: null, password_hash($pass, PASSWORD_DEFAULT), 'admin']);
            $nuevo = (int)db()->lastInsertId();
            bitacora('usuario_alta', "Se creó el primer administrador: $nombre", 'usuario', $nuevo, $nuevo);
            flash('Administrador creado. Ya puedes entrar.');
            redirigir('?p=login');
        }
    }
    vista('primer_admin', ['error' => $error, 'titulo' => 'Crear administrador', 'sin_menu' => true]);
}

function pagina_login(string $metodo): void
{
    if (usuario()) redirigir('?p=inicio');
    $error = null;
    if ($metodo === 'POST') {
        $usuario = mb_strtolower(mb_substr(trim((string)($_POST['usuario'] ?? '')), 0, 50));
        $ip = ip_cliente();
        $fallos = (int)valor('SELECT COUNT(*) FROM intentos_login WHERE (ip = ? OR usuario = ?) AND creado > NOW() - INTERVAL 15 MINUTE', [$ip, $usuario]);
        if ($fallos >= 8) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
            bitacora('acceso_fallido', "Entrada bloqueada por demasiados intentos con el usuario \"$usuario\"", 'usuario', null, null);
        } else {
            $u = fila('SELECT id, nombre, pass_hash FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]);
            if ($u && password_verify((string)($_POST['pass'] ?? ''), $u['pass_hash'])) {
                $uid = (int)$u['id'];
                abrir_sesion_registrada($uid);
                q('DELETE FROM intentos_login WHERE usuario = ?', [$usuario]);
                if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), $uid]);
                }
                bitacora('acceso', $u['nombre'] . ' entró desde ' . describir_agente((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 'usuario', $uid, $uid);
                redirigir('?p=inicio');
            }
            q('INSERT INTO intentos_login (ip, usuario) VALUES (?,?)', [$ip, $usuario]);
            // Se registra el usuario intentado y la IP; nunca la contraseña.
            $existe = valor('SELECT id FROM usuarios WHERE usuario = ?', [$usuario]);
            bitacora('acceso_fallido', "Contraseña o usuario incorrectos con el usuario \"$usuario\"", 'usuario', $existe ? (int)$existe : null, null);
            $error = 'Usuario o contraseña incorrectos.';
        }
    }
    vista('login', ['error' => $error, 'titulo' => 'Entrar', 'sin_menu' => true]);
}

/** Salir: cierra la sesión registrada y la de PHP. */
function pagina_salir(string $metodo): void
{
    $u = usuario();
    $id = sesion_actual_id();
    if ($id) cerrar_sesion_registrada($id);
    if ($u) bitacora('salida', $u['nombre'] . ' salió del sistema', 'usuario', (int)$u['id'], (int)$u['id']);
    $_SESSION = [];
    session_destroy();
    redirigir('?p=login');
}

/* ---------- Inicio ---------- */

function pagina_inicio(string $metodo): void
{
    $u = usuario();
    // Los reportes ya no viven aquí (idea 8): la liga vieja manda a su pantalla.
    if (($_GET['tab'] ?? '') === 'reportes') redirigir('?' . http_build_query(['p' => 'reportes'] + array_diff_key($_GET, ['p' => 1, 'tab' => 1])));
    $etapas = pedidos_por_etapa(date('Y-m-d'), date('Y-m-d', strtotime('+1 day')));
    vista('inicio', [
        'titulo' => 'Inicio',
        'saludo' => saludo() . ', ' . explode(' ', trim($u['nombre']))[0],
        'guia_visible' => guia_visible(),
        'arranque' => puede('usuarios') ? pasos_arranque() : null,
        'etapas' => $etapas,
        'resurtir' => puede('resurtir') ? contar_resurtir() : null,
        'por_vencer' => puede_alguno('ventas_validar', 'ventas_empacar_despachar') ? ventas_por_vencer() : 0,
        'conteos' => puede('conteo_aprobar') ? contar_conteos_por_aprobar() : 0,
        'full' => puede_alguno('full_planear', 'full_preparar') ? resumen_full() : null,
        'botones_rol' => puede('dashboard') ? [] : botones_rol($etapas),
    ]);
}

/**
 * "Para empezar a usar el sistema" (idea 6): 4 pasos que se marcan solos; la tarjeta desaparece al terminar.
 * [[hecho, título, texto, liga, botón], …]
 */
function pasos_arranque(): array
{
    $cuentas = (int)valor('SELECT COUNT(*) FROM usuarios WHERE activo = 1 AND usuario <> ?', [USUARIO_INTEGRACIONES]);
    $productos = (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1');
    $ubicaciones = (int)valor('SELECT COUNT(*) FROM ubicaciones');
    $ml = (int)valor("SELECT COUNT(*) FROM cuentas_ml WHERE estado_conexion = 'conectada'");
    $ml_total = (int)valor('SELECT COUNT(*) FROM cuentas_ml WHERE activo = 1');
    return [
        [$cuentas > 1, 'Crear cuentas del equipo', $cuentas > 1 ? "$cuentas cuentas activas" : 'Una para cada persona: así queda quién hizo qué.', '?p=usuarios&nueva=1', 'Crear cuenta'],
        [$productos > 0, 'Importar productos', $productos ? number_format($productos) . ' productos' : 'Subir CSV o Google Sheets.', '?p=importar', 'Importar'],
        [$ubicaciones > 0, 'Dar de alta anaqueles', $ubicaciones ? "$ubicaciones ubicaciones" : 'Pisos y secciones donde se guarda la mercancía.', '?p=listas&tab=ubicacion', 'Agregar ubicaciones'],
        [$ml > 0, 'Conectar Mercado Libre', $ml ? "$ml de " . max($ml, $ml_total) . ' cuentas conectadas' : 'Agregar las ' . ($ml_total ?: 11) . ' cuentas.', '?p=integraciones', 'Conectar'],
    ];
}

/** Botones grandes de la pantalla de inicio de bodega y paquetería (idea 4): [texto, sub, url, número]. */
function botones_rol(array $etapas): array
{
    $b = [];
    $modos = modos_escanear();
    $de_escaneo = array_filter($modos, fn($m) => $m['clave'] !== 'conteo');
    if ($de_escaneo) $b[] = ['Escanear', 'entradas, devoluciones, dañados', '?p=' . array_values($de_escaneo)[0]['url'], null];
    if (puede('ventas_validar')) $b[] = ['Pedidos por surtir', 'buscar y escanear', '?p=salidas&estado=pendiente_surtir', $etapas['pendiente_surtir']];
    if (puede('ventas_empacar_despachar')) {
        $b[] = ['Por empacar', 'empacar y poner guía', '?p=salidas&estado=surtida', $etapas['surtida']];
        $b[] = ['Por entregar', 'dar a paquetería o Full', '?p=salidas&estado=empacada', $etapas['empacada']];
    }
    if (puede('conteo')) $b[] = ['Contar anaquel', 'conteo físico', '?p=conteo', null];
    if (puede_alguno('full_planear', 'full_preparar')) {
        $b[] = ['Por modelo (SKU)', 'Full por cuenta y mínimos', '?p=full_sku', null];
        $b[] = ['Envíos a Full', 'armar, preparar y enviar', '?p=full', resumen_full()['por_agotarse'] ?: null];
    }
    if (puede('ver')) $b[] = ['Buscar producto', 'existencia y ubicación', '?p=inventario', null];
    return $b;
}

/* ---------- Escanear ---------- */

function pagina_escanear(string $metodo): void
{
    exigir('ver');
    // El escáner rápido hace Salida, Ajuste y Chequeo (y Entrada o Devolución si llega ?modo=); la barra de arriba elige.
    $pedido = is_string($_GET['modo'] ?? null) ? $_GET['modo'] : '';
    $rapidos = array_values(array_filter(['salida', 'ajuste', 'chequeo'], 'puede'));
    if (in_array($pedido, ['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo'], true) && puede($pedido)) $modo = $pedido;
    elseif ($rapidos) $modo = $rapidos[0];
    elseif (modos_escanear()) redirigir('?p=' . modos_escanear()[0]['url']);
    else { http_response_code(403); vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'Tu rol no puede escanear.']); return; }
    $_GET['modo'] = $modo; // para resaltar su botón en la barra
    vista('escanear', ['titulo' => 'Escanear · ' . (TIPOS_MOVIMIENTO[$modo] ?? 'Chequeo'), 'modo' => $modo]);
}

function api_producto(array $p): array
{
    return [
        'id' => (int)$p['id'], 'sku' => $p['sku'], 'nombre' => $p['nombre'], 'marca' => $p['marca'] ?? null,
        'descripcion' => descripcion_producto($p), 'ubicacion' => texto_ubicacion($p['piso'] ?? null, $p['seccion'] ?? null),
        'stock' => (int)$p['stock'], 'stock_min' => (int)$p['stock_min'], 'es_kit' => (bool)$p['es_kit'],
        'reservado' => (int)($p['reservado'] ?? 0), 'disponible' => disponible_producto($p),
        // Precio de venta: lo propone la nota de venta (quien registra ventas lo puede cambiar ahí).
        'precio' => puede('ventas_registrar') && isset($p['precio']) && $p['precio'] !== null ? (float)$p['precio'] : null,
    ];
}

function pagina_api_buscar(string $metodo): void
{
    exigir('ver');
    // Por defecto solo códigos exactos (escáner). Con &texto=1 también busca por nombre, marca, SKU y códigos.
    $buscado = (string)($_GET['codigo'] ?? '');
    $res = ($_GET['texto'] ?? '') === '1' ? buscar_productos($buscado) : buscar_por_codigo($buscado);
    json_respuesta(['productos' => array_map('api_producto', $res)]);
}

function pagina_api_mover(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    $tipo = (string)($_POST['tipo'] ?? '');
    if (!isset(TIPOS_MOVIMIENTO[$tipo]) || !puede($tipo)) json_respuesta(['error' => 'Tu rol no puede hacer este movimiento.'], 403);
    try {
        $movs = registrar_movimiento(
            entero($_POST['producto_id'] ?? 0), $tipo, entero($_POST['cantidad'] ?? 1, 1),
            mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120),
            mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 255),
            (int)usuario()['id'],
            ['motivo' => (string)($_POST['motivo'] ?? ''), 'id_cliente' => id_cliente_valido($_POST['id_cliente'] ?? null)]
        );
        json_respuesta(['ok' => true, 'movimientos' => movimientos_para_api($movs)]);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}

/** Movimientos creados + el producto como quedó, para las respuestas JSON. */
function movimientos_para_api(array $movs): array
{
    $out = [];
    foreach ($movs as $m) {
        $p = producto((int)$m['producto_id']);
        $out[] = $m + ['producto' => $p ? api_producto($p) : null];
    }
    return $out;
}

/** Mensaje para el usuario: los errores de base de datos no se muestran tal cual (se registran). */
function mensaje_error(Throwable $ex): string
{
    if ($ex instanceof PDOException) {
        error_log('BD: ' . $ex->getMessage());
        return 'No se pudo guardar. Intenta de nuevo.';
    }
    return $ex->getMessage();
}

function pagina_api_chequeo(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    exigir('chequeo');
    $codigo = limpiar_codigo($_POST['codigo'] ?? '');
    $esperado = entero($_POST['esperado_id'] ?? 0) ?: null;
    $elegido = entero($_POST['producto_id'] ?? 0) ?: null;
    $res = buscar_por_codigo($codigo);
    if ($elegido) $res = array_values(array_filter($res, fn($r) => (int)$r['id'] === $elegido));
    if (!$res) {
        $resultado = 'no_encontrado';
        $pid = null;
    } elseif ($esperado) {
        $ids = array_map(fn($r) => (int)$r['id'], $res);
        $resultado = in_array($esperado, $ids, true) ? 'ok' : 'no_coincide';
        $pid = in_array($esperado, $ids, true) ? $esperado : (int)$res[0]['id'];
    } else {
        $resultado = 'ok';
        $pid = (int)$res[0]['id'];
    }
    q('INSERT INTO chequeos (codigo, producto_id, esperado_id, resultado, referencia, usuario_id) VALUES (?,?,?,?,?,?)',
        [$codigo, $pid, $esperado, $resultado, mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120) ?: null, usuario()['id']]);
    json_respuesta([
        'resultado' => $resultado,
        'productos' => array_map('api_producto', $res),
        'esperado' => $esperado ? api_producto(producto($esperado)) : null,
    ]);
}

function pagina_api_deshacer(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    exigir('deshacer');
    try {
        $r = deshacer_movimiento(entero($_POST['id'] ?? 0), usuario());
        json_respuesta(['ok' => true] + $r);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}

/** Números del menú según los permisos: alertas abiertas, por resurtir y ventas por validar. */
function contadores_menu(): array
{
    $c = [];
    if (puede('alertas')) $c['alertas'] = contar_alertas_abiertas();
    if (puede('resurtir')) $c['resurtir'] = contar_resurtir();
    // Pedidos: lo que le toca a cada quien (bodega surte; paquetería empaca y entrega).
    if (puede('ventas_validar')) $c['salidas'] = (int)valor("SELECT COUNT(*) FROM ventas WHERE estado = 'pendiente_surtir'");
    elseif (puede('ventas_empacar_despachar')) $c['salidas'] = (int)valor("SELECT COUNT(*) FROM ventas WHERE estado IN ('surtida','empacada')");
    if (es_admin_principal()) $c['actividad'] = actividad_nueva(1)['total'];
    if (puede('conteo_aprobar')) $c['conteo'] = contar_conteos_por_aprobar();
    if (puede('integraciones')) $c['integraciones'] = (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE estado = 'error'") + contar_avisos_pendientes();
    return $c;
}

/** Endpoint ligero para refrescar los contadores del menú. */
function pagina_api_contadores(string $metodo): void
{
    json_respuesta(contadores_menu());
}

// Nombre anterior; se conserva por compatibilidad.
function pagina_api_alertas(string $metodo): void
{
    json_respuesta(['abiertas' => puede('alertas') ? contar_alertas_abiertas() : 0]);
}

/* ---------- Alertas ---------- */

function pagina_alertas(string $metodo): void
{
    exigir('alertas');
    if ($metodo === 'POST') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($ids) {
            q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW(), resuelta_por = ? WHERE estado = 'abierta' AND id IN (" . implode(',', $ids) . ')', [usuario()['id']]);
            flash(count($ids) . ' alerta(s) marcadas como atendidas.');
        }
        redirigir(url_pagina());
    }
    $u = usuario();
    $estado = ($_GET['estado'] ?? 'abierta') === 'resuelta' ? 'resuelta' : 'abierta';
    $where = ['a.estado = ?'];
    $par = [$estado];
    if ($u['rol'] !== 'admin') { $where[] = "FIND_IN_SET(?, REPLACE(r.roles, ' ', ''))"; $par[] = $u['rol']; }
    if (!empty($_GET['regla'])) { $where[] = 'r.id = ?'; $par[] = entero($_GET['regla']); }
    $rows = filas(
        'SELECT a.*, r.nombre regla, r.tipo, p.id pid, p.sku, p.nombre, mc.valor marca, p.stock, p.stock_min
           FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
          WHERE ' . implode(' AND ', $where) . ' ORDER BY a.creada DESC LIMIT 500', $par);
    $reglas = filas('SELECT id, nombre FROM reglas_alerta ORDER BY nombre');
    vista('alertas', compact('rows', 'estado', 'reglas') + ['titulo' => 'Alertas']);
}

function pagina_reglas(string $metodo): void
{
    exigir('reglas');
    if ($metodo === 'POST') {
        $accion = $_POST['accion'] ?? '';
        try {
            if ($accion === 'guardar') {
                $tipo = (string)($_POST['tipo'] ?? '');
                if (!isset(TIPOS_ALERTA[$tipo])) throw new RuntimeException('Tipo de alerta no válido.');
                $alcance = in_array($_POST['alcance'] ?? '', ['todos', 'linea', 'marca', 'sku'], true) ? $_POST['alcance'] : 'todos';
                $valor = trim((string)($_POST['alcance_valor'] ?? ''));
                if ($alcance !== 'todos' && $valor === '') throw new RuntimeException('Escribe la línea, la marca o el SKU al que aplica.');
                $umbral = trim((string)($_POST['umbral'] ?? ''));
                if (in_array($tipo, ['stock_menor_a', 'ajuste_grande', 'sin_movimiento'], true) && !is_numeric($umbral)) throw new RuntimeException('Esta alerta necesita un número.');
                $roles = array_intersect((array)($_POST['roles'] ?? []), array_keys(NOMBRES_ROL));
                if (!$roles) $roles = ['admin'];
                $canales = array_values(array_intersect(array_keys(CANALES_ALERTA), (array)($_POST['canales'] ?? [])));
                if (!$canales) throw new RuntimeException('Elige por dónde avisa: correo, WhatsApp o los dos.');
                $nombre = trim((string)($_POST['nombre'] ?? '')) ?: TIPOS_ALERTA[$tipo][0];
                $datos = [$nombre, $tipo, $alcance, $alcance === 'todos' ? null : $valor, is_numeric($umbral) ? $umbral : null,
                          implode(',', $roles), trim((string)($_POST['correos'] ?? '')) ?: null, implode(',', $canales), isset($_POST['activa']) ? 1 : 0];
                $id = entero($_POST['id'] ?? 0);
                if ($id) q('UPDATE reglas_alerta SET nombre=?, tipo=?, alcance=?, alcance_valor=?, umbral=?, roles=?, correos=?, canales=?, activa=? WHERE id=?', array_merge($datos, [$id]));
                else q('INSERT INTO reglas_alerta (nombre, tipo, alcance, alcance_valor, umbral, roles, correos, canales, activa, creado_por) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge($datos, [usuario()['id']]));
                evaluar_todas_las_alertas();
                flash('Alerta guardada y revisada contra todo el inventario. Después se revisa en cada movimiento y cada hora.');
            } elseif ($accion === 'borrar') {
                q('DELETE FROM reglas_alerta WHERE id = ?', [entero($_POST['id'] ?? 0)]);
                flash('Alerta borrada.');
            } elseif ($accion === 'ajustes' && usuario()['rol'] === 'admin') {
                foreach (['dias_reabasto' => [1, 365], 'dias_historial' => [14, 365], 'factor_acelerada' => [1, 20], 'min_piezas_acelerada' => [1, 1000]] as $k => [$mn, $mx]) {
                    $v = (float)($_POST[$k] ?? 0);
                    if ($v < $mn || $v > $mx) throw new RuntimeException("Valor fuera de rango en $k.");
                    q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', [$k, (string)$v]);
                }
                flash('Ajustes guardados.');
            } elseif ($accion === 'revisar_ahora') {
                evaluar_todas_las_alertas();
                flash('Revisión completa terminada.');
            }
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirigir('?p=reglas');
    }
    $editar = !empty($_GET['id']) ? fila('SELECT * FROM reglas_alerta WHERE id = ?', [entero($_GET['id'])]) : null;
    $reglas = filas("SELECT r.*, (SELECT COUNT(*) FROM alertas a WHERE a.regla_id = r.id AND a.estado = 'abierta') abiertas FROM reglas_alerta r ORDER BY r.activa DESC, r.nombre");
    vista('reglas', compact('reglas', 'editar') + ['titulo' => 'Crear y editar alertas']);
}

/* ---------- Stock mínimo sugerido ---------- */

function pagina_sugeridos(string $metodo): void
{
    exigir('sugeridos');
    // Mínimos sugeridos vive dentro de Por resurtir (filtro "Mínimos sugeridos"); aquí solo se aplican en bloque.
    if ($metodo !== 'POST') redirigir('?p=resurtir&ver=sugeridos');
    $n = 0;
    $quien = usuario()['nombre'];
    foreach ((array)($_POST['aplicar'] ?? []) as $pid => $valor) {
        $p = fila('SELECT id, nombre, stock_min FROM productos WHERE id = ?', [entero($pid)]);
        if (!$p) continue;
        $nuevo = max(0, entero($valor)) ?: null;
        if ((int)$p['stock_min'] === (int)$nuevo) continue;
        q('UPDATE productos SET stock_min = ? WHERE id = ?', [$nuevo, $p['id']]);
        bitacora('producto_cambio', "$quien cambió el mínimo de \"{$p['nombre']}\" " . antes_despues($p['stock_min'] ?: 'sin aviso', $nuevo ?? 'sin aviso') . ' (mínimos sugeridos)', 'producto', (int)$p['id']);
        $n++;
    }
    flash("Stock mínimo actualizado en $n producto(s).");
    redirigir(is_string($_POST['volver'] ?? null) && str_starts_with($_POST['volver'], '?p=resurtir') ? $_POST['volver'] : '?p=resurtir&ver=sugeridos');
}

/* ---------- Historial ---------- */

// Filtro "Movimiento" del Historial (5.8). La salida se separa en "por venta" y "sin venta".
const FILTRO_MOVIMIENTO_HISTORIAL = [
    'entrada' => ['Entrada', "m.tipo = 'entrada'"],
    'devolucion' => ['Devolución', "m.tipo = 'devolucion'"],
    'danado' => ['Dañado', "m.tipo = 'danado'"],
    'salida_venta' => ['Salida por venta', "m.tipo = 'salida' AND m.venta_id IS NOT NULL"],
    'salida' => ['Salida (sin venta)', "m.tipo = 'salida' AND m.venta_id IS NULL"],
    'ajuste' => ['Ajuste', "m.tipo = 'ajuste'"],
    'envio_full' => ['Envío a Full', "m.tipo = 'envio_full'"],
    'retorno_full' => ['Retorno de Full', "m.tipo = 'retorno_full'"],
];

/** WHERE del Historial: fechas, movimiento, canal, vendedor, quién y producto. */
function filtros_historial(): array
{
    $w = ['1=1'];
    $par = [];
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-7 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    $w[] = 'm.creado >= ?'; $par[] = $desde . ' 00:00:00';
    $w[] = 'm.creado <= ?'; $par[] = $hasta . ' 23:59:59';
    $tipo = is_string($_GET['tipo'] ?? null) ? $_GET['tipo'] : '';
    if (isset(FILTRO_MOVIMIENTO_HISTORIAL[$tipo])) $w[] = '(' . FILTRO_MOVIMIENTO_HISTORIAL[$tipo][1] . ')';
    foreach (['usuario' => 'm.usuario_id', 'canal' => 'v.canal_id', 'vendedor' => 'v.vendedor_id'] as $k => $col) {
        $id = entero($_GET[$k] ?? 0);
        if ($id > 0) { $w[] = "$col = ?"; $par[] = $id; }
    }
    if (is_string($_GET['q'] ?? null) && trim($_GET['q']) !== '') {
        $q = trim($_GET['q']);
        $like = patron_like($q);
        $variantes = variantes_codigo($q) ?: [$q];
        $marcas = implode(',', array_fill(0, count($variantes), '?'));
        $w[] = "(p.sku LIKE ? OR p.nombre LIKE ? OR m.referencia LIKE ? OR v.folio LIKE ? OR v.numero_venta LIKE ?
                 OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo IN ($marcas)))";
        array_push($par, $like, $like, $like, $like, $like, ...$variantes);
    }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pagina_historial(string $metodo): void
{
    exigir('historial');
    [$w, $par, $desde, $hasta] = filtros_historial();
    $desde_sql = 'FROM movimientos m JOIN productos p ON p.id = m.producto_id LEFT JOIN ventas v ON v.id = m.venta_id';
    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('movimientos-' . $desde . '-a-' . $hasta . '.csv',
            ['Fecha', 'Movimiento', 'Producto', 'Marca', 'Color', 'Tipo', 'SKU', 'Cantidad', 'Antes', 'Quedaron', 'Venta', 'Canal', 'Vendedor',
             'Referencia', 'Motivo', 'Nota', 'Kit', 'Quien']);
        $st = q(sql_movimientos() . " WHERE $w ORDER BY m.id DESC", $par);
        while ($r = $st->fetch()) {
            fputcsv($out, array_map('celda_csv', [$r['creado'], etiqueta_movimiento($r), $r['nombre'], $r['marca'], $r['color'], $r['tipo_producto'],
                $r['sku'], $r['cantidad'], $r['stock_antes'], $r['stock_despues'], $r['venta_folio'] ?? $r['envio_full_folio'], $r['canal'], $r['vendedor'],
                $r['referencia'], $r['motivo'], $r['nota'], $r['nombre_kit'], $r['usuario']]));
        }
        exit;
    }
    $pg = paginar("SELECT COUNT(*) $desde_sql WHERE $w", sql_movimientos() . " WHERE $w ORDER BY m.id DESC", $par, 25);
    $rows = marcar_revertidos($pg['filas']);
    $usuarios = filas('SELECT id, nombre FROM usuarios ORDER BY nombre');
    $chequeos = filas(
        "SELECT resultado, COUNT(*) n FROM chequeos WHERE creado >= ? AND creado <= ? GROUP BY resultado",
        [$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    vista('historial', compact('pg', 'rows', 'usuarios', 'desde', 'hasta', 'chequeos') + ['titulo' => 'Historial de movimientos']);
}

/* ---------- Importar ---------- */

const ALIAS_COLUMNAS = [
    'linea' => ['linea', 'línea', 'line'],
    'marca' => ['marca', 'brand', 'fabricante'],
    // "Modelo" se sigue aceptando: en la base ahora se llama nombre.
    'nombre' => ['nombre', 'modelo', 'model', 'descripcion', 'descripción', 'producto'],
    'sku' => ['sku', 'clave'],
    'upc' => ['upc', 'codigo de barras', 'código de barras', 'codigo barras', 'ean', 'barcode'],
    'stock' => ['stock', 'existencia', 'existencias', 'cantidad', 'unid', 'unidades', 'piezas'],
    'stock_min' => ['stock minimo', 'stock mínimo', 'minimo', 'mínimo', 'minimo exis', 'minimo existencias', 'stock_min'],
];

function detectar_columnas(array $encabezados): array
{
    $mapa = [];
    foreach ($encabezados as $i => $h) {
        $h = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$h)));
        $h = trim($h, " :\t");
        foreach (ALIAS_COLUMNAS as $campo => $alias) {
            if (!isset($mapa[$campo]) && in_array($h, $alias, true)) { $mapa[$campo] = $i; break; }
        }
    }
    return $mapa;
}

/**
 * Marca que le toca a una fila del CSV, sin adivinar (una misma marca puede estar en varias líneas):
 * 1) con línea: esa marca dentro de esa línea (se crean si no existen);
 * 2) sin línea y el producto ya tiene una marca con ese nombre: se queda con la suya;
 * 3) sin línea: la marca sin línea, o la única que exista con ese nombre;
 * 4) no existe: se crea sin línea;
 * 5) está en varias líneas: null (no se cambia y se avisa).
 */
function marca_para_importar(string $marca, string $linea, ?int $marca_actual, array &$cache): ?int
{
    if ($linea !== '') {
        $kl = 'L|' . mb_strtolower($linea);
        $cache[$kl] ??= agregar_a_catalogo('linea', $linea)['id'];
        $km = mb_strtolower($linea . '|' . $marca);
        return $cache[$km] ??= agregar_a_catalogo('marca', $marca, (int)$cache[$kl])['id'];
    }
    if ($marca_actual && mb_strtolower((string)valor('SELECT valor FROM catalogo WHERE id = ?', [$marca_actual])) === mb_strtolower($marca)) return $marca_actual;
    $km = '|' . mb_strtolower($marca);
    if (!array_key_exists($km, $cache)) {
        $existentes = filas("SELECT id, padre_id FROM catalogo WHERE grupo = 'marca' AND valor = ? ORDER BY padre_id IS NOT NULL, id", [$marca]);
        if (!$existentes) $cache[$km] = agregar_a_catalogo('marca', $marca)['id'];
        elseif ($existentes[0]['padre_id'] === null || count($existentes) === 1) $cache[$km] = agregar_a_catalogo('marca', $marca, $existentes[0]['padre_id'] ? (int)$existentes[0]['padre_id'] : null)['id'];
        else $cache[$km] = null;
    }
    return $cache[$km];
}

function importar_csv(string $archivo, bool $actualizar_stock, int $usuario_id): array
{
    $fh = fopen($archivo, 'r');
    if (!$fh) throw new RuntimeException('No pude abrir el archivo.');
    $primera = fgets($fh);
    $sep = substr_count((string)$primera, ';') > substr_count((string)$primera, ',') ? ';' : ',';
    rewind($fh);
    $enc = fgetcsv($fh, 0, $sep, '"', '\\');
    if (!$enc) throw new RuntimeException('El archivo está vacío.');
    $enc[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$enc[0]);
    $mapa = detectar_columnas($enc);
    if (!isset($mapa['sku']) && !isset($mapa['upc'])) throw new RuntimeException('No encontré la columna SKU ni UPC en la primera fila.');

    $res = ['nuevos' => 0, 'actualizados' => 0, 'ajustes' => 0, 'omitidos' => 0, 'avisos' => []];
    $pdo = db();
    $pdo->beginTransaction();
    $fila_n = 1;
    $en_lote = 0;
    $marcas_cache = [];
    try {
        while (($r = fgetcsv($fh, 0, $sep, '"', '\\')) !== false) {
            $fila_n++;
            $get = fn($c) => isset($mapa[$c]) ? trim((string)($r[$mapa[$c]] ?? '')) : '';
            $sku = mayus(limpiar_codigo($get('sku')));
            $upc = normalizar_upc($get('upc'));
            if ($sku === '' && $upc === '') { $res['omitidos']++; continue; }
            if ($sku === '') $sku = $upc; // complemento sin SKU: su UPC funciona como SKU
            $marca = mayus(mb_substr(trim(preg_replace('/\s+/u', ' ', $get('marca'))), 0, 100));
            $nombre = mayus(mb_substr(trim(preg_replace('/\s+/u', ' ', $get('nombre'))), 0, 255));
            $min = isset($mapa['stock_min']) ? (max(0, entero($get('stock_min'))) ?: null) : false; // false = no viene la columna
            $stock_txt = $get('stock');
            $linea = mayus(mb_substr(trim(preg_replace('/\s+/u', ' ', $get('linea'))), 0, 100));
            $p = fila('SELECT id, stock, marca_id FROM productos WHERE sku = ?', [$sku]);
            $marca_id = null;
            if ($marca !== '') {
                $marca_id = marca_para_importar($marca, $linea, $p ? (int)$p['marca_id'] : null, $marcas_cache);
                if (!$marca_id && count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n: la marca $marca está en varias líneas; agrega la columna Línea para saber cuál es. No se cambió la marca.";
            } elseif ($linea !== '' && count($res['avisos']) < 200) {
                $res['avisos'][] = "Fila $fila_n: trae línea $linea sin marca; la línea se guarda en la marca, así que no se aplicó.";
            }

            if ($p) {
                $sets = []; $par = [];
                if ($marca_id) { $sets[] = 'marca_id = ?'; $par[] = $marca_id; }
                if ($nombre !== '') { $sets[] = 'nombre = ?'; $par[] = $nombre; }
                if ($min !== false) { $sets[] = 'stock_min = ?'; $par[] = $min; }
                if ($sets) q('UPDATE productos SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge($par, [$p['id']]));
                $pid = (int)$p['id'];
                $res['actualizados']++;
            } else {
                $duenos = duenos_de_codigo($sku);
                if ($duenos) {
                    if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n: el SKU $sku ya es código de " . nombres_duenos($duenos) . '; no se creó el producto.';
                    $res['omitidos']++;
                    continue;
                }
                q('INSERT INTO productos (sku, nombre, marca_id, stock_min) VALUES (?,?,?,?)', [$sku, $nombre !== '' ? $nombre : $sku, $marca_id, $min === false ? null : $min]);
                $pid = (int)$pdo->lastInsertId();
                $p = ['id' => $pid, 'stock' => 0];
                $res['nuevos']++;
            }
            if ($upc !== '' && $upc !== $sku && !valor('SELECT id FROM codigos WHERE producto_id = ? AND codigo = ?', [$pid, $upc])) {
                // Regla de códigos únicos: si otro producto ya lo tiene, no se agrega (se revisa a mano).
                $duenos = duenos_de_codigo($upc, $pid);
                if ($duenos) {
                    if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n ($sku): el código $upc ya lo tiene " . nombres_duenos($duenos) . '; no se agregó.';
                } else {
                    q("INSERT INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$pid, $upc]);
                }
            }

            if ($actualizar_stock && $stock_txt !== '') {
                if (!is_numeric(str_replace(',', '', $stock_txt))) {
                    if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n ($sku): stock \"$stock_txt\" no es número; no se cambió.";
                } else {
                    $nuevo = entero($stock_txt);
                    $actual = (int)$p['stock'];
                    if ($nuevo !== $actual) {
                        q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $pid]);
                        q("INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, nota, usuario_id) VALUES (?, 'ajuste', ?, ?, ?, 'IMPORTACIÓN', ?)",
                            [$pid, $nuevo - $actual, $actual, $nuevo, $usuario_id]);
                        $res['ajustes']++;
                        encolar_stock([$pid]);
                    }
                }
            }
            if (++$en_lote >= 1000) { $pdo->commit(); $pdo->beginTransaction(); $en_lote = 0; }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw new RuntimeException("Error en la fila $fila_n: " . $ex->getMessage());
    }
    fclose($fh);
    return $res;
}

function pagina_importar(string $metodo): void
{
    exigir('importar');
    $resultado = null;
    if ($metodo === 'POST') {
        @set_time_limit(600);
        try {
            if (empty($_FILES['archivo']['tmp_name']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Sube un archivo CSV.');
            $resultado = importar_csv($_FILES['archivo']['tmp_name'], isset($_POST['actualizar_stock']), (int)usuario()['id']);
            evaluar_todas_las_alertas();
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
    }
    vista('importar', ['titulo' => 'Importar inventario', 'resultado' => $resultado]);
}

