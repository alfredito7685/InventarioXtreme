<?php
declare(strict_types=1);

/* ---------- Navegación: 5 botones arriba + Ajustes + campanita ----------
   Cada pantalla (?p=…) pertenece a una sección. La sección muestra sus pestañas debajo del título.
   Pestaña: [página, texto, permisos (basta uno), parámetros extra de la URL]. */

const SECCIONES = [
    'inicio' => ['texto' => 'Inicio', 'paginas' => ['inicio', 'guia', 'cuenta'], 'pestanas' => []],
    'escanear' => ['texto' => 'Escanear', 'paginas' => ['escanear', 'entradas', 'devoluciones', 'danados', 'conteo'],
        'pestanas' => []], // Escanear usa su propia barra de botones grandes (_modos_escanear.php)
    'pedidos' => ['texto' => 'Pedidos',
        'paginas' => ['salidas', 'venta', 'venta_nueva', 'venta_editar', 'venta_validar', 'nota_venta', 'notas', 'nota_nueva', 'nota_editar', 'clientes',
                      'guias', 'posventa', 'evidencia', 'preguntas', 'factura_ml', 'evidencia_tg', 'evidencia_enlace'],
        'pestanas' => [
            ['salidas', 'Pedidos', ['ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar']],
            ['notas', 'Notas de venta', ['ventas_registrar']],
            ['posventa', 'Reclamos y devoluciones', ['posventa']],
            ['preguntas', 'Preguntas', ['preguntas']],
        ]],
    // Mercado Libre Full: otra área de la empresa, con su propia persona (rol "Full").
    'full' => ['texto' => 'Full', 'paginas' => ['full_sku', 'full'],
        'pestanas' => [
            ['full_sku', 'Por modelo (SKU)', ['full_planear', 'full_preparar']],
            ['full', 'Envíos y cobertura', ['full_planear', 'full_preparar']],
        ]],
    'productos' => ['texto' => 'Productos',
        'paginas' => ['inventario', 'producto', 'etiquetas', 'resurtir', 'sugeridos', 'compras'],
        'pestanas' => [
            ['inventario', 'Productos', ['ver']],
            ['resurtir', 'Por resurtir', ['resurtir']],
            ['compras', 'Órdenes de compra', ['compras']],
        ]],
    'reportes' => ['texto' => 'Reportes', 'paginas' => ['reportes', 'historial', 'cuentas_ml', 'conversion'],
        'pestanas' => [
            ['reportes', 'Reportes', ['dashboard']],
            ['cuentas_ml', 'Cuentas ML', ['dashboard']],
            ['conversion', 'Conversión', ['dashboard']],
            ['historial', 'Historial', ['historial']],
        ]],
    'ajustes' => ['texto' => 'Ajustes',
        'paginas' => ['ajustes', 'integraciones', 'telegram', 'listas', 'importar', 'usuarios', 'seguridad', 'configuracion', 'alertas', 'reglas'],
        'pestanas' => [
            ['ajustes', 'Todo', []],
            ['alertas', 'Alertas', ['alertas']],
            ['integraciones', 'Integraciones', ['integraciones', 'ligar_publicaciones']],
            ['listas', 'Listas', ['listas']],
            ['importar', 'Importar', ['importar']],
            ['usuarios', 'Cuentas', ['cuentas']],
            ['seguridad', 'Seguridad', ['seguridad']],
            ['configuracion', 'Configuración', ['configuracion']],
        ]],
];

/** Sección a la que pertenece una página. */
function seccion_de_pagina(string $p): string
{
    foreach (SECCIONES as $k => $s) if (in_array($p, $s['paginas'], true)) return $k;
    return 'inicio';
}

/** Pestañas de una sección que el usuario puede abrir: [[pagina, texto], …]. */
function pestanas_visibles(string $seccion): array
{
    $r = [];
    foreach (SECCIONES[$seccion]['pestanas'] ?? [] as [$p, $texto, $permisos]) {
        if ($p === 'ajustes' ? !opciones_ajustes() : ($permisos && !puede_alguno(...$permisos))) continue;
        $r[] = [$p, $texto];
    }
    return $r;
}

/**
 * Los botones grandes de arriba: [clave => [texto, url, contador]]. Solo los que el rol puede abrir.
 * Inicio siempre; Escanear con cualquier modo; Pedidos, Productos y Reportes con su primera pestaña visible.
 */
function botones_menu(): array
{
    $b = ['inicio' => ['Inicio', '?p=inicio', null]];
    if (modos_escanear()) $b['escanear'] = ['Escanear', '?p=' . modos_escanear()[0]['url'], null];
    foreach (['pedidos' => 'salidas', 'productos' => 'resurtir', 'full' => null, 'reportes' => null] as $sec => $contador) {
        $vis = pestanas_visibles($sec);
        if (!$vis) continue;
        $b[$sec] = [SECCIONES[$sec]['texto'], '?p=' . $vis[0][0], $contador];
    }
    return $b;
}

