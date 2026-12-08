<?php
declare(strict_types=1);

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
        $usuario = mb_strtolower(trim((string)($_POST['usuario'] ?? '')));
        $ip = ip_cliente();
        $fallos = (int)valor('SELECT COUNT(*) FROM intentos_login WHERE (ip = ? OR usuario = ?) AND creado > NOW() - INTERVAL 15 MINUTE', [$ip, $usuario]);
        if ($fallos >= 8) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } else {
            $u = fila('SELECT id, pass_hash FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]);
            if ($u && password_verify((string)($_POST['pass'] ?? ''), $u['pass_hash'])) {
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                q('DELETE FROM intentos_login WHERE usuario = ?', [$usuario]);
                if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), $u['id']]);
                }
                redirigir('?p=inicio');
            }
            q('INSERT INTO intentos_login (ip, usuario) VALUES (?,?)', [$ip, $usuario]);
            $error = 'Usuario o contraseña incorrectos.';
        }
    }
    vista('login', ['error' => $error, 'titulo' => 'Entrar', 'sin_menu' => true]);
}

function pagina_salir(string $metodo): void
{
    // Solo por POST (con token): un enlace en otra página no puede cerrar la sesión.
    if ($metodo !== 'POST') redirigir('?p=inicio');
    $_SESSION = [];
    session_destroy();
    redirigir('?p=login');
}

/* ---------- Inicio ---------- */

function pagina_inicio(string $metodo): void
{
    $u = usuario();
    if (in_array($u['rol'], ['paqueteria'], true)) redirigir('?p=escanear');
    $datos = [
        'titulo' => 'Inicio',
        'total' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0'),
        'piezas' => (int)valor('SELECT COALESCE(SUM(stock),0) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock > 0'),
        'bajo_min' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock_min > 0 AND stock > 0 AND stock <= stock_min'),
        'agotados' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock <= 0'),
        'hoy' => filas("SELECT tipo, COUNT(*) n, SUM(ABS(cantidad)) piezas FROM movimientos WHERE creado >= CURDATE() GROUP BY tipo"),
        'alertas' => puede('alertas') ? filas(
            "SELECT a.id, a.mensaje, a.creada, r.nombre regla, p.id pid, p.sku, p.marca, p.modelo
               FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
              WHERE a.estado = 'abierta' ORDER BY a.creada DESC LIMIT 8") : [],
    ];
    vista('inicio', $datos);
}

/* ---------- Inventario ---------- */

function filtros_inventario(): array
{
    $where = [($_GET['f'] ?? '') === 'baja' ? 'p.activo = 0' : 'p.activo = 1'];
    $par = [];
    $buscar = trim((string)($_GET['q'] ?? ''));
    if ($buscar !== '') {
        // Cada palabra debe aparecer en algún campo: "umarex brodax" encuentra marca + modelo
        foreach (array_filter(preg_split('/\s+/', $buscar)) as $w) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $w) . '%';
            $where[] = '(p.sku LIKE ? OR p.modelo LIKE ? OR p.marca LIKE ? OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo LIKE ?))';
            array_push($par, $like, $like, $like, $like);
        }
    }
    $marca = trim((string)($_GET['marca'] ?? ''));
    if ($marca !== '') { $where[] = 'p.marca = ?'; $par[] = $marca; }
    switch ($_GET['f'] ?? '') {
        case 'minimo': $where[] = 'p.es_kit = 0 AND p.stock_min > 0 AND p.stock > 0 AND p.stock <= p.stock_min'; break;
        case 'agotado': $where[] = 'p.es_kit = 0 AND p.stock <= 0'; break;
        case 'sin_upc': $where[] = "NOT EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id)"; break;
        case 'kits': $where[] = 'p.es_kit = 1'; break;
    }
    return [implode(' AND ', $where), $par];
}

