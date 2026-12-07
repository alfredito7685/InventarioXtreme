<?php
declare(strict_types=1);

/* ---------- API interna para otros sistemas (7.9) ----------
   Entrada: api.php/<ruta>  (o api.php?ruta=<ruta> si el hosting no pasa PATH_INFO).
   Llave en "Authorization: Bearer ixk_…", NUNCA en la URL. Se guarda solo su SHA-256.
   La API no tiene reglas propias: llama a las mismas funciones que las pantallas (registrar_venta,
   registrar_movimientos, confirmar_salida_venta…), así que respeta permisos, transacciones y bitácora.
   Errores: {"error":{"codigo":"…","mensaje":"…"}} con 400, 401, 403, 404, 409, 422 o 429.
   Límite: 60 peticiones por minuto por llave. */

const API_LIMITE_MINUTO = 60;
const API_PREFIJO_LLAVE = 'ixk_';

/** Permisos que se le dan a una llave → permisos de la app que implica. */
const PERMISOS_API = [
    'consultar'       => ['Consultar productos, existencias, historial y panel', ['ver', 'historial', 'dashboard', 'resurtir']],
    'productos'       => ['Dar de alta y editar productos y sus códigos', ['ver', 'editar_producto']],
    'costos'          => ['Ver y cambiar costo y precio', ['costos']],
    'movimientos'     => ['Registrar entradas, devoluciones y dañados', ['ver', 'entrada', 'devolucion', 'danado']],
    'correcciones'    => ['Registrar correcciones (conteo)', ['ver', 'ajuste']],
    'ventas'          => ['Registrar y editar ventas pendientes', ['ver', 'ventas_registrar']],
    'ventas_proceso'  => ['Escanear, surtir, empacar y despachar ventas', ['ver', 'ventas_validar', 'ventas_empacar_despachar']],
    'ventas_cancelar' => ['Cancelar ventas', ['ver', 'ventas_cancelar']],
    'estado'          => ['Ver bitácora y estado de las integraciones', ['seguridad', 'integraciones']],
];

final class ErrorApi extends RuntimeException
{
    public function __construct(public int $http, public string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

/* ---------- Llaves ---------- */

/** Crea una llave. Regresa la llave completa: es la única vez que se puede ver. */
function crear_llave_api(string $nombre, array $permisos, array $usuario): string
{
    $nombre = mb_substr(trim(preg_replace('/\s+/u', ' ', $nombre)), 0, 60);
    if ($nombre === '') throw new RuntimeException('Escribe para qué sistema es la llave.');
    $permisos = array_values(array_intersect(array_keys(PERMISOS_API), array_map('strval', $permisos)));
    if (!$permisos) throw new RuntimeException('Elige al menos un permiso.');
    $llave = API_PREFIJO_LLAVE . bin2hex(random_bytes(24));
    try {
        q('INSERT INTO llaves_api (nombre, prefijo, hash, permisos, creada_por) VALUES (?,?,?,?,?)',
            [$nombre, substr($llave, 0, 8), hash('sha256', $llave), implode(',', $permisos), $usuario['id']]);
    } catch (PDOException $ex) {
        if (es_duplicado($ex)) throw new RuntimeException('Ya hay una llave con ese nombre.');
        throw $ex;
    }
    $id = (int)db()->lastInsertId();
    bitacora('integracion', $usuario['nombre'] . " creó la llave de API \"$nombre\" (" . implode(', ', $permisos) . ')', 'llave_api', $id);
    return $llave;
}

function revocar_llave_api(int $id, array $usuario): void
{
    $l = fila('SELECT * FROM llaves_api WHERE id = ?', [$id]);
    if (!$l) throw new RuntimeException('Esa llave no existe.');
    if (!$l['activa']) return;
    q('UPDATE llaves_api SET activa = 0, revocada = NOW(), revocada_por = ? WHERE id = ?', [$usuario['id'], $id]);
    bitacora('integracion', $usuario['nombre'] . ' revocó la llave de API "' . $l['nombre'] . '"', 'llave_api', $id);
}

/** Llave del encabezado Authorization (algunos Apache lo pasan como REDIRECT_HTTP_AUTHORIZATION). */
function api_llave_de_peticion(): ?string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = (string)$v;
    }
    return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : null;
}