/** Opciones del hub de Ajustes que el usuario puede abrir: [pagina, texto, descripción]. */
function opciones_ajustes(): array
{
    $todas = [
        ['alertas', 'Alertas', 'Todas las alertas y las reglas que las disparan.', ['alertas']],
        ['integraciones', 'Integraciones', 'Mercado Libre, WooCommerce y llaves de la API.', ['integraciones', 'ligar_publicaciones']],
        ['telegram', 'Telegram', telegram_activo() ? 'Bot, webhook y fotos de evidencia de los pedidos.' : 'Sin configurar.', ['integraciones']],
        ['listas', 'Listas', 'Marcas, colores, canales, trabajadores, paqueterías…', ['listas']],
        ['importar', 'Importar', 'Subir productos desde un CSV o Google Sheets.', ['importar']],
        ['usuarios', 'Cuentas', 'Quién entra al sistema y con qué rol.', ['cuentas']],
        ['seguridad', 'Seguridad', 'Sesiones abiertas, actividad por usuario y bitácora.', ['seguridad']],
        ['configuracion', 'Configuración', 'Nombre, logo, colores y reglas del negocio.', ['configuracion']],
        ['cuenta', 'Mi cuenta', 'Tu contraseña y tu Telegram.', []],
    ];
    return array_values(array_filter($todas, fn($o) => !$o[3] || puede_alguno(...$o[3])));
}

/**
 * Botones grandes de Escanear (idea 2): cada uno con su subtítulo, en el orden del diseño.
 * url: la pantalla que hace ese movimiento (las de captura con formulario o el escáner rápido).
 */
function modos_escanear(): array
{
    $todos = [
        ['entrada', 'Entrada', 'llega mercancía', 'entradas', 'entrada'],
        ['salida', 'Salida', 'sale por venta', 'escanear&modo=salida', 'salida'],
        ['devolucion', 'Devolución', 'regresa un cliente', 'devoluciones', 'devolucion'],
        ['danado', 'Dañado', 'se aparta', 'danados', 'danado'],
        ['ajuste', 'Ajuste', 'corrige el stock', 'escanear&modo=ajuste', 'ajuste'],
        ['chequeo', 'Chequeo', 'solo verificar', 'escanear&modo=chequeo', 'chequeo'],
        ['conteo', 'Contar anaquel', 'conteo físico', 'conteo', 'conteo'],
    ];
    $out = [];
    foreach ($todos as [$k, $t, $sub, $url, $permiso]) {
        if (puede($permiso)) $out[] = ['clave' => $k, 'texto' => $t, 'sub' => $sub, 'url' => $url];
    }
    return $out;
}

/** Clave del botón de Escanear que corresponde a la pantalla actual. */
function modo_escanear_actual(): string
{
    $p = (string)($_GET['p'] ?? '');
    $mapa = ['entradas' => 'entrada', 'devoluciones' => 'devolucion', 'danados' => 'danado', 'conteo' => 'conteo'];
    if (isset($mapa[$p])) return $mapa[$p];
    $m = is_string($_GET['modo'] ?? null) ? $_GET['modo'] : '';
    return in_array($m, ['salida', 'ajuste', 'chequeo'], true) ? $m : 'salida';
}

/* ---------- Campanita: las últimas alertas, cada una con liga a donde se resuelve ---------- */