function orden_inventario(): string
{
    $cols = ['marca' => 'p.marca', 'modelo' => 'p.modelo', 'sku' => 'p.sku', 'stock' => 'p.stock', 'min' => 'p.stock_min'];
    $o = $_GET['o'] ?? 'marca';
    $col = $cols[$o] ?? 'p.marca';
    $dir = ($_GET['d'] ?? 'a') === 'd' ? 'DESC' : 'ASC';
    // Al buscar, el SKU o código exacto va primero
    $q = trim((string)($_GET['q'] ?? ''));
    $exacto = $q !== '' && !isset($_GET['o'])
        ? '(p.sku = ' . db()->quote($q) . ' OR EXISTS (SELECT 1 FROM codigos ce WHERE ce.producto_id = p.id AND ce.codigo = ' . db()->quote($q) . ')) DESC, '
        : '';
    return "$exacto$col $dir, p.modelo ASC";
}

function pagina_inventario(string $metodo): void
{
    exigir('ver');
    [$where, $par] = filtros_inventario();
    $por_pagina = 50;
    $pag = max(1, entero($_GET['pag'] ?? 1, 1));
    $total = (int)valor("SELECT COUNT(*) FROM productos p WHERE $where", $par);
    $offset = ($pag - 1) * $por_pagina;
    $rows = filas(
        "SELECT p.id, p.marca, p.modelo, p.sku, p.stock, p.stock_min, p.es_kit,
                (SELECT GROUP_CONCAT(c.codigo ORDER BY c.tipo SEPARATOR ', ') FROM codigos c WHERE c.producto_id = p.id) upc
           FROM productos p WHERE $where ORDER BY " . orden_inventario() . " LIMIT $por_pagina OFFSET $offset",
        $par
    );
    $marcas = filas('SELECT marca, COUNT(*) n FROM productos WHERE activo = 1 AND marca <> "" GROUP BY marca ORDER BY marca');
    vista('inventario', compact('rows', 'total', 'pag', 'por_pagina', 'marcas') + ['titulo' => 'Inventario']);
}

function pagina_exportar(string $metodo): void
{
    exigir('ver');
    [$where, $par] = filtros_inventario();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventario-' . date('Y-m-d-Hi') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Marca', 'Modelo', 'SKU', 'UPC', 'Stock', 'Stock minimo']);
    $st = q("SELECT p.marca, p.modelo, p.sku,
                (SELECT GROUP_CONCAT(c.codigo SEPARATOR ' ') FROM codigos c WHERE c.producto_id = p.id) upc,
                p.stock, p.stock_min
           FROM productos p WHERE $where ORDER BY " . orden_inventario(), $par);
    while ($r = $st->fetch()) fputcsv($out, array_values($r));
    exit;
}

/* ---------- Producto ---------- */