/** Valida la llave, cuenta la petición y deja listo el "usuario" de la API. Regresa la llave (fila). */
function api_autenticar(): array
{
    foreach (['llave', 'key', 'token', 'api_key', 'access_token'] as $k) {
        if (isset($_GET[$k])) throw new ErrorApi(400, 'llave_en_url', 'La llave va en el encabezado Authorization: Bearer, nunca en la URL. Revócala y crea otra: pudo quedar en algún registro.');
    }
    $llave = api_llave_de_peticion();
    if ($llave === null || !str_starts_with($llave, API_PREFIJO_LLAVE)) throw new ErrorApi(401, 'sin_llave', 'Falta la llave (Authorization: Bearer …).');
    $l = fila('SELECT * FROM llaves_api WHERE hash = ? AND activa = 1', [hash('sha256', $llave)]);
    if (!$l) throw new ErrorApi(401, 'llave_invalida', 'La llave no existe o fue revocada.');

    // Límite por minuto (contador en la base: funciona aunque haya varios procesos).
    $minuto = date('Y-m-d H:i:00');
    q('INSERT INTO api_uso (llave_id, minuto, peticiones) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE peticiones = peticiones + 1', [(int)$l['id'], $minuto]);
    $n = (int)valor('SELECT peticiones FROM api_uso WHERE llave_id = ? AND minuto = ?', [(int)$l['id'], $minuto]);
    if ($n > API_LIMITE_MINUTO) {
        header('Retry-After: ' . (60 - (int)date('s')));
        throw new ErrorApi(429, 'limite', 'Rebasaste ' . API_LIMITE_MINUTO . ' peticiones por minuto. Espera y vuelve a intentar.');
    }
    if (!$l['ultimo_uso'] || strtotime((string)$l['ultimo_uso']) < time() - 60) {
        q('UPDATE llaves_api SET ultimo_uso = NOW(), ultima_ip = ? WHERE id = ?', [ip_cliente(), (int)$l['id']]);
    }

    $permisos = [];
    foreach (explode(',', (string)$l['permisos']) as $p) foreach (PERMISOS_API[$p][1] ?? [] as $x) $permisos[$x] = true;
    $sys = usuario_integraciones();
    $GLOBALS['__usuario_api'] = [
        'id' => $sys['id'], 'nombre' => 'API "' . $l['nombre'] . '"', 'usuario' => USUARIO_INTEGRACIONES, 'email' => null,
        // cancelar_venta() exige rol admin: solo las llaves con ese permiso actúan como admin.
        'rol' => isset($permisos['ventas_cancelar']) ? 'admin' : 'api',
        'permisos' => array_keys($permisos),
    ];
    return $l;
}

function api_exigir(string $permiso): void
{
    if (!puede($permiso)) throw new ErrorApi(403, 'sin_permiso', "Esta llave no tiene permiso para esto ($permiso).");
}

/* ---------- Respuesta ---------- */

function api_responder(int $http, array $datos): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function api_error(int $http, string $codigo, string $mensaje): void
{
    api_responder($http, ['error' => ['codigo' => $codigo, 'mensaje' => $mensaje]]);
}

/** Cuerpo JSON (POST/PATCH). */
function api_cuerpo(): array
{
    if (PHP_SAPI === 'cli' && isset($GLOBALS['__api_cuerpo'])) return normalizar_mayusculas($GLOBALS['__api_cuerpo']);   // pruebas
    $crudo = (string)file_get_contents('php://input', false, null, 0, 1048576);
    if (trim($crudo) === '') return [];
    $d = json_decode($crudo, true);
    if (!is_array($d)) throw new ErrorApi(400, 'json_invalido', 'El cuerpo debe ser un objeto JSON.');
    return normalizar_mayusculas($d);   // el texto libre se guarda en mayúsculas, igual que en las pantallas
}

function api_pagina(): array
{
    $por = max(1, min(100, entero($_GET['por_pagina'] ?? 50, 50)));
    $pag = max(1, entero($_GET['pagina'] ?? 1, 1));
    return [$por, ($pag - 1) * $por, $pag];
}

/* ---------- Router ---------- */

function api_atender(): void
{
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $ruta = trim((string)($_SERVER['PATH_INFO'] ?? ($_GET['ruta'] ?? '')), '/');
    $partes = $ruta === '' ? [] : explode('/', $ruta);
    try {
        $llave = api_autenticar();
        $res = api_ruta($metodo, $partes);
        if ($metodo !== 'GET') {
            bitacora('integracion', 'API "' . $llave['nombre'] . "\": $metodo /$ruta" . (isset($res[2]) ? ' · ' . $res[2] : ''), 'llave_api', (int)$llave['id']);
        }
        api_responder($res[0], $res[1]);
    } catch (Throwable $ex) {
        [$http, $codigo, $msg] = api_error_de($ex);
        api_error($http, $codigo, $msg);
    }
}