function alertas_campana(int $limite = 5): array
{
    $u = usuario();
    if (!$u || !puede('alertas')) return [];
    $where = "a.estado = 'abierta'";
    $par = [];
    if ($u['rol'] !== 'admin') { $where .= " AND FIND_IN_SET(?, REPLACE(r.roles, ' ', ''))"; $par[] = $u['rol']; }
    $rows = filas("SELECT a.id, a.mensaje, a.creada, r.tipo, p.id pid, p.nombre, p.stock
                     FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
                    WHERE $where ORDER BY a.creada DESC LIMIT " . max(1, min(20, $limite)), $par);
    foreach ($rows as &$x) $x += ligar_alerta($x);
    unset($x);
    return $rows;
}

/** A dónde lleva una alerta y de qué color se pinta: ['url', 'accion', 'tono']. */
function ligar_alerta(array $a): array
{
    $pid = (int)$a['pid'];
    switch ($a['tipo']) {
        case 'agotado':
        case 'stock_minimo':
        case 'stock_menor_a':
            return ['url' => '?p=resurtir&q=' . rawurlencode((string)$a['nombre']), 'accion' => 'Resurtir', 'tono' => (int)$a['stock'] <= 0 ? 'rojo' : 'aviso'];
        case 'baja_acelerada':
            return ['url' => '?p=resurtir&ver=sugeridos&q=' . rawurlencode((string)$a['nombre']), 'accion' => 'Revisar mínimo', 'tono' => 'aviso'];
        case 'full_cobertura_baja':
        case 'full_minimo':
            return ['url' => '?p=full&tab=cobertura', 'accion' => 'Planear envío', 'tono' => 'azul'];
        case 'ajuste_grande':
            return ['url' => '?p=conteo', 'accion' => 'Ver conteo', 'tono' => 'rojo'];
        default:
            return ['url' => '?p=producto&id=' . $pid, 'accion' => 'Ver producto', 'tono' => 'gris'];
    }
}

/* ---------- Viñeta de actividad para el administrador principal ----------
   Cuenta lo que hicieron los demás usuarios desde la última vez que lo revisó.
   Las entradas y salidas del sistema no cuentan (son ruido); la última vista vive en usuarios.actividad_vista_id (008). */

const TIPOS_SIN_VINETA = ['acceso', 'salida', 'sesion_expirada'];

function actividad_vista_id(int $uid): int
{
    try {
        return (int)valor('SELECT actividad_vista_id FROM usuarios WHERE id = ?', [$uid]);
    } catch (Throwable $ex) {
        return (int)ajuste_app('actividad_vista_' . $uid, 0); // antes de correr la migración 008
    }
}

/** Actividad nueva de los demás: ['total' => n, 'ultimas' => [...]]. Solo para el principal. */
function actividad_nueva(int $limite = 6): array
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return ['total' => 0, 'ultimas' => []];
    $desde = actividad_vista_id((int)$u['id']);
    $marcas = implode(',', array_fill(0, count(TIPOS_SIN_VINETA), '?'));
    $cond = "b.id > ? AND b.usuario_id IS NOT NULL AND b.usuario_id <> ? AND b.tipo NOT IN ($marcas)";
    $par = array_merge([$desde, (int)$u['id']], TIPOS_SIN_VINETA);
    $total = (int)valor("SELECT COUNT(*) FROM bitacora b WHERE $cond", $par);
    $ultimas = $total ? filas("SELECT b.id, b.creado, b.tipo, b.detalle, b.entidad, b.entidad_id, u.nombre
                                FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id
                               WHERE $cond ORDER BY b.id DESC LIMIT " . max(1, min(20, $limite)), $par) : [];
    return ['total' => $total, 'ultimas' => $ultimas];
}

/** [usuario_id => acciones nuevas] desde la última revisión del principal (vacío para los demás). */
function nuevas_por_usuario(): array
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return [];
    $marcas = implode(',', array_fill(0, count(TIPOS_SIN_VINETA), '?'));
    return array_map('intval', array_column(filas("SELECT usuario_id, COUNT(*) n FROM bitacora
        WHERE id > ? AND usuario_id IS NOT NULL AND usuario_id <> ? AND tipo NOT IN ($marcas) GROUP BY usuario_id",
        array_merge([actividad_vista_id((int)$u['id']), (int)$u['id']], TIPOS_SIN_VINETA)), 'n', 'usuario_id'));
}

/** Marca como vista toda la actividad hasta hoy (al abrir Seguridad → Por usuario o la bitácora). */
function marcar_actividad_vista(): void
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return;
    $max = (int)valor('SELECT COALESCE(MAX(id), 0) FROM bitacora');
    try {
        q('UPDATE usuarios SET actividad_vista_id = ? WHERE id = ?', [$max, (int)$u['id']]);
    } catch (Throwable $ex) {
        guardar_ajuste('actividad_vista_' . $u['id'], (string)$max);
    }
}

/**
 * Nombre corto arriba a la derecha (idea 1): el principal es "Admin"; los demás administradores
 * "Admin" + su nombre; los demás roles, su nombre de rol + nombre.
 */
function etiqueta_usuario(array $u): string
{
    $primer = explode(' ', trim((string)$u['nombre']))[0] ?? '';
    if (($u['rol'] ?? '') === 'admin') return es_admin_principal((int)$u['id']) ? 'Admin' : trim('Admin ' . $primer);
    return trim((NOMBRES_ROL[$u['rol']] ?? $u['rol']) . ' · ' . $primer);
}

/** Íconos de línea (SVG en la página, sin archivos extra). */
function icono(string $nombre): string
{
    $trazos = [
        'inicio' => '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
        'escanear' => '<path d="M4 7V5a1 1 0 0 1 1-1h2M17 4h2a1 1 0 0 1 1 1v2M20 17v2a1 1 0 0 1-1 1h-2M7 20H5a1 1 0 0 1-1-1v-2"/><path d="M8 8v8M11 8v8M14 8v8M17 8v8"/>',
        'full' => '<path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
        'pedidos' => '<path d="M4 7l8-4 8 4v10l-8 4-8-4z"/><path d="M4 7l8 4 8-4M12 11v10"/>',
        'productos' => '<rect x="4" y="4" width="7" height="7" rx="1"/><rect x="13" y="4" width="7" height="7" rx="1"/><rect x="4" y="13" width="7" height="7" rx="1"/><rect x="13" y="13" width="7" height="7" rx="1"/>',
        'reportes' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'campana' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
        'ajustes' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'actividad' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M17 11l2 2 4-4"/>',
    ];
    return '<svg class="icono" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($trazos[$nombre] ?? '') . '</svg>';
}