function pagina_producto(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = $id ? producto($id) : null;
    if ($id && !$p) { vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }

    if ($metodo === 'POST') {
        exigir('editar_producto');
        $accion = $_POST['accion'] ?? 'guardar';
        try {
            switch ($accion) {
                case 'guardar':
                    $sku = limpiar_codigo($_POST['sku'] ?? '');
                    if ($sku === '') throw new RuntimeException('El SKU es obligatorio.');
                    $dup = valor('SELECT id FROM productos WHERE sku = ? AND id <> ?', [$sku, $id]);
                    if ($dup) throw new RuntimeException('Ya existe otro producto con ese SKU.');
                    $kit = isset($_POST['es_kit']) ? 1 : 0;
                    if ($id && $kit && !$p['es_kit']) {
                        if ((int)$p['stock'] !== 0) throw new RuntimeException('Para convertirlo en kit su stock debe estar en 0 (tiene ' . (int)$p['stock'] . '). Haz un conteo en 0 primero.');
                        if (valor('SELECT 1 FROM kit_piezas WHERE pieza_id = ?', [$id])) throw new RuntimeException('Es pieza de otro kit; un kit no puede estar dentro de otro.');
                    }
                    if ($id && !$kit && $p['es_kit'] && valor('SELECT 1 FROM kit_piezas WHERE kit_id = ?', [$id])) {
                        throw new RuntimeException('Quita primero las piezas del kit para convertirlo en producto normal.');
                    }
                    $datos = [$sku, trim($_POST['marca'] ?? ''), trim($_POST['modelo'] ?? ''), max(0, entero($_POST['stock_min'] ?? 0)), $kit];
                    if ($id) {
                        q('UPDATE productos SET sku=?, marca=?, modelo=?, stock_min=?, es_kit=? WHERE id=?', array_merge($datos, [$id]));
                        flash('Producto guardado.');
                    } else {
                        q('INSERT INTO productos (sku, marca, modelo, stock_min, es_kit, activo) VALUES (?,?,?,?,?,1)', $datos);
                        $id = (int)db()->lastInsertId();
                        $upc = normalizar_upc($_POST['upc'] ?? '');
                        if ($upc !== '') q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$id, $upc]);
                        $ini = entero($_POST['stock_inicial'] ?? 0);
                        if ($ini > 0 && !isset($_POST['es_kit'])) registrar_movimiento($id, 'entrada', $ini, null, 'Stock inicial al crear el producto', usuario()['id']);
                        flash('Producto creado.');
                    }
                    break;
                case 'baja':
                    $kits = filas('SELECT k.sku FROM kit_piezas kp JOIN productos k ON k.id = kp.kit_id WHERE kp.pieza_id = ? AND k.activo = 1', [$id]);
                    if ($kits) throw new RuntimeException('No se puede dar de baja: es pieza del kit ' . implode(', ', array_column($kits, 'sku')) . '. Quítalo del kit primero.');
                    q('UPDATE productos SET activo = 0 WHERE id = ?', [$id]);
                    q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW(), resuelta_por = ? WHERE producto_id = ? AND estado = 'abierta'", [usuario()['id'], $id]);
                    flash('Producto dado de baja. Ya no aparece en el inventario ni se puede escanear. Lo encuentras en el filtro "Dados de baja".');
                    break;
                case 'reactivar':
                    q('UPDATE productos SET activo = 1 WHERE id = ?', [$id]);
                    flash('Producto reactivado.');
                    break;
                case 'agregar_codigo':
                    $c = normalizar_upc($_POST['codigo'] ?? '');
                    if ($c === '') throw new RuntimeException('Escribe o escanea el código.');
                    if (valor('SELECT id FROM codigos WHERE codigo = ? AND producto_id = ?', [$c, $id]) || valor('SELECT id FROM productos WHERE id = ? AND sku = ?', [$id, $c])) {
                        throw new RuntimeException('Este producto ya tiene ese código.');
                    }
                    $otros = filas('SELECT p.sku FROM codigos c JOIN productos p ON p.id = c.producto_id WHERE c.codigo = ? AND c.producto_id <> ?', [$c, $id]);
                    q('INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,?)', [$id, $c, in_array($_POST['tipo'] ?? '', ['upc', 'otro'], true) ? $_POST['tipo'] : 'upc']);
                    flash($otros ? 'Código agregado. Ojo: también lo tiene ' . implode(', ', array_column($otros, 'sku')) . '; al escanearlo la app preguntará cuál es.' : 'Código agregado.', $otros ? 'aviso' : 'ok');
                    break;
                case 'quitar_codigo':
                    q('DELETE FROM codigos WHERE id = ? AND producto_id = ?', [entero($_POST['codigo_id'] ?? 0), $id]);
                    flash('Código quitado.');
                    break;
                case 'codigo_interno':
                    $c = asignar_codigo_interno($id);
                    flash("Código interno $c asignado. Imprime la etiqueta y pégala al producto.");
                    break;
                case 'agregar_pieza':
                    $encontrados = buscar_por_codigo($_POST['pieza'] ?? '');
                    if (count($encontrados) !== 1) throw new RuntimeException(count($encontrados) ? 'Ese código es de varios productos; usa el SKU exacto.' : 'No encontré esa pieza.');
                    $pz = $encontrados[0];
                    if ((int)$pz['id'] === $id || $pz['es_kit']) throw new RuntimeException('Una pieza no puede ser el mismo kit ni otro kit.');
                    q('INSERT INTO kit_piezas (kit_id, pieza_id, cantidad) VALUES (?,?,?) ON DUPLICATE KEY UPDATE cantidad = VALUES(cantidad)',
                        [$id, $pz['id'], max(1, entero($_POST['cantidad'] ?? 1, 1))]);
                    flash('Pieza agregada al kit.');
                    break;
                case 'quitar_pieza':
                    q('DELETE FROM kit_piezas WHERE kit_id = ? AND pieza_id = ?', [$id, entero($_POST['pieza_id'] ?? 0)]);
                    flash('Pieza quitada.');
                    break;
            }
        } catch (Throwable $ex) {
            if ($ex instanceof PDOException) { error_log('producto: ' . $ex->getMessage()); $msg = 'No se pudo guardar. Revisa los datos e intenta otra vez.'; }
            else $msg = $ex->getMessage();
            flash($msg, 'error');
            if (!$id) {
                // Conserva lo que se escribió para no volver a capturarlo
                $_SESSION['viejo_producto'] = array_intersect_key($_POST, array_flip(['marca', 'modelo', 'sku', 'upc', 'stock_inicial', 'stock_min', 'es_kit']));
            }
        }
        redirigir($id ? '?p=producto&id=' . $id : '?p=producto');
    }

    $datos = ['titulo' => $p ? ($p['marca'] . ' ' . $p['modelo']) : 'Nuevo producto', 'p' => $p];
    if ($p) {
        $datos['codigos'] = codigos_de($id);
        $datos['piezas'] = $p['es_kit'] ? piezas_kit($id) : [];
        $datos['en_kits'] = filas('SELECT k.kit_id, p.sku, p.modelo FROM kit_piezas k JOIN productos p ON p.id = k.kit_id WHERE k.pieza_id = ?', [$id]);
        $datos['ritmo'] = $p['es_kit'] ? null : ritmo_venta($id, (int)$p['stock']);
        $datos['movs'] = filas(
            'SELECT m.*, u.nombre usuario FROM movimientos m LEFT JOIN usuarios u ON u.id = m.usuario_id
              WHERE m.producto_id = ? ORDER BY m.id DESC LIMIT 30', [$id]);
        $datos['alertas'] = filas("SELECT a.mensaje, a.creada, r.nombre regla FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE a.producto_id = ? AND a.estado = 'abierta'", [$id]);
    } else {
        $datos['nuevo_codigo'] = normalizar_upc($_GET['codigo'] ?? '');
        $datos['viejo'] = $_SESSION['viejo_producto'] ?? [];
        unset($_SESSION['viejo_producto']);
    }
    vista('producto', $datos);
}