/**
 * Traduce una excepción a [http, código, mensaje]. Las reglas del negocio lanzan RuntimeException con
 * un texto para la persona: duplicados → 409, estado que no permite la acción → 409, lo demás → 422.
 */
function api_error_de(Throwable $ex): array
{
    if (db()->inTransaction()) db()->rollBack();
    if ($ex instanceof ErrorApi) return [$ex->http, $ex->codigo, $ex->getMessage()];
    if ($ex instanceof InvalidArgumentException) return [422, 'regla', $ex->getMessage()];
    if ($ex instanceof RuntimeException && !$ex instanceof PDOException) {
        $msg = $ex->getMessage();
        if (str_contains($msg, 'ya está registrada') || str_contains($msg, 'ya lo usa') || str_contains($msg, 'Ya hay')) return [409, 'duplicado', $msg];
        if (preg_match('/ya no (está|se)|no se puede/i', $msg)) return [409, 'estado_invalido', $msg];
        return [422, 'regla', $msg];
    }
    error_log('API: ' . $ex->getMessage());
    return [500, 'error_interno', 'Error interno. Quedó en el registro del servidor.'];
}

/** Regresa [http, datos, resumen para la bitácora]. */
function api_ruta(string $m, array $p): array
{
    $n = count($p);
    $id = $n >= 2 && ctype_digit($p[1]) ? (int)$p[1] : null;
    $r = $p[0] ?? '';

    if ($r === 'productos') {
        if ($n === 1 && $m === 'GET') return api_productos_lista();
        if ($n === 1 && $m === 'POST') return api_producto_alta(api_cuerpo());
        if ($n === 2 && $p[1] === 'buscar' && $m === 'GET') return api_productos_buscar();
        if ($n === 2 && $p[1] === 'por-resurtir' && $m === 'GET') return api_por_resurtir();
        if ($id && $n === 2 && $m === 'GET') { api_exigir('ver'); return [200, ['producto' => api_producto_json(api_producto_o_404($id), true)]]; }
        if ($id && $n === 2 && $m === 'PATCH') return api_producto_editar($id, api_cuerpo());
        if ($id && $n === 3 && $p[2] === 'movimientos' && $m === 'GET') { api_exigir('historial'); api_producto_o_404($id); return api_movimientos_lista($id); }
        if ($id && $n === 3 && $p[2] === 'disponible' && $m === 'GET') return api_disponible($id);
        if ($id && $n === 3 && $p[2] === 'codigos' && $m === 'POST') return api_codigo_agregar($id, api_cuerpo());
    }
    if ($r === 'movimientos' && $n === 1) {
        if ($m === 'GET') { api_exigir('historial'); return api_movimientos_lista(entero($_GET['producto_id'] ?? 0) ?: null); }
        if ($m === 'POST') return api_movimientos_registrar(api_cuerpo());
    }
    if ($r === 'ventas') {
        if ($n === 1 && $m === 'GET') return api_ventas_lista();
        if ($n === 1 && $m === 'POST') return api_venta_registrar(api_cuerpo());
        if ($id && $n === 2 && $m === 'GET') { api_exigir('ver'); return [200, ['venta' => api_venta_json($id)]]; }
        if ($id && $n === 2 && $m === 'PATCH') return api_venta_editar($id, api_cuerpo());
        if ($id && $n === 3 && $m === 'POST') return api_venta_accion($id, $p[2], api_cuerpo());
    }
    if ($r === 'panel' && $n === 1 && $m === 'GET') return api_panel();
    if ($r === 'bitacora' && $n === 1 && $m === 'GET') return api_bitacora();
    if ($r === 'integraciones' && ($p[1] ?? '') === 'estado' && $n === 2 && $m === 'GET') return api_estado_integraciones();
    throw new ErrorApi(404, 'no_existe', 'Esa ruta no existe.');
}

/* ---------- Productos ---------- */

function api_producto_o_404(int $id): array
{
    $p = producto($id);
    if (!$p) throw new ErrorApi(404, 'no_existe', 'Ese producto no existe.');
    return $p;
}

