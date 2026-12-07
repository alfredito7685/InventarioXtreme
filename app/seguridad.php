<?php
declare(strict_types=1);

/**
 * Seguridad (5.11): bitácora, sesiones registradas y lectura del navegador.
 *
 * Cómo funciona una sesión:
 *   - Al entrar, abrir_sesion_registrada() guarda en $_SESSION un token aleatorio y en `sesiones`
 *     solo su hash SHA-256 (con la base sola no se puede suplantar a nadie).
 *   - En cada petición, validar_sesion_registrada() revisa que el renglón exista, que no esté cerrado
 *     y que no haya pasado la inactividad ni el máximo de horas. Si algo falla, la sesión de PHP se vacía.
 *   - ultimo_uso se actualiza como máximo una vez por minuto, y nunca por el fetch de contadores
 *     (si no, una pestaña abierta nunca se cerraría por inactividad).
 */

/** Tipos de registro de la bitácora, con su nombre visible (filtro de Seguridad). */
const TIPOS_BITACORA = [
    'acceso' => 'Entrada',
    'acceso_fallido' => 'Entrada fallida',
    'salida' => 'Salida',
    'sesion_expirada' => 'Sesión expirada',
    'sesion_cerrada_remota' => 'Sesión cerrada desde Seguridad',
    'usuario_alta' => 'Cuenta nueva',
    'usuario_cambio' => 'Cambio de cuenta',
    'producto_alta' => 'Producto nuevo',
    'producto_cambio' => 'Cambio de producto',
    'venta_alta' => 'Venta nueva',
    'nota_pago' => 'Pago de nota',
    'venta_cambio' => 'Cambio de venta',
    'venta_surtida' => 'Pedido surtido',
    'venta_forzada' => 'Surtido con faltantes',
    'venta_estado' => 'Pedido empacado o entregado',
    'venta_cancelada' => 'Venta cancelada',
    'correccion' => 'Corrección de existencia',
    'configuracion' => 'Configuración',
    'listas' => 'Listas',
    'compra' => 'Orden de compra',
    'conteo' => 'Conteo físico',
    'full' => 'Envío a Full',
    'publicacion' => 'Liga de publicación',
    'integracion' => 'Integraciones',
];

/**
 * Registra un evento en la bitácora (solo INSERT). Nunca guarda contraseñas ni secretos.
 * $detalle es texto legible: "Victoria cambió el mínimo de Audífonos de 5 a 10".
 */
function bitacora(string $tipo, string $detalle, ?string $entidad = null, ?int $entidad_id = null, ?int $usuario_id = null): void
{
    q('INSERT INTO bitacora (tipo, usuario_id, ip, entidad, entidad_id, detalle) VALUES (?,?,?,?,?,?)', [
        mb_substr($tipo, 0, 40),
        $usuario_id ?? (usuario()['id'] ?? null),
        PHP_SAPI === 'cli' ? null : ip_cliente(),
        $entidad !== null ? mb_substr($entidad, 0, 30) : null,
        $entidad_id,
        mb_substr($detalle, 0, 500),
    ]);
}

/** "de X a Y" para el detalle de la bitácora; vacío se muestra como "(vacío)". */
function antes_despues($antes, $despues): string
{
    $f = fn($v) => ($v === null || $v === '') ? '(vacío)' : '"' . $v . '"';
    return 'de ' . $f($antes) . ' a ' . $f($despues);
}

/* ---------- Duración de la sesión ---------- */

/** Minutos sin usar la pantalla antes de cerrar la sesión (mínimo 5). */
function sesion_inactividad_min(): int
{
    return max(5, (int)ajuste_app('sesion_inactividad_min', '720'));
}

/** Horas máximas desde que se entró, aunque se esté usando. 0 = sin máximo. */
function sesion_max_horas(): int
{
    return max(0, (int)ajuste_app('sesion_max_horas', '0'));
}

/** Texto de la regla para la pantalla Seguridad. */
function texto_duracion_sesion(): string
{
    $min = sesion_inactividad_min();
    $inact = $min % 60 === 0 ? ($min / 60) . ($min === 60 ? ' hora' : ' horas') : "$min minutos";
    $max = sesion_max_horas();
    $txt = "Cada sesión se cierra sola tras $inact sin usar la pantalla";
    $txt .= $max ? ", y a las $max " . ($max === 1 ? 'hora' : 'horas') . ' de haber entrado aunque se esté usando.' : '.';
    return $txt . ' Al cerrar una sesión desde aquí, esa pantalla regresa a la entrada en unos segundos.';
}

/* ---------- Sesiones registradas ---------- */

function hash_token_sesion(string $token): string
{
    return hash('sha256', $token);
}

/** Hash de la sesión actual, o null si no hay. */
function sesion_actual_id(): ?string
{
    $t = $_SESSION['tok'] ?? null;
    return is_string($t) && $t !== '' ? hash_token_sesion($t) : null;
}