function pagina_etiquetas(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = producto($id);
    if (!$p) { vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }
    $codigo = (string)($_GET['codigo'] ?? '');
    $cods = array_column(codigos_de($id), 'codigo');
    if (!in_array($codigo, $cods, true)) $codigo = $cods[0] ?? $p['sku'];
    vista('etiquetas', ['p' => $p, 'codigo' => $codigo, 'cantidad' => min(200, max(1, entero($_GET['n'] ?? 1, 1))), 'sin_plantilla' => true]);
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
        'id' => (int)$p['id'], 'sku' => $p['sku'], 'marca' => $p['marca'], 'modelo' => $p['modelo'],
        'stock' => (int)$p['stock'], 'stock_min' => (int)$p['stock_min'], 'es_kit' => (bool)$p['es_kit'],
    ];
}

function pagina_api_buscar(string $metodo): void
{
    exigir('ver');
    $codigo = (string)($_GET['codigo'] ?? '');
    $res = buscar_por_codigo($codigo);
    $inactivos = $res ? [] : array_map('api_producto', buscar_por_codigo($codigo, false));
    json_respuesta(['productos' => array_map('api_producto', $res), 'dados_de_baja' => $inactivos]);
}

/**
 * Sugerencias mientras se escribe: primero coincidencias exactas de SKU o código,
 * luego los que empiezan igual y al final por modelo o marca.
 */
