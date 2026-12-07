<?php
declare(strict_types=1);

/* ============================================================================
 * Cuentas (5.10), Seguridad (5.11) y Configuración (5.12). Solo admin.
 * ========================================================================== */

/* ---------- Cuentas, ruta ?p=usuarios ---------- */

/** Admins activos sin contar a $excepto (para la regla del último admin). */
function admins_activos(int $excepto = 0): int
{
    return (int)valor("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1 AND id <> ?", [$excepto]);
}

/** Guarda una cuenta nueva o editada. Regresa el id. Todo en una transacción y con bitácora. */
function guardar_cuenta(array $post, array $quien): int
{
    $id = entero($post['id'] ?? 0);
    $nombre = mb_substr(trim((string)($post['nombre'] ?? '')), 0, 100);
    $usr = mb_strtolower(trim((string)($post['usuario'] ?? '')));
    $rol = (string)($post['rol'] ?? '');
    $email = mb_substr(trim((string)($post['email'] ?? '')), 0, 150);
    $telefono = telefono_whatsapp($post['telefono'] ?? '');
    $pass = (string)($post['pass'] ?? '');
    $activo = isset($post['activo']) ? 1 : 0;
    $como_trabajador = isset($post['trabajador']);

    if ($nombre === '' || !preg_match('/^[a-z0-9._-]{3,50}$/', $usr)) throw new RuntimeException('Nombre y usuario (3 a 50 letras o números, sin espacios) son obligatorios.');
    if (!isset(NOMBRES_ROL[$rol])) throw new RuntimeException('Rol no válido.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Correo no válido.');
    if ($pass !== '' && strlen($pass) < 10) throw new RuntimeException('La contraseña debe tener al menos 10 caracteres.');
    if (!$id && $pass === '') throw new RuntimeException('La contraseña debe tener al menos 10 caracteres.');
    if (valor('SELECT id FROM usuarios WHERE usuario = ? AND id <> ?', [$usr, $id])) throw new RuntimeException('Ese usuario ya existe.');
    if ($usr === USUARIO_INTEGRACIONES || ($id && valor('SELECT 1 FROM usuarios WHERE id = ? AND usuario = ?', [$id, USUARIO_INTEGRACIONES]))) {
        throw new RuntimeException('"Integraciones" es el usuario con el que entran solas las ventas de Mercado Libre y la página: no se edita ni se usa para entrar.');
    }

    $yo = (int)$quien['id'];
    $soy_principal = es_admin_principal($yo);
    $principal = admin_principal_id();
    db()->beginTransaction();
    try {
        if ($id) {
            $antes = fila('SELECT * FROM usuarios WHERE id = ? FOR UPDATE', [$id]);
            if (!$antes) throw new RuntimeException('Esa cuenta no existe.');
            if ($id === $yo && !$activo) throw new RuntimeException('No puedes desactivar tu propia cuenta.');
            // Solo el principal crea o cambia cuentas de administrador (cada admin sí edita sus propios datos).
            $propia_sin_rol = $id === $yo && $antes['rol'] === $rol;
            if (!$soy_principal && !$propia_sin_rol && ($rol === 'admin' || $antes['rol'] === 'admin')) {
                throw new RuntimeException('Solo el administrador principal puede crear o cambiar cuentas de administrador.');
            }
            if ($id === $principal && ($rol !== 'admin' || !$activo)) {
                throw new RuntimeException('Esta cuenta es la del administrador principal: primero pasa ese cargo a otro administrador.');
            }
            // Bloquea a los admins activos para que dos cambios al mismo tiempo no dejen el sistema sin admin.
            filas("SELECT id FROM usuarios WHERE rol = 'admin' AND activo = 1 FOR UPDATE");
            if ($antes['rol'] === 'admin' && (int)$antes['activo'] === 1 && ($rol !== 'admin' || !$activo) && admins_activos($id) === 0) {
                throw new RuntimeException('Debe quedar al menos un administrador activo.');
            }
            q('UPDATE usuarios SET nombre = ?, usuario = ?, email = ?, telefono = ?, rol = ?, activo = ? WHERE id = ?', [$nombre, $usr, $email ?: null, $telefono, $rol, $activo, $id]);
            if ($pass !== '') q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);

            $cambios = [];
            if ($antes['nombre'] !== $nombre) $cambios[] = 'nombre ' . antes_despues($antes['nombre'], $nombre);
            if ($antes['usuario'] !== $usr) $cambios[] = 'usuario ' . antes_despues($antes['usuario'], $usr);
            if ((string)$antes['email'] !== $email) $cambios[] = 'correo ' . antes_despues($antes['email'], $email);
            if ((string)$antes['telefono'] !== (string)$telefono) $cambios[] = 'teléfono ' . antes_despues($antes['telefono'], $telefono);
            if ($antes['rol'] !== $rol) $cambios[] = 'rol ' . antes_despues(NOMBRES_ROL[$antes['rol']] ?? $antes['rol'], NOMBRES_ROL[$rol]);
            if ((int)$antes['activo'] !== $activo) $cambios[] = $activo ? 'la reactivó' : 'la desactivó';
            if ($pass !== '') $cambios[] = 'cambió la contraseña';

            // Desactivar o cambiar la contraseña de otra persona cierra sus sesiones al instante.
            $cerradas = 0;
            if ((!$activo && (int)$antes['activo'] === 1) || ($pass !== '' && $id !== $yo)) {
                $cerradas = cerrar_sesiones_de_usuario($id, $yo);
            }
            if ($cerradas) $cambios[] = "se cerraron $cerradas " . ($cerradas === 1 ? 'sesión abierta' : 'sesiones abiertas');
            if ($cambios) bitacora('usuario_cambio', $quien['nombre'] . " cambió la cuenta de {$antes['nombre']}: " . implode('; ', $cambios), 'usuario', $id);
        } else {
            if (!$soy_principal && $rol === 'admin') throw new RuntimeException('Solo el administrador principal puede crear o cambiar cuentas de administrador.');
            q('INSERT INTO usuarios (nombre, usuario, email, telefono, pass_hash, rol, activo) VALUES (?,?,?,?,?,?,?)',
                [$nombre, $usr, $email ?: null, $telefono, password_hash($pass, PASSWORD_DEFAULT), $rol, $activo]);
            $id = (int)db()->lastInsertId();
            bitacora('usuario_alta', $quien['nombre'] . " creó la cuenta de $nombre (" . NOMBRES_ROL[$rol] . ($activo ? '' : ', inactiva') . ')', 'usuario', $id);
        }

        // "Crear también como trabajador": liga o crea el trabajador para Registrar venta.
        if ($como_trabajador && !valor('SELECT id FROM trabajadores WHERE usuario_id = ?', [$id])) {
            q('INSERT INTO trabajadores (nombre, email, usuario_id) VALUES (?,?,?)', [$nombre, $email ?: null, $id]);
            $tid = (int)db()->lastInsertId();
            bitacora('listas', $quien['nombre'] . " agregó al trabajador \"$nombre\" ligado a su cuenta", 'trabajador', $tid);
        }
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
    return $id;
}

