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
require __DIR__ . '/controladores/full.php';
require __DIR__ . '/controladores/guia.php';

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
    // Paquetería no tiene panel: entra directo a lo suyo.
    if (!puede('dashboard')) redirigir(puede('ventas_validar') ? '?p=salidas' : '?p=escanear');
    // Admin y compras ven el panel completo; bodega solo el estado y sus propios números.
    $completo = in_array($u['rol'], ['admin', 'compras'], true);
    $r = rango_periodo(is_string($_GET['periodo'] ?? null) ? $_GET['periodo'] : 'mes', fecha_get('ref', date('Y-m-d')));
    $mi_trabajador = trabajador_de_usuario((int)$u['id']);

    if ($completo && ($_GET['csv'] ?? '') === '1') exportar_panel($r);

    $tab = ($_GET['tab'] ?? '') === 'reportes' && $completo ? 'reportes' : 'hoy';
    $datos = [
        'titulo' => $tab === 'reportes' ? 'Reportes' : 'Panel',
        'tab' => $tab,
        'guia_visible' => guia_visible(),
        'saludo' => saludo() . ', ' . explode(' ', trim($u['nombre']))[0],
        'r' => $r,
        'completo' => $completo,
        'productos' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1'),
        'piezas' => (int)valor('SELECT COALESCE(SUM(stock), 0) FROM productos WHERE activo = 1 AND es_kit = 0'),
        'resurtir' => contar_resurtir(),
        'etapas' => pedidos_por_etapa($r['inicio'], $r['fin']),
        'por_vencer' => ventas_por_vencer(),
        'full' => puede_alguno('full_planear', 'full_preparar') ? resumen_full() : null,
    ];
    if ($tab === 'hoy') { vista('inicio', $datos); return; }
    if ($completo) {
        $act = metricas_periodo($r['inicio'], $r['fin']);
        $ant = metricas_periodo($r['ant_inicio'], $r['ant_fin']);
        $datos += [
            'act' => $act,
            'comp' => array_map(fn($k) => comparacion_periodo($act[$k], $ant[$k], $r['nombre_anterior']),
                array_combine(array_keys($act), array_keys($act))),
            'serie' => serie_periodo($r),
            'productividad' => productividad_periodo($r['inicio'], $r['fin']),
            'canales' => ventas_por_canal($r['inicio'], $r['fin']),
            'por_cuenta_ml' => ventas_por_cuenta_ml($r['inicio'], $r['fin']),
            'min_surtido' => minutos_promedio_surtido($r['inicio'], $r['fin']),
            'vendedores' => vendedores_periodo($r['inicio'], $r['fin']),
            'top' => top_productos_periodo($r['inicio'], $r['fin']),
        ];
        // Ventas en dinero y utilidad: solo admin y compras (permiso costos).
        if (puede('costos')) {
            $din = dinero_periodo($r['inicio'], $r['fin']);
            $din_ant = dinero_periodo($r['ant_inicio'], $r['ant_fin']);
            $datos['dinero'] = $din + [
                'comp_ventas' => comparacion_dinero($din['ventas'], $din_ant['ventas'], $r['nombre_anterior']),
                'comp_utilidad' => comparacion_dinero($din['utilidad'], $din_ant['utilidad'], $r['nombre_anterior']),
            ];
        }
    } else {
        $datos['propios'] = $mi_trabajador ? (productividad_periodo($r['inicio'], $r['fin'], $mi_trabajador)[0] ?? null) : null;
    }
    vista('inicio', $datos);
}