function pagina_api_sugerir(string $metodo): void
{
    exigir('ver');
    $q = limpiar_codigo((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 1) json_respuesta(['productos' => []]);
    $esc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $palabras = array_values(array_filter(preg_split('/\s+/', $esc)));
    $cond = []; $par = [];
    foreach ($palabras as $w) {
        $cond[] = '(p.modelo LIKE ? OR p.marca LIKE ? OR p.sku LIKE ? OR EXISTS (SELECT 1 FROM codigos c2 WHERE c2.producto_id = p.id AND c2.codigo LIKE ?))';
        array_push($par, "%$w%", "%$w%", "$w%", "$w%");
    }
    $rows = filas(
        "SELECT p.id, p.sku, p.marca, p.modelo, p.stock, p.stock_min, p.es_kit,
                (p.sku = ? OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo = ?)) exacto,
                (p.sku LIKE ?) empieza
           FROM productos p
          WHERE p.activo = 1 AND " . implode(' AND ', $cond) . "
          ORDER BY exacto DESC, empieza DESC, p.marca, p.modelo
          LIMIT 8",
        array_merge([$q, $q, "$esc%"], $par)
    );
    json_respuesta(['productos' => array_map(fn($r) => api_producto($r) + ['exacto' => (bool)$r['exacto']], $rows)]);
}

function pagina_api_mover(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    $tipo = (string)($_POST['tipo'] ?? '');
    if (!isset(TIPOS_MOVIMIENTO[$tipo]) || !puede($tipo)) json_respuesta(['error' => 'Tu rol no puede hacer este movimiento.'], 403);
    $confirmado = ($_POST['confirmar_sin_stock'] ?? '') === '1';
    $nota = mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 255);
    if ($confirmado) $nota = trim('Salida sin stock suficiente, confirmada. ' . $nota);
    try {
        $movs = registrar_movimiento(
            entero($_POST['producto_id'] ?? 0), $tipo, entero($_POST['cantidad'] ?? 1, 1),
            mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120),
            $nota, (int)usuario()['id'], $confirmado
        );
        $out = [];
        foreach ($movs as $m) {
            $p = producto($m['producto_id']);
            $out[] = $m + ['producto' => api_producto($p)];
        }
        json_respuesta(['ok' => true, 'movimientos' => $out]);
    } catch (StockInsuficiente $ex) {
        json_respuesta(['error' => $ex->getMessage(), 'confirmar' => true, 'faltantes' => $ex->faltantes], 409);
    } catch (PDOException $ex) {
        error_log('api_mover: ' . $ex->getMessage());
        json_respuesta(['error' => 'No se pudo guardar el movimiento. Revisa la cantidad e intenta otra vez.'], 500);
    } catch (Throwable $ex) {
        json_respuesta(['error' => $ex->getMessage()], 422);
    }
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
    } catch (PDOException $ex) {
        error_log('api_deshacer: ' . $ex->getMessage());
        json_respuesta(['error' => 'No se pudo deshacer. Intenta otra vez.'], 500);
    } catch (Throwable $ex) {
        json_respuesta(['error' => $ex->getMessage()], 422);
    }
}