/** Al entrar: regenera el ID de PHP, crea el token y el renglón en `sesiones`. */
function abrir_sesion_registrada(int $usuario_id): void
{
    session_regenerate_id(true);
    $token = bin2hex(random_bytes(32));
    unset($_SESSION['csrf']); // token CSRF nuevo después de entrar
    $_SESSION['uid'] = $usuario_id;
    $_SESSION['tok'] = $token;
    q('INSERT INTO sesiones (id, usuario_id, ip, agente, creada, ultimo_uso) VALUES (?,?,?,?,NOW(),NOW())', [
        hash_token_sesion($token), $usuario_id, ip_cliente(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ]);
    q('UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', [$usuario_id]);
}

/** Vacía la sesión de PHP sin destruir la cookie (para poder mostrar el aviso en la entrada). */
function vaciar_sesion_php(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

/**
 * Revisa la sesión registrada en cada petición. $cuenta_como_uso = false para el fetch de contadores.
 * Si la sesión ya no vale, vacía la de PHP y deja un aviso para la pantalla de entrada.
 */
function validar_sesion_registrada(bool $cuenta_como_uso): void
{
    $uid = (int)($_SESSION['uid'] ?? 0);
    if (!$uid) return;
    $id = sesion_actual_id();
    $s = $id ? fila('SELECT usuario_id, cerrada, cerrada_por, TIMESTAMPDIFF(SECOND, ultimo_uso, NOW()) AS inactiva,
                            TIMESTAMPDIFF(SECOND, creada, NOW()) AS edad
                     FROM sesiones WHERE id = ?', [$id]) : null;

    if (!$s || (int)$s['usuario_id'] !== $uid) {
        // Sesión de antes de la etapa 7 o token desconocido: hay que volver a entrar.
        vaciar_sesion_php();
        flash('Vuelve a entrar, por favor.', 'error');
        return;
    }
    if ($s['cerrada'] !== null) {
        vaciar_sesion_php();
        flash($s['cerrada_por'] ? 'Un administrador cerró tu sesión. Vuelve a entrar.' : 'Tu sesión se cerró. Vuelve a entrar.', 'error');
        return;
    }
    $inact = sesion_inactividad_min() * 60;
    $max = sesion_max_horas() * 3600;
    $motivo = null;
    if ((int)$s['inactiva'] > $inact) $motivo = 'por ' . sesion_inactividad_min() . ' minutos sin uso';
    elseif ($max && (int)$s['edad'] > $max) $motivo = 'al llegar a ' . sesion_max_horas() . ' horas';
    if ($motivo) {
        q('UPDATE sesiones SET cerrada = NOW() WHERE id = ? AND cerrada IS NULL', [$id]);
        vaciar_sesion_php();
        bitacora('sesion_expirada', 'La sesión de ' . usuario_nombre($uid) . " se cerró sola $motivo", 'usuario', $uid, $uid);
        flash("Tu sesión se cerró $motivo. Vuelve a entrar.", 'error');
        return;
    }
    if ($cuenta_como_uso && (int)$s['inactiva'] >= 60) {
        q('UPDATE sesiones SET ultimo_uso = NOW() WHERE id = ?', [$id]);
    }
}

/** Cierra una sesión registrada. Regresa true si estaba abierta. */
function cerrar_sesion_registrada(string $id, ?int $cerrada_por = null): bool
{
    return q('UPDATE sesiones SET cerrada = NOW(), cerrada_por = ? WHERE id = ? AND cerrada IS NULL', [$cerrada_por, $id])->rowCount() > 0;
}

/** Cierra todas las sesiones abiertas de una cuenta (al desactivarla). Regresa cuántas cerró. */
function cerrar_sesiones_de_usuario(int $usuario_id, ?int $cerrada_por = null): int
{
    return q('UPDATE sesiones SET cerrada = NOW(), cerrada_por = ? WHERE usuario_id = ? AND cerrada IS NULL', [$cerrada_por, $usuario_id])->rowCount();
}

/** Condición SQL (alias s) de una sesión que sigue viva: no cerrada y dentro de los límites. */
function sql_sesion_viva(): string
{
    $sql = 's.cerrada IS NULL AND s.ultimo_uso > NOW() - INTERVAL ' . sesion_inactividad_min() . ' MINUTE';
    if (sesion_max_horas()) $sql .= ' AND s.creada > NOW() - INTERVAL ' . sesion_max_horas() . ' HOUR';
    return $sql;
}

/* ---------- Lectura del navegador ---------- */

/** "Safari en iPhone", "Chrome en Windows"… a partir del user agent. */
function describir_agente(string $agente): string
{
    $a = $agente;
    $nav = 'Navegador desconocido';
    foreach ([
        'Edg/' => 'Edge', 'EdgA/' => 'Edge', 'EdgiOS/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser/' => 'Samsung Internet',
        'CriOS/' => 'Chrome', 'FxiOS/' => 'Firefox', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome',
    ] as $marca => $nombre) {
        if (stripos($a, $marca) !== false) { $nav = $nombre; break; }
    }
    if ($nav === 'Navegador desconocido' && stripos($a, 'Safari/') !== false) $nav = 'Safari';

    $so = '';
    if (stripos($a, 'iPhone') !== false) $so = 'iPhone';
    elseif (stripos($a, 'iPad') !== false) $so = 'iPad';
    elseif (stripos($a, 'Android') !== false) $so = 'Android';
    elseif (stripos($a, 'Windows') !== false) $so = 'Windows';
    elseif (stripos($a, 'CrOS') !== false) $so = 'Chromebook';
    elseif (stripos($a, 'Macintosh') !== false || stripos($a, 'Mac OS X') !== false) $so = 'Mac';
    elseif (stripos($a, 'Linux') !== false) $so = 'Linux';
    return $so !== '' ? "$nav en $so" : $nav;
}

/** "hace un momento", "hace 5 min", "hace 2 h" o la fecha. */
function hace_tiempo(?string $fecha): string
{
    if (!$fecha) return '';
    $s = time() - strtotime($fecha);
    if ($s < 60) return 'hace un momento';
    if ($s < 3600) return 'hace ' . intdiv($s, 60) . ' min';
    if ($s < 86400) return 'hace ' . intdiv($s, 3600) . ' h';
    return fecha_corta($fecha);
}