function api_producto_json(array $p, bool $detalle = false): array
{
    $x = [
        'id' => (int)$p['id'], 'sku' => $p['sku'], 'nombre' => $p['nombre'],
        'existencia' => (int)$p['stock'], 'apartado' => (int)$p['reservado'], 'disponible' => disponible_producto($p),
        'minimo' => $p['stock_min'] !== null ? (int)$p['stock_min'] : null, 'es_kit' => (bool)$p['es_kit'], 'activo' => (bool)$p['activo'],
        'marca' => nombre_catalogo($p['marca_id'] ? (int)$p['marca_id'] : null),
        'submarca' => nombre_catalogo(!empty($p['submarca_id']) ? (int)$p['submarca_id'] : null), 'color' => nombre_catalogo($p['color_id'] ? (int)$p['color_id'] : null),
        'tipo' => nombre_catalogo($p['tipo_id'] ? (int)$p['tipo_id'] : null), 'ubicacion' => nombre_ubicacion($p['ubicacion_id'] ? (int)$p['ubicacion_id'] : null),
    ];
    if (puede('costos')) $x += ['costo' => $p['costo'] !== null ? (float)$p['costo'] : null, 'precio' => $p['precio'] !== null ? (float)$p['precio'] : null];
    if ($detalle) {
        $x['codigos'] = array_map(fn($c) => ['codigo' => $c['codigo'], 'tipo' => $c['tipo'], 'compartido' => (bool)($c['compartido'] ?? false)], codigos_de((int)$p['id']));
        if ($p['es_kit']) $x['piezas'] = array_map(fn($k) => ['producto_id' => (int)$k['pieza_id'], 'cantidad' => (int)$k['cantidad']], piezas_kit((int)$p['id']));
    }
    return $x;
}

function api_productos_lista(): array
{
    api_exigir('ver');
    [$por, $desde, $pag] = api_pagina();
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') return [200, ['productos' => array_map('api_producto_json', buscar_productos($q, $por))]];
    $cond = []; $par = [];
    if (isset($_GET['activo'])) $cond[] = 'activo = ' . (($_GET['activo'] === '0') ? 0 : 1);
    // ?marca= y ?submarca= aceptan el id o el nombre (la submarca por nombre: la de cualquier marca).
    foreach (['marca' => 'marca_id', 'submarca' => 'submarca_id'] as $grupo => $col) {
        $v = trim((string)($_GET[$grupo] ?? ''));
        if ($v === '') continue;
        $ids = array_map('intval', array_column(filas('SELECT id FROM catalogo WHERE grupo = ? AND ' . (ctype_digit($v) ? 'id = ?' : 'valor = ?'), [$grupo, ctype_digit($v) ? (int)$v : mayus($v)]), 'id'));
        if (!$ids) throw new ErrorApi(404, $grupo . '_no_existe', 'No existe esa ' . $grupo . '.');
        $cond[] = "$col IN (" . implode(',', $ids) . ')';
    }
    $w = $cond ? ' WHERE ' . implode(' AND ', $cond) : '';
    $total = (int)valor("SELECT COUNT(*) FROM productos$w", $par);
    $filas = filas("SELECT * FROM productos$w ORDER BY id LIMIT $por OFFSET $desde", $par);
    return [200, ['productos' => array_map('api_producto_json', $filas), 'pagina' => $pag, 'por_pagina' => $por, 'total' => $total]];
}

function api_productos_buscar(): array
{
    api_exigir('ver');
    $c = trim((string)($_GET['codigo'] ?? ''));
    if ($c === '') throw new ErrorApi(400, 'falta_codigo', 'Manda ?codigo=');
    return [200, ['productos' => array_map('api_producto_json', buscar_por_codigo($c))]];
}

function api_por_resurtir(): array
{
    api_exigir('resurtir');
    $filas = filas('SELECT p.* FROM productos p WHERE ' . SQL_CONDICION_RESURTIR . ' ORDER BY ' . SQL_ORDEN_RESURTIR . ' LIMIT 500');
    return [200, ['productos' => array_map(fn($p) => api_producto_json($p) + ['sugerido' => (int)(ritmo_venta((int)$p['id'], (int)$p['stock'])['sugerido'] ?? 0)], $filas)]];
}

function api_disponible(int $id): array
{
    api_exigir('ver');
    $p = api_producto_o_404($id);
    $pubs = [];
    foreach (filas('SELECT * FROM publicaciones WHERE producto_id = ?', [$id]) as $pub) {
        $pubs[] = ['origen' => $pub['origen'], 'externo_id' => $pub['externo_id'], 'variacion_id' => $pub['variacion_id'] ?: null,
                   'debe_publicar' => disponible_para($pub), 'ultimo_enviado' => $pub['ultimo_enviado'] !== null ? (int)$pub['ultimo_enviado'] : null,
                   'logistica' => $pub['logistica']];
    }
    $b = bolsas_producto($p);
    return [200, ['producto_id' => $id, 'existencia' => (int)$p['stock'], 'apartado' => (int)$p['reservado'], 'disponible' => disponible_producto($p),
                  'en_transito_full' => (int)($b['transito'] ?? 0), 'en_full' => (int)($b['full'] ?? 0), 'publicaciones' => $pubs]];
}