function pagina_api_alertas(string $metodo): void
{
    json_respuesta(['abiertas' => contar_alertas_abiertas()]);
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
        'SELECT a.*, r.nombre regla, r.tipo, p.id pid, p.sku, p.marca, p.modelo, p.stock, p.stock_min
           FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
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
                $correos = array_values(array_filter(preg_split('/[\s,;]+/', trim((string)($_POST['correos'] ?? '')))));
                $malos = array_filter($correos, fn($c) => !filter_var($c, FILTER_VALIDATE_EMAIL));
                if ($malos) throw new RuntimeException('Revisa estos correos: ' . implode(', ', $malos) . '. Sepáralos con coma.');
                $_POST['correos'] = implode(', ', $correos);
                $roles = array_intersect((array)($_POST['roles'] ?? []), array_keys(NOMBRES_ROL));
                if (!$roles) $roles = ['admin'];
                $nombre = trim((string)($_POST['nombre'] ?? '')) ?: TIPOS_ALERTA[$tipo][0];
                $datos = [$nombre, $tipo, $alcance, $alcance === 'todos' ? null : $valor, is_numeric($umbral) ? $umbral : null,
                          implode(',', $roles), trim((string)($_POST['correos'] ?? '')) ?: null, isset($_POST['activa']) ? 1 : 0];
                $id = entero($_POST['id'] ?? 0);
                if ($id) q('UPDATE reglas_alerta SET nombre=?, tipo=?, alcance=?, alcance_valor=?, umbral=?, roles=?, correos=?, activa=? WHERE id=?', array_merge($datos, [$id]));
                else q('INSERT INTO reglas_alerta (nombre, tipo, alcance, alcance_valor, umbral, roles, correos, activa, creado_por) VALUES (?,?,?,?,?,?,?,?,?)', array_merge($datos, [usuario()['id']]));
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
        foreach ((array)($_POST['aplicar'] ?? []) as $pid => $valor) {
            q('UPDATE productos SET stock_min = ? WHERE id = ?', [max(0, entero($valor)), entero($pid)]);
            $n++;
        }
        flash("Stock mínimo actualizado en $n producto(s).");
        redirigir('?p=sugeridos');
    }
    $base = filas(
        "SELECT p.id, p.marca, p.modelo, p.sku, p.stock, p.stock_min, -SUM(m.cantidad) vendidas,
                (SELECT MIN(m2.creado) FROM movimientos m2 WHERE m2.producto_id = p.id) primer
           FROM movimientos m JOIN productos p ON p.id = m.producto_id
          WHERE m.tipo IN ('salida','devolucion') AND m.creado >= NOW() - INTERVAL ? DAY AND p.activo = 1 AND p.es_kit = 0
          GROUP BY p.id HAVING vendidas > 0 ORDER BY vendidas DESC LIMIT 1000",
        [$dias]
    );
    $reab = (int)ajuste_app('dias_reabasto', 30);
    $rows = [];
    foreach ($base as $r) {
        $vida = $r['primer'] ? (int)ceil((time() - strtotime($r['primer'])) / 86400) : $dias;
        $prom = $r['vendidas'] / max(7, min($dias, $vida));
        $sug = (int)ceil($prom * $reab * 1.2);
        if ($sug === (int)$r['stock_min']) continue;
        $r['prom'] = $prom;
        $r['sugerido'] = $sug;
        $r['dias_alcanza'] = $prom > 0 && $r['stock'] > 0 ? $r['stock'] / $prom : ($r['stock'] <= 0 ? 0 : null);
        $rows[] = $r;
    }
    vista('sugeridos', compact('rows', 'dias', 'reab') + ['titulo' => 'Stock mínimo sugerido']);
}

/* ---------- Historial ---------- */

