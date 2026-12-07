<?php
declare(strict_types=1);

/* ---------- Listas · ?p=listas ----------
   "Lo que se elige al registrar una venta, sin tener que teclearlo."
   Personas, canales y cuentas tienen registro propio (LISTAS_REGISTRO en catalogos.php);
   marcas, colores y tipos van en `catalogo`; ubicaciones en su tabla. */

const PESTANAS_LISTAS = [
    'trabajador' => 'Trabajadores',
    'canal' => 'Canales de venta',
    'cuenta_ml' => 'Cuentas de Mercado Libre',
    'cuenta_pago' => 'Cuentas de pago',
    'linea_venta' => 'Teléfonos de venta',
    'linea' => 'Líneas',
    'marca' => 'Marcas',
    'color' => 'Colores',
    'tipo' => 'Tipos',
    'ubicacion' => 'Ubicaciones',
    'paqueteria' => 'Paqueterías',
];

function pagina_listas(string $metodo): void
{
    exigir('listas');
    $tab = is_string($_GET['tab'] ?? null) && isset(PESTANAS_LISTAS[$_GET['tab']]) ? $_GET['tab'] : 'trabajador';
    $es_registro = isset(LISTAS_REGISTRO[$tab]);

    if ($metodo === 'POST') {
        try {
            $accion = (string)($_POST['accion'] ?? '');
            if ($es_registro) accion_lista_registro($tab, $accion);
            elseif ($tab === 'ubicacion') accion_lista_ubicaciones($accion);
            else accion_lista_catalogo($tab, $accion);
        } catch (Throwable $ex) {
            if ($ex instanceof PDOException) error_log('Listas: ' . $ex->getMessage());
            flash(es_duplicado($ex) ? 'Ya existe uno con ese nombre.' : ($ex instanceof PDOException ? 'No se pudo guardar. Intenta de nuevo.' : $ex->getMessage()), 'error');
        }
        redirigir('?p=listas&tab=' . $tab);
    }

    $buscar = is_scalar($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
    $usuarios = [];
    if ($es_registro) {
        $d = LISTAS_REGISTRO[$tab];
        $col = $d['columna'];
        $where = '1=1';
        $par = [];
        if ($buscar !== '') { $where = "x.$col LIKE ?"; $par[] = patron_like($buscar); }
        $extra = $tab === 'trabajador' ? ', u.nombre usuario_nombre, u.usuario usuario_login' : '';
        $union = $tab === 'trabajador' ? ' LEFT JOIN usuarios u ON u.id = x.usuario_id' : '';
        $pg = paginar(
            "SELECT COUNT(*) FROM {$d['tabla']} x WHERE $where",
            "SELECT x.*, ({$d['usos']}) usos $extra FROM {$d['tabla']} x $union WHERE $where ORDER BY x.activo DESC, {$d['orden']}",
            $par, 25);
        if ($tab === 'trabajador') {
            $usuarios = filas('SELECT u.id, u.nombre, u.usuario, t.id trabajador_id FROM usuarios u
                                 LEFT JOIN trabajadores t ON t.usuario_id = u.id
                                WHERE u.activo = 1 ORDER BY u.nombre');
        }
    } elseif ($tab === 'ubicacion') {
        $where = '1=1';
        $par = [];
        if ($buscar !== '') { $where = '(u.piso LIKE ? OR u.seccion LIKE ?)'; $par = [patron_like($buscar), patron_like($buscar)]; }
        $pg = paginar(
            "SELECT COUNT(*) FROM ubicaciones u WHERE $where",
            "SELECT u.*, (SELECT COUNT(*) FROM productos p WHERE p.ubicacion_id = u.id) usos
               FROM ubicaciones u WHERE $where ORDER BY u.activo DESC, u.piso, u.seccion",
            $par, 25);
    } else {
        $where = 'c.grupo = ?';
        $par = [$tab];
        if ($buscar !== '') {
            // En marcas también se busca por el nombre de su línea.
            $where .= $tab === 'marca' ? ' AND (c.valor LIKE ? OR l.valor LIKE ?)' : ' AND c.valor LIKE ?';
            $par[] = patron_like($buscar);
            if ($tab === 'marca') $par[] = patron_like($buscar);
        }
        if ($tab === 'marca' && ($_GET['linea'] ?? '') !== '') {
            if ($_GET['linea'] === 'sin') $where .= ' AND c.padre_id IS NULL';
            else { $where .= ' AND c.padre_id = ?'; $par[] = entero($_GET['linea']); }
        }
        // Productos que lo usan (una línea: los de todas sus marcas) y, en líneas, cuántas marcas tiene.
        $usos = $tab === 'linea'
            ? '(SELECT COUNT(*) FROM productos p JOIN catalogo m ON m.id = p.marca_id WHERE m.padre_id = c.id) usos, (SELECT COUNT(*) FROM catalogo m WHERE m.padre_id = c.id) marcas'
            : '(SELECT COUNT(*) FROM productos p WHERE p.' . COLUMNA_PRODUCTO_CATALOGO[$tab] . ' = c.id) usos';
        $pg = paginar(
            "SELECT COUNT(*) FROM catalogo c LEFT JOIN catalogo l ON l.id = c.padre_id WHERE $where",
            "SELECT c.*, l.valor linea, $usos
               FROM catalogo c LEFT JOIN catalogo l ON l.id = c.padre_id WHERE $where ORDER BY c.activo DESC, " . ($tab === 'marca' ? 'l.valor IS NOT NULL DESC, l.valor, ' : '') . 'c.valor',
            $par, 25);
    }
    vista($es_registro ? 'listas_registro' : 'listas', [
        'titulo' => 'Listas',
        'tab' => $tab,
        'pg' => $pg,
        'editar' => entero($_GET['editar'] ?? 0),
        'pisos' => $tab === 'ubicacion' ? pisos() : [],
        'usuarios' => $usuarios,
        'lineas' => $tab === 'marca' ? opciones_catalogo('linea', null, true) : [],
    ]);
}

/** Lee y valida los campos de una lista de registro. Regresa [columna => valor]. */
function campos_lista_de_formulario(string $lista, array $post, ?int $id): array
{
    $out = [];
    foreach (LISTAS_REGISTRO[$lista]['campos'] as $col => [$etiqueta, $tipo, $largo, $obligatorio]) {
        $v = is_scalar($post[$col] ?? null) ? trim(preg_replace('/\s+/u', ' ', (string)$post[$col])) : '';
        switch ($tipo) {
            case 'texto':
                if ($v === '' && $obligatorio) throw new RuntimeException("Escribe: $etiqueta.");
                if (mb_strlen($v) > $largo) throw new RuntimeException("$etiqueta: máximo $largo caracteres.");
                $out[$col] = $v === '' ? null : $v;
                break;
            case 'email':
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("$etiqueta no es válido.");
                if (mb_strlen($v) > $largo) throw new RuntimeException("$etiqueta: máximo $largo caracteres.");
                $out[$col] = $v === '' ? null : mb_strtolower($v);
                break;
            case 'check':
                $out[$col] = !empty($post[$col]) ? 1 : 0;
                break;
            case 'terminacion':   // últimos 4 dígitos de una tarjeta
                if ($v === '' && $obligatorio) throw new RuntimeException("Escribe: $etiqueta.");
                if ($v !== '' && !preg_match('/^\d{4}$/', $v)) throw new RuntimeException("$etiqueta: escribe los 4 últimos dígitos.");
                $out[$col] = $v === '' ? null : $v;
                break;
            case 'numero':
                $out[$col] = max(0, min($largo, entero($v)));
                break;
            case 'usuario':
                $uid = entero($v);
                if ($uid <= 0) { $out[$col] = null; break; }
                if (!valor('SELECT id FROM usuarios WHERE id = ? AND activo = 1', [$uid])) throw new RuntimeException('Esa cuenta de acceso no existe o está desactivada.');
                $otro = valor('SELECT nombre FROM trabajadores WHERE usuario_id = ? AND id <> ?', [$uid, (int)$id]);
                if ($otro) throw new RuntimeException("Esa cuenta ya está ligada al trabajador \"$otro\".");
                $out[$col] = $uid;
                break;
        }
    }
    return $out;
}

/** Texto legible de un valor para la bitácora. */
function texto_campo_lista(string $tipo, $v): string
{
    if ($tipo === 'check') return $v ? 'sí' : 'no';
    if ($tipo === 'usuario') return $v ? (string)valor('SELECT usuario FROM usuarios WHERE id = ?', [(int)$v]) : 'ninguna';
    return $v === null || $v === '' ? '(vacío)' : (string)$v;
}

function accion_lista_registro(string $lista, string $accion): void
{
    $d = LISTAS_REGISTRO[$lista];
    $col = $d['columna'];
    $quien = usuario()['nombre'];
    if ($accion === 'agregar') {
        $datos = campos_lista_de_formulario($lista, $_POST, null);
        $cols = array_keys($datos);
        q("INSERT INTO {$d['tabla']} (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($datos));
        $id = (int)db()->lastInsertId();
        bitacora('listas', "$quien agregó {$d['singular']} \"{$datos[$col]}\"", $lista, $id);
        flash(ucfirst($d['singular']) . " \"{$datos[$col]}\" agregado.");
        return;
    }
    $id = entero($_POST['id'] ?? 0);
    $actual = fila("SELECT x.*, ({$d['usos']}) usos FROM {$d['tabla']} x WHERE x.id = ?", [$id]);
    if (!$actual) throw new RuntimeException('Ese registro no existe.');
    switch ($accion) {
        case 'editar':
            $datos = campos_lista_de_formulario($lista, $_POST, $id);
            $cambios = [];
            foreach ($datos as $c => $v) {
                if ((string)$actual[$c] === (string)$v) continue;
                $tipo = $d['campos'][$c][1];
                $cambios[] = $d['campos'][$c][0] . ' ' . antes_despues(texto_campo_lista($tipo, $actual[$c]), texto_campo_lista($tipo, $v));
            }
            if (!$cambios) return;
            q("UPDATE {$d['tabla']} SET " . implode(', ', array_map(fn($c) => "$c = ?", array_keys($datos))) . ' WHERE id = ?',
                array_merge(array_values($datos), [$id]));
            bitacora('listas', "$quien cambió {$d['singular']} \"{$actual[$col]}\": " . implode('; ', $cambios), $lista, $id);
            flash('Cambios guardados.');
            break;
        case 'activar':
        case 'desactivar':
            $activo = $accion === 'activar' ? 1 : 0;
            q("UPDATE {$d['tabla']} SET activo = ? WHERE id = ?", [$activo, $id]);
            bitacora('listas', "$quien " . ($activo ? 'reactivó' : 'desactivó') . " {$d['singular']} \"{$actual[$col]}\"", $lista, $id);
            flash($activo ? 'Reactivado: vuelve a salir al capturar.' : 'Desactivado: ya no sale al capturar, pero sigue en filtros e historial.');
            break;
        case 'borrar':
            if ((int)$actual['usos'] > 0) throw new RuntimeException('No se puede borrar porque ya se usa. Desactívalo.');
            q("DELETE FROM {$d['tabla']} WHERE id = ?", [$id]);
            bitacora('listas', "$quien borró {$d['singular']} \"{$actual[$col]}\" (no se había usado)", $lista, $id);
            flash('Borrado.');
            break;
        default:
            throw new RuntimeException('Acción no válida.');
    }
}

// Columna de productos que apunta a cada grupo (la línea no: sale de la marca).
const COLUMNA_PRODUCTO_CATALOGO = ['marca' => 'marca_id', 'color' => 'color_id', 'tipo' => 'tipo_id'];

function accion_lista_catalogo(string $grupo, string $accion): void
{
    $nombre_grupo = mb_strtolower(GRUPOS_CATALOGO[$grupo][0]);
    $quien = usuario()['nombre'];
    if ($accion === 'agregar') {
        $r = agregar_a_catalogo($grupo, (string)($_POST['valor'] ?? ''), entero($_POST['padre_id'] ?? 0) ?: null);
        flash($r['nuevo'] ? ucfirst($nombre_grupo) . " \"{$r['valor']}\" agregada." : "\"{$r['valor']}\" ya existía en la lista.", $r['nuevo'] ? 'ok' : 'aviso');
        return;
    }
    $id = entero($_POST['id'] ?? 0);
    $actual = fila('SELECT * FROM catalogo WHERE id = ? AND grupo = ?', [$id, $grupo]);
    if (!$actual) throw new RuntimeException('Ese valor no existe.');
    switch ($accion) {
        case 'mover':
            if ($grupo !== 'marca') throw new RuntimeException('Acción no válida.');
            mover_marca_de_linea($id, entero($_POST['padre_id'] ?? 0) ?: null);
            flash('Marca movida de línea.');
            break;
        case 'renombrar':
            $valor = trim(preg_replace('/\s+/u', ' ', (string)($_POST['valor'] ?? '')));
            if ($valor === '' || mb_strlen($valor) > 100) throw new RuntimeException('Escribe un nombre de 1 a 100 caracteres.');
            if ($valor === $actual['valor']) return;
            $otro = valor('SELECT id FROM catalogo WHERE grupo = ? AND valor = ? AND padre_id <=> ? AND id <> ?', [$grupo, $valor, $actual['padre_id'], $id]);
            if ($otro) throw new RuntimeException("Ya existe \"$valor\" en la lista.");
            q('UPDATE catalogo SET valor = ? WHERE id = ?', [$valor, $id]);
            bitacora('listas', "$quien renombró $nombre_grupo " . antes_despues($actual['valor'], $valor), 'catalogo', $id);
            flash('Nombre cambiado. Se ve así en todos los productos que lo usan.');
            break;
        case 'activar':
        case 'desactivar':
            $activo = $accion === 'activar' ? 1 : 0;
            q('UPDATE catalogo SET activo = ? WHERE id = ?', [$activo, $id]);
            bitacora('listas', "$quien " . ($activo ? 'reactivó' : 'desactivó') . " $nombre_grupo \"{$actual['valor']}\"", 'catalogo', $id);
            flash($activo ? 'Reactivado: vuelve a salir en las listas.' : 'Desactivado: ya no sale al capturar, pero los productos que lo tienen lo conservan.');
            break;
        case 'borrar':
            if ($grupo === 'linea' && (int)valor('SELECT COUNT(*) FROM catalogo WHERE padre_id = ?', [$id]) > 0) {
                throw new RuntimeException('No se puede borrar porque tiene marcas. Muévelas a otra línea o desactívala.');
            }
            if ($grupo !== 'linea' && (int)valor('SELECT COUNT(*) FROM productos WHERE ' . COLUMNA_PRODUCTO_CATALOGO[$grupo] . ' = ?', [$id]) > 0) {
                throw new RuntimeException('No se puede borrar porque hay productos que lo usan. Desactívalo.');
            }
            q('DELETE FROM catalogo WHERE id = ?', [$id]);
            bitacora('listas', "$quien borró $nombre_grupo \"{$actual['valor']}\" (no tenía productos)", 'catalogo', $id);
            flash('Borrado.');
            break;
        default:
            throw new RuntimeException('Acción no válida.');
    }
}

function accion_lista_ubicaciones(string $accion): void
{
    $quien = usuario()['nombre'];
    $leer = function (): array {
        $piso = trim(preg_replace('/\s+/u', ' ', (string)($_POST['piso'] ?? '')));
        $seccion = trim(preg_replace('/\s+/u', ' ', (string)($_POST['seccion'] ?? '')));
        if ($piso === '' || mb_strlen($piso) > 40) throw new RuntimeException('Escribe el piso (máximo 40 caracteres).');
        if (mb_strlen($seccion) > 40) throw new RuntimeException('El anaquel o sección es muy largo (máximo 40 caracteres).');
        return [$piso, $seccion];
    };
    if ($accion === 'agregar') {
        [$piso, $seccion] = $leer();
        if (valor('SELECT id FROM ubicaciones WHERE piso = ? AND seccion = ?', [$piso, $seccion])) {
            throw new RuntimeException('Esa ubicación ya existe.');
        }
        q('INSERT INTO ubicaciones (piso, seccion) VALUES (?,?)', [$piso, $seccion]);
        $id = (int)db()->lastInsertId();
        bitacora('listas', "$quien agregó la ubicación \"" . texto_ubicacion($piso, $seccion) . '"', 'ubicacion', $id);
        flash('Ubicación agregada.');
        return;
    }
    $id = entero($_POST['id'] ?? 0);
    $actual = fila('SELECT * FROM ubicaciones WHERE id = ?', [$id]);
    if (!$actual) throw new RuntimeException('Esa ubicación no existe.');
    $txt = texto_ubicacion($actual['piso'], $actual['seccion']);
    switch ($accion) {
        case 'renombrar':
            [$piso, $seccion] = $leer();
            if ($piso === $actual['piso'] && $seccion === $actual['seccion']) return;
            if (valor('SELECT id FROM ubicaciones WHERE piso = ? AND seccion = ? AND id <> ?', [$piso, $seccion, $id])) {
                throw new RuntimeException('Ya existe otra ubicación igual.');
            }
            q('UPDATE ubicaciones SET piso = ?, seccion = ? WHERE id = ?', [$piso, $seccion, $id]);
            bitacora('listas', "$quien cambió la ubicación " . antes_despues($txt, texto_ubicacion($piso, $seccion)), 'ubicacion', $id);
            flash('Ubicación cambiada.');
            break;
        case 'activar':
        case 'desactivar':
            $activo = $accion === 'activar' ? 1 : 0;
            q('UPDATE ubicaciones SET activo = ? WHERE id = ?', [$activo, $id]);
            bitacora('listas', "$quien " . ($activo ? 'reactivó' : 'desactivó') . " la ubicación \"$txt\"", 'ubicacion', $id);
            flash($activo ? 'Ubicación reactivada.' : 'Ubicación desactivada: ya no sale al capturar.');
            break;
        case 'borrar':
            if ((int)valor('SELECT COUNT(*) FROM productos WHERE ubicacion_id = ?', [$id]) > 0) {
                throw new RuntimeException('No se puede borrar porque hay productos en esa ubicación. Desactívala o muévelos primero.');
            }
            q('DELETE FROM ubicaciones WHERE id = ?', [$id]);
            bitacora('listas', "$quien borró la ubicación \"$txt\" (no tenía productos)", 'ubicacion', $id);
            flash('Ubicación borrada.');
            break;
        default:
            throw new RuntimeException('Acción no válida.');
    }
}