/** Arma el "formulario" de producto: lo actual + lo que manda la API. */
function api_formulario_producto(array $b, ?array $actual): array
{
    $f = $actual ? [
        'nombre' => $actual['nombre'], 'sku' => $actual['sku'], 'marca_id' => $actual['marca_id'], 'submarca_id' => $actual['submarca_id'] ?? null, 'color_id' => $actual['color_id'],
        'tipo_id' => $actual['tipo_id'], 'ubicacion_id' => $actual['ubicacion_id'], 'stock_min' => $actual['stock_min'],
        'es_kit' => $actual['es_kit'], 'activo' => $actual['activo'],
        'costo' => $actual['costo'], 'precio' => $actual['precio'], 'colchon_global' => $actual['colchon_global'],
    ] : [];
    foreach (['nombre', 'sku', 'marca_id', 'submarca_id', 'color_id', 'tipo_id', 'ubicacion_id', 'stock_min', 'es_kit', 'activo', 'costo', 'precio', 'colchon_global'] as $k) {
        if (array_key_exists($k, $b)) $f[$k] = is_bool($b[$k]) ? ($b[$k] ? '1' : '') : (is_scalar($b[$k]) || $b[$k] === null ? (string)$b[$k] : '');
    }
    // Si cambia la marca y no manda submarca, la submarca anterior (de la otra marca) se quita.
    if ($actual && array_key_exists('marca_id', $b) && !array_key_exists('submarca_id', $b) && (int)$b['marca_id'] !== (int)$actual['marca_id']) $f['submarca_id'] = '';
    return $f;
}

function api_producto_alta(array $b): array
{
    api_exigir('editar_producto');
    $d = datos_producto_de_formulario(api_formulario_producto($b, null), null);
    $c = (array)($b['codigos'] ?? []);
    $id = alta_producto($d, ['upc' => (string)($c['upc'] ?? ''), 'otros' => array_map('strval', (array)($c['otros'] ?? [])), 'interno' => !empty($c['interno']), 'compartir' => !empty($c['compartir'])]);
    return [201, ['producto' => api_producto_json(api_producto_o_404($id), true)], "alta del producto #$id"];
}

function api_producto_editar(int $id, array $b): array
{
    api_exigir('editar_producto');
    $p = api_producto_o_404($id);
    editar_producto($p, datos_producto_de_formulario(api_formulario_producto($b, $p), $p));
    return [200, ['producto' => api_producto_json(api_producto_o_404($id), true)], "editó el producto #$id"];
}

function api_codigo_agregar(int $id, array $b): array
{
    api_exigir('editar_producto');
    $p = api_producto_o_404($id);
    $tipo = in_array($b['tipo'] ?? '', ['upc', 'otro'], true) ? $b['tipo'] : 'upc';
    $c = agregar_codigo($id, (string)($b['codigo'] ?? ''), $tipo, !empty($b['compartir']));
    bitacora('producto_cambio', usuario()['nombre'] . " agregó el código $c a \"{$p['nombre']}\"", 'producto', $id);
    return [201, ['producto' => api_producto_json(api_producto_o_404($id), true)], "código $c al producto #$id"];
}

/* ---------- Movimientos ---------- */

function api_movimiento_json(array $m): array
{
    return ['id' => (int)$m['id'], 'producto_id' => (int)$m['producto_id'], 'producto' => $m['nombre'], 'tipo' => $m['tipo'], 'etiqueta' => etiqueta_movimiento($m),
            'cantidad' => (int)$m['cantidad'], 'existencia_antes' => (int)$m['stock_antes'], 'existencia_despues' => (int)$m['stock_despues'],
            'referencia' => $m['referencia'], 'nota' => $m['nota'], 'motivo' => $m['motivo'] ?? null, 'venta' => $m['venta_folio'],
            'usuario' => $m['usuario'], 'fecha' => $m['creado']];
}