function filtros_historial(): array
{
    $w = ['1=1'];
    $par = [];
    $desde = $_GET['desde'] ?? date('Y-m-d', strtotime('-7 days'));
    $hasta = $_GET['hasta'] ?? date('Y-m-d');
    $w[] = 'm.creado >= ?'; $par[] = $desde . ' 00:00:00';
    $w[] = 'm.creado <= ?'; $par[] = $hasta . ' 23:59:59';
    if (!empty($_GET['tipo']) && isset(TIPOS_MOVIMIENTO[$_GET['tipo']])) { $w[] = 'm.tipo = ?'; $par[] = $_GET['tipo']; }
    if (!empty($_GET['usuario'])) { $w[] = 'm.usuario_id = ?'; $par[] = entero($_GET['usuario']); }
    if (!empty($_GET['q'])) {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string)$_GET['q'])) . '%';
        $w[] = '(p.sku LIKE ? OR p.modelo LIKE ? OR p.marca LIKE ? OR m.referencia LIKE ?)';
        array_push($par, $like, $like, $like, $like);
    }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pagina_historial(string $metodo): void
{
    exigir('historial');
    [$w, $par, $desde, $hasta] = filtros_historial();
    $sql = "SELECT m.*, p.sku, p.marca, p.modelo, u.nombre usuario, k.sku kit_sku
              FROM movimientos m JOIN productos p ON p.id = m.producto_id
              LEFT JOIN usuarios u ON u.id = m.usuario_id LEFT JOIN productos k ON k.id = m.kit_id
             WHERE $w ORDER BY m.id DESC";
    if (($_GET['csv'] ?? '') === '1') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="movimientos-' . $desde . '-a-' . $hasta . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Fecha', 'Tipo', 'SKU', 'Marca', 'Modelo', 'Cantidad', 'Stock antes', 'Stock despues', 'Referencia', 'Nota', 'Kit', 'Usuario']);
        $st = q($sql, $par);
        while ($r = $st->fetch()) fputcsv($out, [$r['creado'], $r['tipo'], $r['sku'], $r['marca'], $r['modelo'], $r['cantidad'], $r['stock_antes'], $r['stock_despues'], $r['referencia'], $r['nota'], $r['kit_sku'], $r['usuario']]);
        exit;
    }
    $rows = filas($sql . ' LIMIT 500', $par);
    $usuarios = filas('SELECT id, nombre FROM usuarios ORDER BY nombre');
    $chequeos = filas(
        "SELECT resultado, COUNT(*) n FROM chequeos WHERE creado >= ? AND creado <= ? GROUP BY resultado",
        [$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    vista('historial', compact('rows', 'usuarios', 'desde', 'hasta', 'chequeos') + ['titulo' => 'Historial de movimientos']);
}

/* ---------- Importar ---------- */

const ALIAS_COLUMNAS = [
    'marca' => ['marca', 'brand', 'fabricante'],
    'modelo' => ['modelo', 'model', 'descripcion', 'descripción', 'producto', 'nombre'],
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
    try {
        while (($r = fgetcsv($fh, 0, $sep, '"', '\\')) !== false) {
            $fila_n++;
            $get = fn($c) => isset($mapa[$c]) ? trim((string)($r[$mapa[$c]] ?? '')) : '';
            $sku = limpiar_codigo($get('sku'));
            $upc = normalizar_upc($get('upc'));
            if (preg_match('/^\d+(\.\d+)?e\+?\d+$/i', $upc)) {
                if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n: el UPC \"$upc\" viene en notación científica (Excel lo recortó); no se guardó. Da formato de texto a esa columna y vuelve a exportar.";
                $upc = '';
            }
            if ($sku === '' && $upc === '') { $res['omitidos']++; continue; }
            if ($sku === '') $sku = $upc; // complemento sin SKU: su UPC funciona como SKU
            $marca = mb_substr($get('marca'), 0, 100);
            $modelo = mb_substr($get('modelo'), 0, 255);
            $min = isset($mapa['stock_min']) ? max(0, entero($get('stock_min'))) : null;
            $stock_txt = $get('stock');

            $p = fila('SELECT id, stock FROM productos WHERE sku = ?', [$sku]);
            if ($p) {
                $sets = []; $par = [];
                if ($marca !== '') { $sets[] = 'marca = ?'; $par[] = $marca; }
                if ($modelo !== '') { $sets[] = 'modelo = ?'; $par[] = $modelo; }
                if ($min !== null) { $sets[] = 'stock_min = ?'; $par[] = $min; }
                if ($sets) q('UPDATE productos SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge($par, [$p['id']]));
                $pid = (int)$p['id'];
                $res['actualizados']++;
            } else {
                q('INSERT INTO productos (sku, marca, modelo, stock_min) VALUES (?,?,?,?)', [$sku, $marca, $modelo, $min ?? 0]);
                $pid = (int)$pdo->lastInsertId();
                $p = ['id' => $pid, 'stock' => 0];
                $res['nuevos']++;
            }
            if ($upc !== '' && $upc !== $sku) q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$pid, $upc]);

            if ($actualizar_stock && $stock_txt !== '') {
                if (!is_numeric(str_replace(',', '', $stock_txt))) {
                    if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n ($sku): stock \"$stock_txt\" no es número; no se cambió.";
                } else {
                    $nuevo = entero($stock_txt);
                    $actual = (int)$p['stock'];
                    if ($nuevo !== $actual) {
                        q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $pid]);
                        q("INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, nota, usuario_id) VALUES (?, 'ajuste', ?, ?, ?, 'Importación', ?)",
                            [$pid, $nuevo - $actual, $actual, $nuevo, $usuario_id]);
                        $res['ajustes']++;
                    }
                }
            }
            if (++$en_lote >= 1000) { $pdo->commit(); $pdo->beginTransaction(); $en_lote = 0; }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        error_log('importar: ' . $ex->getMessage());
        throw new RuntimeException("No se pudo importar: la fila $fila_n tiene un dato que no cabe o no es válido. No se guardó nada de este archivo.");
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
            $_SESSION['resultado_importar'] = importar_csv($_FILES['archivo']['tmp_name'], isset($_POST['actualizar_stock']), (int)usuario()['id']);
            evaluar_todas_las_alertas();
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        // Redirige para que recargar la página no vuelva a importar el archivo
        redirigir('?p=importar');
    }
    $resultado = $_SESSION['resultado_importar'] ?? null;
    unset($_SESSION['resultado_importar']);
    vista('importar', ['titulo' => 'Importar inventario', 'resultado' => $resultado]);
}