/** El principal pasa su cargo a otro administrador activo. */
function pasar_admin_principal(int $id, array $quien): void
{
    if (!es_admin_principal((int)$quien['id'])) throw new RuntimeException('Solo el administrador principal puede pasar su cargo.');
    $u = fila("SELECT id, nombre FROM usuarios WHERE id = ? AND rol = 'admin' AND activo = 1 AND usuario <> ?", [$id, USUARIO_INTEGRACIONES]);
    if (!$u) throw new RuntimeException('Elige una cuenta de administrador activa.');
    if ((int)$u['id'] === (int)$quien['id']) return;
    guardar_ajuste('admin_principal', (string)$u['id']);
    bitacora('usuario_cambio', $quien['nombre'] . " pasó el cargo de administrador principal a {$u['nombre']}", 'usuario', (int)$u['id']);
}

function pagina_usuarios(string $metodo): void
{
    exigir('cuentas');
    $quien = usuario();
    if ($metodo === 'POST' && ($_POST['accion'] ?? '') === 'principal') {
        try {
            pasar_admin_principal(entero($_POST['id'] ?? 0), $quien);
            flash('Listo: el administrador principal cambió.');
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=usuarios');
    }
    if ($metodo === 'POST') {
        try {
            $id = guardar_cuenta($_POST, $quien);
            flash(entero($_POST['id'] ?? 0) ? 'Cuenta guardada.' : 'Cuenta creada.');
            // Si se quitó a sí mismo el rol de admin, ya no puede ver esta pantalla.
            redirigir(usuario_sigue_siendo_admin((int)$quien['id']) ? '?p=usuarios' : '?p=inicio');
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            $id = entero($_POST['id'] ?? 0);
            redirigir($id ? '?p=usuarios&id=' . $id : '?p=usuarios&nueva=1');
        }
    }

    $w = ['1=1'];
    $par = [];
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    if ($q !== '') {
        $w[] = '(u.nombre LIKE ? OR u.email LIKE ? OR u.usuario LIKE ?)';
        array_push($par, "%$q%", "%$q%", "%$q%");
    }
    $rol = (string)($_GET['rol'] ?? '');
    if (isset(NOMBRES_ROL[$rol])) { $w[] = 'u.rol = ?'; $par[] = $rol; }
    $act = (string)($_GET['activo'] ?? '');
    if ($act === '1' || $act === '0') { $w[] = 'u.activo = ?'; $par[] = (int)$act; }

    $rows = filas('SELECT u.id, u.nombre, u.usuario, u.email, u.rol, u.activo, u.creado, u.ultimo_acceso,
                          (SELECT COUNT(*) FROM sesiones s WHERE s.usuario_id = u.id AND ' . sql_sesion_viva() . ') AS sesiones
                   FROM usuarios u WHERE ' . implode(' AND ', $w) . ' ORDER BY u.activo DESC, u.nombre', $par);
    $total = (int)valor('SELECT COUNT(*) FROM usuarios');
    $editar = !empty($_GET['id']) ? fila('SELECT * FROM usuarios WHERE id = ?', [entero($_GET['id'])]) : null;
    $mostrar_form = $editar || isset($_GET['nueva']);
    $es_trabajador = $editar ? (bool)valor('SELECT id FROM trabajadores WHERE usuario_id = ?', [(int)$editar['id']]) : false;
    $filtros = [
        ['nombre' => 'rol', 'etiqueta' => 'Rol', 'opciones' => NOMBRES_ROL],
        ['nombre' => 'activo', 'etiqueta' => 'Estado', 'opciones' => ['1' => 'Activas', '0' => 'Inactivas']],
    ];
    vista('usuarios', compact('rows', 'editar', 'mostrar_form', 'es_trabajador', 'filtros', 'total', 'quien') + ['titulo' => 'Cuentas']);
}

function usuario_sigue_siendo_admin(int $id): bool
{
    return valor("SELECT id FROM usuarios WHERE id = ? AND rol = 'admin' AND activo = 1", [$id]) !== null;
}

/** Mi cuenta: cambiar la propia contraseña. Cierra las otras sesiones abiertas de la misma persona. */
function pagina_cuenta(string $metodo): void
{
    $u = usuario();
    // Telegram (cualquier rol: avisos a los administradores y fotos de evidencia para todos): ligar, probar o quitar.
    $tg = (string)($_POST['telegram'] ?? '');
    if ($metodo === 'POST' && $tg !== '') {
        try {
            if ($tg === 'ligar') {
                if (!telegram_activo()) throw new RuntimeException('El bot de Telegram no está configurado.');
                $url = telegram_enlace('LIGAR_' . telegram_crear_codigo((int)$u['id'], 'ligar'));
                header('Location: ' . $url, true, 303);   // abre el bot; al tocar "Iniciar" queda ligado
                exit;
            }
            elseif ($tg === 'probar') {
                $chat = telegram_chat_de((int)$u['id']);
                if (!$chat || !enviar_telegram($chat, 'Prueba: los avisos del inventario sí te llegan.')) throw new RuntimeException('No se pudo mandar el mensaje. Revisa que no hayas bloqueado al bot.');
                flash('Mensaje de prueba enviado.');
            } elseif ($tg === 'quitar') { telegram_desligar($u); flash('Ya no te llegarán avisos por Telegram.'); }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=cuenta#telegram');
    }
    if ($metodo === 'POST') {
        $h = valor('SELECT pass_hash FROM usuarios WHERE id = ?', [$u['id']]);
        $nueva = (string)($_POST['nueva'] ?? '');
        if (!password_verify((string)($_POST['actual'] ?? ''), $h)) flash('La contraseña actual no es correcta.', 'error');
        elseif (strlen($nueva) < 10) flash('La nueva contraseña debe tener al menos 10 caracteres.', 'error');
        else {
            q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($nueva, PASSWORD_DEFAULT), $u['id']]);
            $otras = q('UPDATE sesiones SET cerrada = NOW() WHERE usuario_id = ? AND cerrada IS NULL AND id <> ?', [$u['id'], (string)sesion_actual_id()])->rowCount();
            bitacora('usuario_cambio', $u['nombre'] . ' cambió su contraseña' . ($otras ? " y se cerraron sus otras $otras " . ($otras === 1 ? 'sesión' : 'sesiones') : ''), 'usuario', (int)$u['id']);
            flash('Contraseña cambiada.' . ($otras ? ' Se cerró tu sesión en los otros dispositivos.' : ''));
        }
        redirigir('?p=cuenta');
    }
    vista('cuenta', ['titulo' => 'Mi cuenta']);
}

/* ---------- Seguridad, ruta ?p=seguridad ---------- */
/* Pestañas: sesiones abiertas · bitácora (filtrable por usuario) · por usuario (cuántas acciones de cada
   tipo hizo cada usuario en el periodo). Todo lo que hace un usuario queda con su nombre. */

/** [id => nombre] de todos los usuarios (activos o no), para filtrar la bitácora. */
function opciones_usuarios(): array
{
    $op = [];
    foreach (filas('SELECT id, nombre, activo FROM usuarios ORDER BY activo DESC, nombre') as $u) $op[(int)$u['id']] = $u['nombre'] . ($u['activo'] ? '' : ' (inactivo)');
    return $op;
}

/** Columnas del resumen por usuario: [etiqueta => tipos de la bitácora que cuenta]. */
const ACTIVIDAD_COLUMNAS = [
    'Entradas' => ['acceso'],
    'Ventas y notas' => ['venta_alta'],
    'Cambios a ventas' => ['venta_cambio'],
    'Pagos' => ['nota_pago'],
    'Surtidas' => ['venta_surtida', 'venta_forzada'],
    'Empacados / entregados' => ['venta_estado'],
    'Canceladas' => ['venta_cancelada'],
    'Inventario' => ['correccion', 'conteo', 'producto_alta', 'producto_cambio', 'compra', 'full'],
];

/** Por usuario: cuántos registros de cada tipo hizo en el periodo, el total y su última acción. */
function actividad_por_usuario(string $desde, string $hasta): array
{
    $out = [];
    foreach (filas("SELECT u.id, u.nombre, u.rol, u.activo, b.tipo, COUNT(*) n, MAX(b.creado) ultima
                      FROM bitacora b JOIN usuarios u ON u.id = b.usuario_id
                     WHERE b.creado >= ? AND b.creado < ? + INTERVAL 1 DAY
                     GROUP BY u.id, u.nombre, u.rol, u.activo, b.tipo", [$desde . ' 00:00:00', $hasta]) as $r) {
        $id = (int)$r['id'];
        $out[$id] ??= ['id' => $id, 'nombre' => $r['nombre'], 'rol' => $r['rol'], 'activo' => (int)$r['activo'], 'total' => 0, 'ultima' => null,
                       'col' => array_fill_keys(array_keys(ACTIVIDAD_COLUMNAS), 0)];
        $out[$id]['total'] += (int)$r['n'];
        if ($out[$id]['ultima'] === null || $r['ultima'] > $out[$id]['ultima']) $out[$id]['ultima'] = $r['ultima'];
        foreach (ACTIVIDAD_COLUMNAS as $col => $tipos) if (in_array($r['tipo'], $tipos, true)) $out[$id]['col'][$col] += (int)$r['n'];
    }
    uasort($out, fn($a, $b) => $b['total'] <=> $a['total']);
    return array_values($out);
}

/** Liga a la ficha de lo que se cambió (venta, producto…), o null. */
function liga_entidad_bitacora(?string $entidad, $id): ?string
{
    if (!$id) return null;
    $rutas = ['venta' => 'venta', 'producto' => 'producto', 'orden_compra' => 'compras', 'envio_full' => 'full', 'conteo' => 'conteo'];
    return isset($rutas[$entidad]) ? '?p=' . $rutas[$entidad] . '&id=' . (int)$id : null;
}

/** Filtros de la bitácora: [where, params, desde, hasta]. */
function filtros_bitacora(): array
{
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-30 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
    $w = ['b.creado >= ?', 'b.creado < ? + INTERVAL 1 DAY'];
    $par = [$desde . ' 00:00:00', $hasta];
    $tipo = (string)($_GET['tipo'] ?? '');
    if (isset(TIPOS_BITACORA[$tipo])) { $w[] = 'b.tipo = ?'; $par[] = $tipo; }
    $uid = entero($_GET['usuario'] ?? 0);
    if ($uid) { $w[] = 'b.usuario_id = ?'; $par[] = $uid; }
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    if ($q !== '') {
        $w[] = '(u.nombre LIKE ? OR b.detalle LIKE ?)';
        array_push($par, "%$q%", "%$q%");
    }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pagina_seguridad(string $metodo): void
{
    exigir('seguridad');
    $quien = usuario();
    $pestana = in_array($_GET['pestana'] ?? '', ['bitacora', 'usuarios'], true) ? $_GET['pestana'] : 'sesiones';

    if ($metodo === 'POST') {
        $sid = (string)($_POST['sesion'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $sid)) {
            flash('Sesión no válida.', 'error');
        } elseif ($sid === sesion_actual_id()) {
            flash('Esta es tu propia pantalla; para salir usa "Salir".', 'error');
        } else {
            $s = fila('SELECT s.agente, s.ip, u.id AS uid, u.nombre FROM sesiones s JOIN usuarios u ON u.id = s.usuario_id WHERE s.id = ?', [$sid]);
            if ($s && cerrar_sesion_registrada($sid, (int)$quien['id'])) {
                bitacora('sesion_cerrada_remota', $quien['nombre'] . " cerró la sesión de {$s['nombre']} (" . describir_agente($s['agente']) . ", IP {$s['ip']})", 'usuario', (int)$s['uid']);
                flash("Se cerró la sesión de {$s['nombre']}. Esa pantalla regresará a la entrada en unos segundos.");
            } else {
                flash('Esa sesión ya estaba cerrada.', 'error');
            }
        }
        redirigir('?p=seguridad');
    }

    if ($pestana === 'sesiones') {
        $sesiones = filas('SELECT s.id, s.ip, s.agente, s.creada, s.ultimo_uso, u.nombre, u.email, u.rol
                           FROM sesiones s JOIN usuarios u ON u.id = s.usuario_id
                           WHERE ' . sql_sesion_viva() . ' ORDER BY s.ultimo_uso DESC');
        vista('seguridad', ['titulo' => 'Seguridad', 'pestana' => $pestana, 'sesiones' => $sesiones, 'actual' => sesion_actual_id()]);
        return;
    }

    if ($pestana === 'usuarios') {
        $desde = fecha_get('desde', date('Y-m-01'));
        $hasta = fecha_get('hasta', date('Y-m-d'));
        if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
        // Viñeta del principal: lo nuevo de cada quien desde su última revisión; al verlo queda como visto.
        $nuevas = nuevas_por_usuario();
        marcar_actividad_vista();
        vista('seguridad', ['titulo' => 'Seguridad', 'pestana' => $pestana, 'desde' => $desde, 'hasta' => $hasta,
                            'actividad' => actividad_por_usuario($desde, $hasta), 'nuevas' => $nuevas]);
        return;
    }

    marcar_actividad_vista();
    [$w, $par, $desde, $hasta] = filtros_bitacora();
    $base = "FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id WHERE $w";
    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga("bitacora-$desde-a-$hasta.csv", ['Fecha y hora', 'Tipo', 'Quién', 'IP', 'Detalle']);
        $st = q("SELECT b.creado, b.tipo, u.nombre, b.ip, b.detalle $base ORDER BY b.id DESC", $par);
        while ($r = $st->fetch()) {
            fputcsv($out, array_map('celda_csv', [$r['creado'], TIPOS_BITACORA[$r['tipo']] ?? $r['tipo'], $r['nombre'] ?? '', $r['ip'] ?? '', $r['detalle']]));
        }
        exit;
    }
    $pg = paginar("SELECT COUNT(*) $base", "SELECT b.id, b.creado, b.tipo, b.ip, b.detalle, b.entidad, b.entidad_id, b.usuario_id, u.nombre $base ORDER BY b.id DESC", $par, 50);
    $filtros = [
        ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => $desde],
        ['nombre' => 'hasta', 'etiqueta' => 'Hasta', 'tipo' => 'fecha', 'valor' => $hasta],
        ['nombre' => 'usuario', 'etiqueta' => 'Usuario', 'opciones' => opciones_usuarios()],
        ['nombre' => 'tipo', 'etiqueta' => 'Tipo de registro', 'opciones' => TIPOS_BITACORA],
    ];
    vista('seguridad', ['titulo' => 'Seguridad', 'pestana' => $pestana, 'pg' => $pg, 'filtros' => $filtros]);
}

/* ---------- Configuración, ruta ?p=configuracion ---------- */

function pagina_configuracion(string $metodo): void
{
    exigir('configuracion');
    $quien = usuario();
    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        try {
            switch ($accion) {
                case 'empresa':
                    $cambios = [];
                    foreach (['empresa_nombre' => 'nombre de la empresa', 'sistema_nombre' => 'nombre del sistema'] as $clave => $txt) {
                        $nuevo = mb_substr(trim((string)($_POST[$clave] ?? '')), 0, 60);
                        if ($nuevo === '') throw new RuntimeException('Escribe el ' . $txt . '.');
                        $antes = (string)ajuste_app($clave, '');
                        if ($nuevo !== $antes) {
                            guardar_ajuste($clave, $nuevo);
                            $cambios[] = $txt . ' ' . antes_despues($antes, $nuevo);
                        }
                    }
                    if ($cambios) bitacora('configuracion', $quien['nombre'] . ' cambió ' . implode('; ', $cambios), 'configuracion');
                    flash($cambios ? 'Datos de la empresa guardados.' : 'No cambiaste nada.');
                    break;

                case 'logo':
                    guardar_logo($_FILES['logo'] ?? []);
                    bitacora('configuracion', $quien['nombre'] . ' cambió el logo', 'configuracion');
                    flash('Logo cambiado.');
                    break;

                case 'logo_original':
                    quitar_logo();
                    bitacora('configuracion', $quien['nombre'] . ' regresó al logo original', 'configuracion');
                    flash('Se usa otra vez el logo original.');
                    break;

                case 'apariencia':
                case 'apariencia_original':
                    $nuevos = [];
                    foreach (COLORES_ORIGINALES as $clave => $original) {
                        $c = $accion === 'apariencia_original' ? $original : strtolower(trim((string)($_POST[$clave] ?? '')));
                        if (!color_valido($c)) throw new RuntimeException('Escribe los colores como #RRGGBB, por ejemplo #d9480f.');
                        $nuevos[$clave] = $c;
                    }
                    if (contraste($nuevos['color_texto_principal'], $nuevos['color_principal']) < 4.5) {
                        throw new RuntimeException('El texto de los botones no se leería bien sobre ese color (contraste menor a 4.5:1). Elige otro.');
                    }
                    if (contraste('#1f2328', $nuevos['color_fondo']) < 4.5) {
                        throw new RuntimeException('Con ese color de fondo el texto no se leería bien. Elige uno más claro.');
                    }
                    $cambios = [];
                    $nombres = ['color_principal' => 'color de botones', 'color_texto_principal' => 'color del texto de los botones', 'color_fondo' => 'color de fondo'];
                    foreach ($nuevos as $clave => $c) {
                        $antes = color_empresa($clave);
                        if ($c !== $antes) $cambios[] = $nombres[$clave] . ' ' . antes_despues($antes, $c);
                        // Guardar vacío = usar el original (si el diseño cambia, se sigue usando su valor).
                        guardar_ajuste($clave, $c === COLORES_ORIGINALES[$clave] ? '' : $c);
                    }
                    if ($cambios) bitacora('configuracion', $quien['nombre'] . ' cambió ' . implode('; ', $cambios), 'configuracion');
                    flash($cambios ? ($accion === 'apariencia_original' ? 'Se restablecieron los colores originales.' : 'Apariencia guardada.') : 'No cambiaste nada.');
                    break;

                case 'sesiones':
                    $inact = entero($_POST['sesion_inactividad_min'] ?? 0);
                    $max = entero($_POST['sesion_max_horas'] ?? -1, -1);
                    if ($inact < 5 || $inact > 1440) throw new RuntimeException('La inactividad debe ser de 5 a 1,440 minutos (24 horas).');
                    if ($max < 0 || $max > 72) throw new RuntimeException('El máximo debe ser de 0 a 72 horas (0 = sin máximo).');
                    if ($max && $inact > $max * 60) throw new RuntimeException('La inactividad no puede ser mayor que el máximo de horas.');
                    $cambios = [];
                    if ($inact !== sesion_inactividad_min()) $cambios[] = 'inactividad de la sesión ' . antes_despues(sesion_inactividad_min() . ' min', "$inact min");
                    if ($max !== sesion_max_horas()) $cambios[] = 'máximo de la sesión ' . antes_despues(sesion_max_horas() ? sesion_max_horas() . ' h' : 'sin máximo', $max ? "$max h" : 'sin máximo');
                    guardar_ajuste('sesion_inactividad_min', (string)$inact);
                    guardar_ajuste('sesion_max_horas', (string)$max);
                    if ($cambios) bitacora('configuracion', $quien['nombre'] . ' cambió ' . implode('; ', $cambios), 'configuracion');
                    flash($cambios ? 'Duración de las sesiones guardada.' : 'No cambiaste nada.');
                    break;

                case 'ml_velocidad':
                    $n = entero($_POST['ml_llamadas_por_segundo'] ?? 0);
                    if ($n < 1 || $n > 20) throw new RuntimeException('Las llamadas por segundo deben ser de 1 a 20.');
                    $antes = ml_llamadas_por_segundo();
                    guardar_ajuste('ml_llamadas_por_segundo', (string)$n);
                    if ($n !== $antes) bitacora('configuracion', $quien['nombre'] . ' cambió las llamadas por segundo a Mercado Libre ' . antes_despues((string)$antes, (string)$n), 'configuracion');
                    flash($n !== $antes ? 'Velocidad de Mercado Libre guardada.' : 'No cambiaste nada.');
                    break;

                case 'full':
                    $reab = entero($_POST['dias_reabasto_full'] ?? 0);
                    $obj = entero($_POST['dias_objetivo_full'] ?? 0);
                    if ($reab < 1 || $reab > 60) throw new RuntimeException('Los días que tarda un envío deben ser de 1 a 60.');
                    if ($obj < $reab || $obj > 180) throw new RuntimeException('Los días a cubrir deben ser de ' . $reab . ' a 180 (no menos que lo que tarda un envío).');
                    $ant_reab = (int)ajuste_app('dias_reabasto_full', 10);
                    $ant_obj = (int)ajuste_app('dias_objetivo_full', 30);
                    $cambios = [];
                    if ($reab !== $ant_reab) $cambios[] = 'días que tarda un envío a Full ' . antes_despues((string)$ant_reab, (string)$reab);
                    if ($obj !== $ant_obj) $cambios[] = 'días a cubrir en Full ' . antes_despues((string)$ant_obj, (string)$obj);
                    guardar_ajuste('dias_reabasto_full', (string)$reab);
                    guardar_ajuste('dias_objetivo_full', (string)$obj);
                    if ($cambios) bitacora('configuracion', $quien['nombre'] . ' cambió ' . implode('; ', $cambios), 'configuracion');
                    flash($cambios ? 'Ajustes de Full guardados.' : 'No cambiaste nada.');
                    break;

                case 'nota':
                    // Datos que se imprimen en la nota de venta (ya vienen en mayúsculas: CAMPOS_MAYUSCULAS).
                    $cambios = [];
                    foreach (['empresa_direccion' => ['dirección', 255], 'empresa_telefono' => ['teléfono', 40],
                              'empresa_rfc' => ['RFC', 13], 'nota_leyenda' => ['leyenda de la nota', 255]] as $clave => [$txt, $largo]) {
                        $nuevo = trim(preg_replace('/[ \t]+/u', ' ', (string)($_POST[$clave] ?? '')));
                        if (mb_strlen($nuevo) > $largo) throw new RuntimeException(ucfirst($txt) . ": máximo $largo caracteres.");
                        $antes = (string)ajuste_app($clave, '');
                        if ($nuevo !== $antes) {
                            guardar_ajuste($clave, $nuevo);
                            $cambios[] = $txt . ' ' . antes_despues($antes, $nuevo);
                        }
                    }
                    if ($cambios) bitacora('configuracion', $quien['nombre'] . ' cambió ' . implode('; ', $cambios), 'configuracion');
                    flash($cambios ? 'Datos de la nota de venta guardados.' : 'No cambiaste nada.');
                    break;

                default:
                    throw new RuntimeException('Acción no válida.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=configuracion');
    }
    $colores = [];
    foreach (COLORES_ORIGINALES as $clave => $_) $colores[$clave] = color_empresa($clave);
    vista('configuracion', [
        'titulo' => 'Configuración',
        'empresa' => empresa_nombre(),
        'sistema' => sistema_nombre(),
        'logo_actual' => logo_empresa(),
        'colores' => $colores,
        'inactividad' => sesion_inactividad_min(),
        'max_horas' => sesion_max_horas(),
        'reabasto_full' => (int)ajuste_app('dias_reabasto_full', 10),
        'objetivo_full' => (int)ajuste_app('dias_objetivo_full', 30),
        'ml_por_segundo' => ml_llamadas_por_segundo(),
        'datos_nota' => datos_empresa_nota(),
    ]);
}