function api_movimientos_lista(?int $producto_id): array
{
    [$por, $desde, $pag] = api_pagina();
    $w = ['1=1'];
    $par = [];
    if ($producto_id) { $w[] = 'm.producto_id = ?'; $par[] = $producto_id; }
    if (isset($_GET['tipo']) && isset(ETIQUETAS_MOVIMIENTO[(string)$_GET['tipo']])) { $w[] = 'm.tipo = ?'; $par[] = (string)$_GET['tipo']; }
    foreach (['desde' => '>=', 'hasta' => '<'] as $k => $op) {
        if (isset($_GET[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET[$k])) {
            $w[] = "m.creado $op ?";
            $par[] = $k === 'hasta' ? date('Y-m-d', strtotime($_GET[$k] . ' +1 day')) : $_GET[$k];
        }
    }
    $filas = filas(sql_movimientos() . ' WHERE ' . implode(' AND ', $w) . " ORDER BY m.id DESC LIMIT $por OFFSET $desde", $par);
    return [200, ['movimientos' => array_map('api_movimiento_json', $filas), 'pagina' => $pag, 'por_pagina' => $por]];
}

/**
 * POST /movimientos: {"tipo":"entrada","producto_id":1,"cantidad":5,"nota":"…","id_cliente":"uuid"}
 * o varios en una sola transacción: {"movimientos":[{…},{…}],"id_cliente":"uuid"}. Tipos: entrada, devolucion, danado, ajuste.
 */
function api_movimientos_registrar(array $b): array
{
    $lista = isset($b['movimientos']) ? (array)$b['movimientos'] : [$b];
    if (!$lista || count($lista) > 200) throw new ErrorApi(400, 'movimientos', 'Manda de 1 a 200 movimientos.');
    $ops = [];
    foreach ($lista as $x) {
        if (!is_array($x)) throw new ErrorApi(400, 'movimientos', 'Cada movimiento es un objeto.');
        $tipo = (string)($x['tipo'] ?? '');
        if (!in_array($tipo, ['entrada', 'devolucion', 'danado', 'ajuste'], true)) throw new ErrorApi(400, 'tipo', 'Tipo no válido: entrada, devolucion, danado o ajuste.');
        api_exigir($tipo);
        $ops[] = ['producto_id' => (int)($x['producto_id'] ?? 0), 'tipo' => $tipo, 'cantidad' => (int)($x['cantidad'] ?? 0),
                  'referencia' => isset($x['referencia']) ? mb_substr((string)$x['referencia'], 0, 100) : null,
                  'nota' => isset($x['nota']) ? mb_substr((string)$x['nota'], 0, 255) : null, 'motivo' => (string)($x['motivo'] ?? '')];
    }
    $id_cliente = isset($b['id_cliente']) ? id_cliente_valido($b['id_cliente']) : null;
    if (isset($b['id_cliente']) && $id_cliente === null) throw new ErrorApi(400, 'id_cliente', 'id_cliente debe ser un UUID.');
    $ya = $id_cliente !== null && movimientos_de_cliente($id_cliente);
    $movs = registrar_movimientos($ops, (int)usuario()['id'], $id_cliente);
    $ids = array_map(fn($x) => (int)($x['id'] ?? 0), $movs);
    $filas = $ids ? filas(sql_movimientos() . ' WHERE m.id IN (' . implode(',', $ids) . ') ORDER BY m.id') : [];
    return [$ya ? 200 : 201, ['movimientos' => array_map('api_movimiento_json', $filas), 'repetido' => $ya], count($filas) . ' movimientos'];
}

/* ---------- Ventas ---------- */

function api_venta_json(int $id): array
{
    $v = venta($id);
    if (!$v) throw new ErrorApi(404, 'no_existe', 'Esa venta no existe.');
    return [
        'id' => (int)$v['id'], 'folio' => $v['folio'], 'estado' => $v['estado'], 'canal_id' => (int)$v['canal_id'],
        'cuenta_ml_id' => $v['cuenta_ml_id'] !== null ? (int)$v['cuenta_ml_id'] : null, 'numero_venta' => $v['numero_venta'],
        'fecha_venta' => $v['fecha_venta'], 'origen' => $v['origen'], 'guia' => $v['guia'] ?? null, 'nota' => $v['nota'],
        'requiere_revision' => (bool)($v['requiere_revision'] ?? false), 'sin_stock' => (bool)($v['sin_stock'] ?? false),
        'partidas' => array_map(fn($x) => ['producto_id' => $x['producto_id'] !== null ? (int)$x['producto_id'] : null, 'nombre' => $x['nombre'] ?? null,
                                         'sku' => $x['sku'] ?? ($x['sku_externo'] ?? null), 'cantidad' => (int)$x['cantidad'],
                                         'precio_unitario' => isset($x['precio_unitario']) && $x['precio_unitario'] !== null ? (float)$x['precio_unitario'] : null], partidas_venta($id)),
        'avance' => array_map(fn($a) => ['producto_id' => (int)$a['producto_id'], 'requeridas' => (int)$a['requeridas'], 'escaneadas' => (int)$a['escaneadas']], avance_venta($id)),
        'creada' => $v['creado'],
    ];
}

function api_ventas_lista(): array
{
    api_exigir('ver');
    [$por, $desde, $pag] = api_pagina();
    $w = ['1=1'];
    $par = [];
    if (!empty($_GET['estado'])) { $w[] = 'estado = ?'; $par[] = (string)$_GET['estado']; }
    if (!empty($_GET['canal_id'])) { $w[] = 'canal_id = ?'; $par[] = entero($_GET['canal_id']); }
    if (!empty($_GET['numero_venta'])) { $w[] = 'numero_venta = ?'; $par[] = (string)$_GET['numero_venta']; }
    if (isset($_GET['desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['desde'])) { $w[] = 'fecha_venta >= ?'; $par[] = $_GET['desde']; }
    $ids = array_column(filas('SELECT id FROM ventas WHERE ' . implode(' AND ', $w) . " ORDER BY id DESC LIMIT $por OFFSET $desde", $par), 'id');
    return [200, ['ventas' => array_map(fn($i) => api_venta_json((int)$i), $ids), 'pagina' => $pag, 'por_pagina' => $por]];
}

/** partidas: [{"producto_id":1,"cantidad":2}] o [{"sku":"ABC","cantidad":1}]. */
function api_partidas(array $b, ?int $venta_id = null): array
{
    $post = ['partidas' => []];
    foreach ((array)($b['partidas'] ?? []) as $x) {
        if (!is_array($x)) continue;
        $pid = (int)($x['producto_id'] ?? 0);
        if (!$pid && !empty($x['sku'])) $pid = (int)valor('SELECT id FROM productos WHERE sku = ? AND activo = 1', [(string)$x['sku']]);
        if (!$pid) throw new ErrorApi(422, 'producto', 'Un renglón no tiene producto_id ni un SKU que exista.');
        $post['partidas'][$pid] = ($post['partidas'][$pid] ?? 0) + (int)($x['cantidad'] ?? 0);
    }
    return partidas_de_formulario($post, $venta_id);
}

/** Registrar es idempotente: mismo id_cliente, o mismo canal + cuenta + número, regresa la venta que ya existe (200). */
function api_venta_registrar(array $b): array
{
    api_exigir('ventas_registrar');
    $post = $b + ['fecha_venta' => date('Y-m-d')];
    $d = datos_venta_de_formulario($post, null);
    $id_cliente = isset($b['id_cliente']) ? id_cliente_valido($b['id_cliente']) : null;
    if ($d['numero_venta'] !== null) {
        $ya = valor('SELECT id FROM ventas WHERE canal_id = ? AND cuenta_ml_id <=> ? AND numero_venta = ?', [$d['canal_id'], $d['cuenta_ml_id'], $d['numero_venta']]);
        if ($ya) return [200, ['venta' => api_venta_json((int)$ya), 'repetida' => true], 'venta repetida'];
    }
    if ($id_cliente !== null && ($ya = valor('SELECT id FROM ventas WHERE id_cliente = ?', [$id_cliente]))) {
        return [200, ['venta' => api_venta_json((int)$ya), 'repetida' => true], 'venta repetida'];
    }
    try {
        $id = registrar_venta($d, api_partidas($b), (int)usuario()['id'], $id_cliente);
    } catch (RuntimeException $ex) {
        // Dos peticiones iguales al mismo tiempo: la segunda choca con la llave única y regresa la primera.
        if ($d['numero_venta'] !== null && ($ya = valor('SELECT id FROM ventas WHERE canal_id = ? AND cuenta_ml_id <=> ? AND numero_venta = ?', [$d['canal_id'], $d['cuenta_ml_id'], $d['numero_venta']]))) {
            return [200, ['venta' => api_venta_json((int)$ya), 'repetida' => true], 'venta repetida'];
        }
        throw $ex;
    }
    $v = api_venta_json($id);
    return [201, ['venta' => $v, 'repetida' => false], 'registró la venta ' . $v['folio']];
}

function api_venta_editar(int $id, array $b): array
{
    api_exigir('ventas_registrar');
    $v = venta($id);
    if (!$v) throw new ErrorApi(404, 'no_existe', 'Esa venta no existe.');
    $post = array_merge(array_intersect_key($v, array_flip(['vendedor_id', 'surtidor_id', 'fecha_venta', 'canal_id', 'cuenta_ml_id', 'numero_venta', 'telefono', 'cuenta_pago_id', 'nota'])), $b);
    $d = datos_venta_de_formulario($post, $v);
    validar_venta_no_repetida($d, $id);
    $partidas = isset($b['partidas']) ? api_partidas($b, $id) : array_column(array_filter(partidas_venta($id), fn($x) => $x['producto_id'] !== null), 'cantidad', 'producto_id');
    $avisos = editar_venta($id, $d, $partidas, (int)usuario()['id']);
    return [200, ['venta' => api_venta_json($id), 'avisos' => $avisos], 'editó la venta ' . $v['folio']];
}

function api_venta_accion(int $id, string $accion, array $b): array
{
    $u = usuario();
    if (!venta($id)) throw new ErrorApi(404, 'no_existe', 'Esa venta no existe.');
    switch ($accion) {
        case 'escaneos':
            api_exigir('ventas_validar');
            $r = escanear_en_venta($id, (string)($b['codigo'] ?? ''), isset($b['producto_id']) ? (int)$b['producto_id'] : null, (int)$u['id']);
            return [200, ['resultado' => $r, 'venta' => api_venta_json($id)], 'escaneo'];
        case 'surtir':
            api_exigir('ventas_validar');
            $motivo = isset($b['motivo_forzar']) ? (string)$b['motivo_forzar'] : null;
            confirmar_salida_venta($id, $u, $motivo);
            return [200, ['venta' => api_venta_json($id)], 'surtió'];
        case 'empacar':
            api_exigir('ventas_empacar_despachar');
            marcar_empacada($id, $u);
            return [200, ['venta' => api_venta_json($id)], 'empacó'];
        case 'despachar':
            api_exigir('ventas_empacar_despachar');
            marcar_despachada($id, $u, $b['paqueteria_id'] ?? null, (string)($b['guia'] ?? ''));
            return [200, ['venta' => api_venta_json($id)], 'despachó'];
        case 'cancelar':
            api_exigir('ventas_cancelar');
            if (venta($id)['estado'] === 'despachada') throw new ErrorApi(409, 'estado_invalido', 'Una venta despachada no se cancela: registra la devolución.');
            cancelar_venta($id, $u, (string)($b['motivo'] ?? ''));
            return [200, ['venta' => api_venta_json($id)], 'canceló'];
    }
    throw new ErrorApi(404, 'no_existe', 'Esa acción no existe.');
}

/* ---------- Reportes y salud ---------- */

function api_panel(): array
{
    api_exigir('dashboard');
    $r = rango_periodo((string)($_GET['periodo'] ?? 'mes'), (string)($_GET['fecha'] ?? date('Y-m-d')));
    return [200, ['periodo' => ['inicio' => $r['inicio'], 'fin' => $r['fin']], 'metricas' => metricas_periodo($r['inicio'], $r['fin']),
                  'pedidos_por_etapa' => pedidos_por_etapa($r['inicio'], $r['fin']), 'por_resurtir' => contar_resurtir(),
                  'por_vencer' => ventas_por_vencer()]];
}

function api_bitacora(): array
{
    api_exigir('seguridad');
    [$por, $desde, $pag] = api_pagina();
    $filas = filas("SELECT b.id, b.tipo, b.entidad, b.entidad_id, b.detalle, b.creado, u.nombre usuario
                      FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id ORDER BY b.id DESC LIMIT $por OFFSET $desde");
    return [200, ['bitacora' => $filas, 'pagina' => $pag, 'por_pagina' => $por]];
}

function api_estado_integraciones(): array
{
    api_exigir('integraciones');
    $cron = [];
    foreach (filas("SELECT clave, valor FROM ajustes_app WHERE clave LIKE 'cron\\_%\\_ultimo'") as $c) $cron[preg_replace('/^cron_|_ultimo$/', '', $c['clave'])] = $c['valor'];
    return [200, [
        'cron' => $cron,
        'eventos' => array_column(filas('SELECT estado, COUNT(*) n FROM eventos_entrantes GROUP BY estado'), 'n', 'estado'),
        'cola_stock' => (int)valor('SELECT COUNT(*) FROM cola_stock'),
        'avisos_pendientes' => contar_avisos_pendientes(),
        'cuentas_ml' => filas('SELECT id, alias, estado_conexion, modo_ventas, sincronizar_stock, ultima_notificacion, ultimo_error FROM cuentas_ml WHERE activo = 1 ORDER BY alias'),
        'tiendas_woo' => filas('SELECT id, nombre, sincronizar_stock, ultimo_webhook, ultimo_error FROM tiendas_woo WHERE activo = 1 ORDER BY nombre'),
    ]];
}