/* ---------- Usuarios ---------- */

function pagina_usuarios(string $metodo): void
{
    exigir('usuarios');
    if ($metodo === 'POST') {
        try {
            $id = entero($_POST['id'] ?? 0);
            $nombre = trim((string)($_POST['nombre'] ?? ''));
            $usr = mb_strtolower(trim((string)($_POST['usuario'] ?? '')));
            $rol = (string)($_POST['rol'] ?? '');
            $email = trim((string)($_POST['email'] ?? ''));
            $pass = (string)($_POST['pass'] ?? '');
            if ($nombre === '' || !preg_match('/^[a-z0-9._-]{3,50}$/', $usr)) throw new RuntimeException('Nombre y usuario (3 a 50 letras o números, sin espacios) son obligatorios.');
            if (!isset(NOMBRES_ROL[$rol])) throw new RuntimeException('Rol no válido.');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Correo no válido.');
            if (valor('SELECT id FROM usuarios WHERE usuario = ? AND id <> ?', [$usr, $id])) throw new RuntimeException('Ese usuario ya existe.');
            $activo = isset($_POST['activo']) ? 1 : 0;
            if ($id === (int)usuario()['id'] && (!$activo || $rol !== 'admin')) throw new RuntimeException('No puedes quitarte a ti mismo el rol de administrador ni desactivarte.');
            if ($id) {
                q('UPDATE usuarios SET nombre=?, usuario=?, email=?, rol=?, activo=? WHERE id=?', [$nombre, $usr, $email ?: null, $rol, $activo, $id]);
                if ($pass !== '') {
                    if (strlen($pass) < 10) throw new RuntimeException('La contraseña debe tener al menos 10 caracteres.');
                    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
                }
                flash('Usuario guardado.');
            } else {
                if (strlen($pass) < 10) throw new RuntimeException('La contraseña debe tener al menos 10 caracteres.');
                q('INSERT INTO usuarios (nombre, usuario, email, pass_hash, rol, activo) VALUES (?,?,?,?,?,?)',
                    [$nombre, $usr, $email ?: null, password_hash($pass, PASSWORD_DEFAULT), $rol, $activo]);
                flash('Usuario creado.');
            }
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirigir('?p=usuarios');
    }
    $editar = !empty($_GET['id']) ? fila('SELECT * FROM usuarios WHERE id = ?', [entero($_GET['id'])]) : null;
    $rows = filas('SELECT id, nombre, usuario, email, rol, activo, creado FROM usuarios ORDER BY activo DESC, nombre');
    vista('usuarios', compact('rows', 'editar') + ['titulo' => 'Usuarios']);
}

function pagina_cuenta(string $metodo): void
{
    $u = usuario();
    if ($metodo === 'POST') {
        $h = valor('SELECT pass_hash FROM usuarios WHERE id = ?', [$u['id']]);
        $nueva = (string)($_POST['nueva'] ?? '');
        if (!password_verify((string)($_POST['actual'] ?? ''), $h)) flash('La contraseña actual no es correcta.', 'error');
        elseif (strlen($nueva) < 10) flash('La nueva contraseña debe tener al menos 10 caracteres.', 'error');
        else {
            q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($nueva, PASSWORD_DEFAULT), $u['id']]);
            flash('Contraseña cambiada.');
        }
        redirigir('?p=cuenta');
    }
    vista('cuenta', ['titulo' => 'Mi cuenta']);
}