/** CSV del panel: las tablas del periodo en un solo archivo, por secciones. */
function exportar_panel(array $r): void
{
    $out = csv_descarga('panel-' . $r['periodo'] . '-' . $r['inicio'] . '.csv', ['Panel de la bodega', $r['etiqueta']]);
    $act = metricas_periodo($r['inicio'], $r['fin']);
    fputcsv($out, []);
    fputcsv($out, ['Resumen', 'Valor']);
    foreach (['ventas' => 'Ventas', 'vendidas' => 'Piezas vendidas', 'salieron' => 'Piezas que salieron de bodega',
              'entraron' => 'Piezas que entraron', 'devoluciones' => 'Devoluciones', 'danados' => 'Piezas dañadas'] as $k => $t) {
        fputcsv($out, [$t, $act[$k]]);
    }
    if (puede('costos')) {
        $din = dinero_periodo($r['inicio'], $r['fin']);
        fputcsv($out, ['Ventas en dinero', number_format($din['ventas'], 2, '.', '')]);
        fputcsv($out, ['Utilidad', number_format($din['utilidad'], 2, '.', '')]);
        if ($din['sin_precio']) fputcsv($out, ['Piezas vendidas sin precio', $din['sin_precio']]);
        if ($din['sin_costo']) fputcsv($out, ['Piezas vendidas sin costo', $din['sin_costo']]);
    }
    fputcsv($out, []);
    fputcsv($out, ['Vendedores', 'Ventas', 'Piezas']);
    foreach (vendedores_periodo($r['inicio'], $r['fin']) as $x) fputcsv($out, array_map('celda_csv', [$x['nombre'], $x['ventas'], $x['piezas']]));
    fputcsv($out, []);
    fputcsv($out, ['Canal', 'Ventas', 'Piezas']);
    foreach (ventas_por_canal($r['inicio'], $r['fin']) as $x) fputcsv($out, array_map('celda_csv', [$x['nombre'], $x['ventas'], $x['piezas']]));
    fputcsv($out, []);
    fputcsv($out, ['Productos más vendidos', 'Piezas']);
    foreach (top_productos_periodo($r['inicio'], $r['fin'], 50) as $x) fputcsv($out, array_map('celda_csv', [$x['nombre'], $x['piezas']]));
    fputcsv($out, []);
    fputcsv($out, ['Trabajador', 'Vendió', 'Surtió']);
    foreach (productividad_periodo($r['inicio'], $r['fin']) as $x) fputcsv($out, array_map('celda_csv', [$x['nombre'], $x['vendio'], $x['surtio']]));
    exit;
}

/* ---------- Escanear ---------- */

function pagina_escanear(string $metodo): void
{
    exigir('ver');
    $modos = array_values(array_filter(['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo'], 'puede'));
    if (!$modos) { vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'Tu rol no puede escanear.']); return; }
    vista('escanear', ['titulo' => 'Escanear', 'modos' => $modos]);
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
    if (puede('ventas_validar')) $c['salidas'] = (int)valor("SELECT COUNT(*) FROM ventas WHERE estado = 'pendiente_surtir'");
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
                $alcance = in_array($_POST['alcance'] ?? '', ['todos', 'marca', 'sku'], true) ? $_POST['alcance'] : 'todos';
                $valor = trim((string)($_POST['alcance_valor'] ?? ''));
                if ($alcance !== 'todos' && $valor === '') throw new RuntimeException('Escribe la marca o el SKU al que aplica.');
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
    $dias = max(14, (int)ajuste_app('dias_historial', 60));
    if ($metodo === 'POST') {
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
        redirigir('?p=sugeridos');
    }
    $base = filas(
        "SELECT p.id, mc.valor marca, p.nombre, p.sku, p.stock, p.stock_min, -SUM(m.cantidad) vendidas
           FROM movimientos m JOIN productos p ON p.id = m.producto_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
          WHERE m.tipo IN ('salida','devolucion') AND m.creado >= NOW() - INTERVAL ? DAY AND p.activo = 1 AND p.es_kit = 0
          GROUP BY p.id HAVING vendidas > 0 ORDER BY vendidas DESC LIMIT 1000",
        [$dias]
    );
    $reab = (int)ajuste_app('dias_reabasto', 30);
    $rows = [];
    foreach ($base as $r) {
        $prom = $r['vendidas'] / $dias;
        $sug = (int)ceil($prom * $reab * 1.2);
        if ($sug === (int)$r['stock_min']) continue;
        $r['prom'] = $prom;
        $r['sugerido'] = $sug;
        $r['dias_alcanza'] = $prom > 0 ? $r['stock'] / $prom : null;
        $rows[] = $r;
    }
    vista('sugeridos', compact('rows', 'dias', 'reab') + ['titulo' => 'Stock mínimo sugerido']);
}

/* ---------- Historial ---------- */

// Filtro "Movimiento" del Historial (5.8). La salida se separa en "por venta" y "sin venta".
const FILTRO_MOVIMIENTO_HISTORIAL = [
    'entrada' => ['Entrada', "m.tipo = 'entrada'"],
    'devolucion' => ['Devolución', "m.tipo = 'devolucion'"],
    'danado' => ['Dañado', "m.tipo = 'danado'"],
    'salida_venta' => ['Salida por venta', "m.tipo = 'salida' AND m.venta_id IS NOT NULL"],
    'salida' => ['Salida (sin venta)', "m.tipo = 'salida' AND m.venta_id IS NULL"],
    'ajuste' => ['Corrección', "m.tipo = 'ajuste'"],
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
            $marca_id = null;
            if ($marca !== '') {
                if (!isset($marcas_cache[mb_strtolower($marca)])) $marcas_cache[mb_strtolower($marca)] = agregar_a_catalogo('marca', $marca)['id'];
                $marca_id = $marcas_cache[mb_strtolower($marca)];
            }

            $p = fila('SELECT id, stock FROM productos WHERE sku = ?', [$sku]);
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

