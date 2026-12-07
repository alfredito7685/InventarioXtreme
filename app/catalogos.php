<?php
declare(strict_types=1);

// Catálogos que se eligen de una lista: marca, submarca, color y tipo (tabla catalogo) y ubicaciones.
// Una submarca (WALTHER, COLT…) pertenece a una marca (UMAREX): apunta a ella con padre_id (011).
// El producto guarda marca_id y, si tiene, submarca_id; la app cuida que la submarca sea de esa marca.

const GRUPOS_CATALOGO = [
    'marca' => ['Marca', 'Marcas'],
    'submarca' => ['Submarca', 'Submarcas'],
    'color' => ['Color', 'Colores'],
    'tipo' => ['Tipo', 'Tipos'],
];

/**
 * Opciones [id => valor] de un grupo. Solo activos, más el valor que ya tenga el registro
 * ($incluir_id) aunque esté desactivado, para que no se pierda al editar.
 */
function opciones_catalogo(string $grupo, ?int $incluir_id = null, bool $con_inactivos = false): array
{
    $sql = 'SELECT id, valor FROM catalogo WHERE grupo = ? AND (' . ($con_inactivos ? '1=1' : 'activo = 1') . ' OR id = ?) ORDER BY valor';
    $op = [];
    foreach (filas($sql, [$grupo, (int)$incluir_id]) as $r) $op[(int)$r['id']] = $r['valor'];
    return $op;
}

/** Marca de cada submarca [submarca_id => marca_id], para filtrar el select de Submarca según la Marca. */
function marcas_de_submarcas(): array
{
    $out = [];
    foreach (filas("SELECT id, padre_id FROM catalogo WHERE grupo = 'submarca'") as $r) $out[(int)$r['id']] = (int)$r['padre_id'];
    return $out;
}

/** "UMAREX · WALTHER", o solo la marca si no tiene submarca. */
function texto_marca(?string $marca, ?string $submarca): string
{
    return implode(' · ', array_filter([$marca, $submarca], fn($x) => $x !== null && $x !== ''));
}

/** Valida que un id pertenezca al grupo (y esté activo, salvo que sea el valor que ya tenía). */
function id_catalogo_valido($id, string $grupo, ?int $actual = null): ?int
{
    $id = entero($id);
    if ($id <= 0) return null;
    $ok = valor('SELECT id FROM catalogo WHERE id = ? AND grupo = ? AND (activo = 1 OR id = ?)', [$id, $grupo, (int)$actual]);
    if (!$ok) throw new RuntimeException('Elige un valor válido de la lista de ' . mb_strtolower(GRUPOS_CATALOGO[$grupo][1]) . '.');
    return $id;
}

/**
 * Marca y submarca de un producto, ya cuadradas: si solo viene la submarca, la marca sale de ella;
 * si vienen las dos, la submarca debe ser de esa marca. Regresa [marca_id, submarca_id].
 */
function cuadrar_marca_submarca(?int $marca_id, ?int $submarca_id): array
{
    if (!$submarca_id) return [$marca_id, null];
    $padre = (int)valor("SELECT padre_id FROM catalogo WHERE id = ? AND grupo = 'submarca'", [$submarca_id]);
    if (!$padre) throw new RuntimeException('Esa submarca no existe.');
    if ($marca_id && $marca_id !== $padre) throw new RuntimeException('Esa submarca no es de la marca elegida.');
    return [$padre, $submarca_id];
}

/**
 * Agrega un valor al catálogo, o regresa el que ya existe (sin distinguir mayúsculas).
 * Una submarca necesita su marca ($padre_id); la misma submarca puede estar en dos marcas.
 */
function agregar_a_catalogo(string $grupo, string $valor, ?int $padre_id = null): array
{
    if (!isset(GRUPOS_CATALOGO[$grupo])) throw new InvalidArgumentException('Lista no válida.');
    $valor = mayus(trim(preg_replace('/\s+/u', ' ', $valor)));
    if ($valor === '') throw new RuntimeException('Escribe el nombre.');
    if (mb_strlen($valor) > 100) throw new RuntimeException('Máximo 100 caracteres.');
    $marca = null;
    if ($grupo === 'submarca') {
        if (!$padre_id) throw new RuntimeException('Elige primero la marca de la submarca.');
        $marca = valor("SELECT valor FROM catalogo WHERE id = ? AND grupo = 'marca'", [$padre_id]);
        if ($marca === null) throw new RuntimeException('Esa marca no existe.');
    } else {
        $padre_id = null;
    }
    $txt = mb_strtolower(GRUPOS_CATALOGO[$grupo][0]);
    // <=> compara también NULL: la llave única de la base acepta varios NULL, así que aquí se evita el duplicado.
    $existe = fila('SELECT id, valor, activo FROM catalogo WHERE grupo = ? AND valor = ? AND padre_id <=> ?', [$grupo, $valor, $padre_id]);
    if ($existe) {
        if (!$existe['activo']) {
            q('UPDATE catalogo SET activo = 1 WHERE id = ?', [$existe['id']]);
            bitacora('listas', 'Reactivó ' . $txt . ' "' . $existe['valor'] . '"', 'catalogo', (int)$existe['id']);
        }
        return ['id' => (int)$existe['id'], 'valor' => $existe['valor'], 'nuevo' => false, 'padre_id' => $padre_id];
    }
    q('INSERT INTO catalogo (grupo, padre_id, valor) VALUES (?,?,?)', [$grupo, $padre_id, $valor]);
    $id = (int)db()->lastInsertId();
    bitacora('listas', 'Agregó ' . $txt . ' "' . $valor . '"' . ($marca !== null ? " en la marca \"$marca\"" : ''), 'catalogo', $id);
    return ['id' => $id, 'valor' => $valor, 'nuevo' => true, 'padre_id' => $padre_id];
}

/** Pasa una submarca a otra marca; sus productos se van con ella (marca y submarca siempre cuadran). */
function mover_submarca(int $submarca_id, int $marca_id): void
{
    $s = fila("SELECT * FROM catalogo WHERE id = ? AND grupo = 'submarca'", [$submarca_id]);
    if (!$s) throw new RuntimeException('Esa submarca no existe.');
    if ((int)$s['padre_id'] === $marca_id) return;
    $marca = valor("SELECT valor FROM catalogo WHERE id = ? AND grupo = 'marca'", [$marca_id]);
    if ($marca === null) throw new RuntimeException('Esa marca no existe.');
    if (valor("SELECT id FROM catalogo WHERE grupo = 'submarca' AND valor = ? AND padre_id = ? AND id <> ?", [$s['valor'], $marca_id, $submarca_id])) {
        throw new RuntimeException('La marca "' . $marca . '" ya tiene la submarca "' . $s['valor'] . '".');
    }
    $antes = (string)valor('SELECT valor FROM catalogo WHERE id = ?', [(int)$s['padre_id']]);
    q('UPDATE catalogo SET padre_id = ? WHERE id = ?', [$marca_id, $submarca_id]);
    $n = q('UPDATE productos SET marca_id = ? WHERE submarca_id = ?', [$marca_id, $submarca_id])->rowCount();
    bitacora('listas', usuario()['nombre'] . ' movió la submarca "' . $s['valor'] . '" ' . antes_despues($antes, $marca)
        . ($n ? " ($n producto" . ($n === 1 ? '' : 's') . ')' : ''), 'catalogo', $submarca_id);
}

/* ---------- Ubicaciones ---------- */

function texto_ubicacion(?string $piso, ?string $seccion): string
{
    $piso = (string)$piso;
    $seccion = (string)$seccion;
    if ($piso === '') return '';
    return $seccion !== '' ? "$piso · $seccion" : $piso;
}

/** Todas las ubicaciones activas (más la actual), para los selects Piso y Anaquel o sección. */
function lista_ubicaciones(?int $incluir_id = null): array
{
    return filas('SELECT id, piso, seccion, activo FROM ubicaciones WHERE activo = 1 OR id = ? ORDER BY piso, seccion', [(int)$incluir_id]);
}

function pisos(): array
{
    return array_column(filas('SELECT DISTINCT piso FROM ubicaciones ORDER BY piso'), 'piso');
}

function id_ubicacion_valido($id, ?int $actual = null): ?int
{
    $id = entero($id);
    if ($id <= 0) return null;
    if (!valor('SELECT id FROM ubicaciones WHERE id = ? AND (activo = 1 OR id = ?)', [$id, (int)$actual])) {
        throw new RuntimeException('Elige una ubicación válida.');
    }
    return $id;
}

/* ---------- Personas, canales y cuentas (3.4) ----------
   Listas con registro propio (no van en `catalogo` porque tienen más datos).
   Cada campo: [etiqueta, tipo (texto|email|check|numero|usuario), largo máximo, obligatorio].
   'usos' cuenta las ventas que lo usan (x = el registro): con usos no se borra, se desactiva. */
const LISTAS_REGISTRO = [
    'trabajador' => [
        'tabla' => 'trabajadores', 'columna' => 'nombre', 'singular' => 'trabajador', 'plural' => 'Trabajadores',
        'campos' => [
            'nombre' => ['Nombre', 'texto', 100, true],
            'email' => ['Correo', 'email', 150, false],
            'usuario_id' => ['Cuenta de acceso', 'usuario', 0, false],
        ],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.vendedor_id = x.id OR v.surtidor_id = x.id',
        'orden' => 'x.nombre',
    ],
    'canal' => [
        'tabla' => 'canales_venta', 'columna' => 'nombre', 'singular' => 'canal de venta', 'plural' => 'Canales de venta',
        'campos' => [
            'nombre' => ['Nombre', 'texto', 60, true],
            'pide_cuenta_ml' => ['Pide cuenta de Mercado Libre', 'check', 0, false],
            'pide_numero_venta' => ['Pide número de venta', 'check', 0, false],
            'pide_telefono' => ['Pide teléfono', 'check', 0, false],
            'orden' => ['Orden', 'numero', 999, false],
        ],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.canal_id = x.id',
        'orden' => 'x.orden, x.nombre',
    ],
    'cuenta_ml' => [
        'tabla' => 'cuentas_ml', 'columna' => 'alias', 'singular' => 'cuenta de Mercado Libre', 'plural' => 'Cuentas de Mercado Libre',
        'campos' => ['alias' => ['Alias', 'texto', 80, true]],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.cuenta_ml_id = x.id',
        'orden' => 'x.alias',
    ],
    'cuenta_pago' => [
        'tabla' => 'cuentas_pago', 'columna' => 'nombre', 'singular' => 'cuenta de pago', 'plural' => 'Cuentas de pago',
        'campos' => [
            'nombre' => ['Nombre', 'texto', 80, true],
            'terminacion' => ['Terminación de la tarjeta', 'terminacion', 4, false],
        ],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.cuenta_pago_id = x.id',
        'orden' => 'x.nombre',
    ],
    'paqueteria' => [
        'tabla' => 'paqueterias', 'columna' => 'nombre', 'singular' => 'paquetería', 'plural' => 'Paqueterías',
        'campos' => ['nombre' => ['Nombre', 'texto', 60, true]],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.paqueteria_id = x.id',
        'orden' => 'x.nombre',
    ],
    // Teléfonos (WhatsApp) de la empresa donde se hacen las ventas: se eligen en cada nota de venta.
    'linea_venta' => [
        'tabla' => 'lineas_venta', 'columna' => 'nombre', 'singular' => 'teléfono de venta', 'plural' => 'Teléfonos de venta',
        'campos' => [
            'nombre' => ['Nombre', 'texto', 60, true],
            'numero' => ['Número', 'texto', 20, false],
        ],
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.linea_venta_id = x.id',
        'orden' => 'x.nombre',
    ],
    // Clientes de las notas de venta: se manejan en ?p=clientes (no es pestaña de Listas).
    'cliente' => [
        'tabla' => 'clientes', 'columna' => 'nombre', 'singular' => 'cliente', 'plural' => 'Clientes',
        'campos' => [
            'nombre' => ['Nombre o razón social', 'texto', 150, true],
            'rfc' => ['RFC', 'texto', 13, false],
            'telefono' => ['Teléfono', 'texto', 20, false],
            'email' => ['Correo', 'email', 150, false],
            'direccion' => ['Dirección', 'texto', 255, false],
            'direccion_envio' => ['Dirección de envío (si es otra)', 'texto', 255, false],
            'notas' => ['Notas', 'texto', 255, false],
        ],
        'usos_titulo' => 'Notas',
        'usos' => 'SELECT COUNT(*) FROM ventas v WHERE v.cliente_id = x.id',
        'orden' => 'x.nombre',
    ],
];

/** Opciones [id => nombre] de una lista: activos, más $incluir_id aunque esté desactivado (para editar). */
function opciones_lista(string $lista, ?int $incluir_id = null): array
{
    $d = LISTAS_REGISTRO[$lista];
    $col = $d['columna'];
    $op = [];
    foreach (filas("SELECT x.id, x.$col n FROM {$d['tabla']} x WHERE x.activo = 1 OR x.id = ? ORDER BY {$d['orden']}", [(int)$incluir_id]) as $r) {
        $op[(int)$r['id']] = $r['n'];
    }
    return $op;
}

/** Cuentas de pago para elegir: "BBVA ·· 1234" (activas, más la actual). */
function opciones_cuentas_pago(?int $incluir_id = null): array
{
    $op = [];
    foreach (filas('SELECT id, nombre, terminacion FROM cuentas_pago WHERE activo = 1 OR id = ? ORDER BY nombre', [(int)$incluir_id]) as $r) {
        $op[(int)$r['id']] = texto_cuenta_pago($r['nombre'], $r['terminacion']);
    }
    return $op;
}

function texto_cuenta_pago(?string $nombre, ?string $terminacion): string
{
    if ($nombre === null) return '—';
    return $terminacion ? "$nombre ·· $terminacion" : $nombre;
}

/** Teléfonos de venta para elegir: "WHATSAPP 1 · 6141234567". */
function opciones_lineas_venta(?int $incluir_id = null): array
{
    $op = [];
    foreach (filas('SELECT id, nombre, numero FROM lineas_venta WHERE activo = 1 OR id = ? ORDER BY nombre', [(int)$incluir_id]) as $r) {
        $op[(int)$r['id']] = $r['numero'] ? "{$r['nombre']} · {$r['numero']}" : $r['nombre'];
    }
    return $op;
}

/** Todos los de una lista, activos o no, para filtros e historial. */
function todos_lista(string $lista): array
{
    $d = LISTAS_REGISTRO[$lista];
    $col = $d['columna'];
    $op = [];
    foreach (filas("SELECT x.id, x.$col n FROM {$d['tabla']} x ORDER BY {$d['orden']}") as $r) $op[(int)$r['id']] = $r['n'];
    return $op;
}

/**
 * Id válido de una lista (activo, o el que ya tenía el registro). $etiqueta se usa en el error.
 * Vacío → null, o error si es obligatorio.
 */
function id_lista_valido($id, string $lista, ?int $actual, bool $obligatorio, string $etiqueta): ?int
{
    $id = entero($id);
    if ($id <= 0) {
        if ($obligatorio) throw new RuntimeException("Elige $etiqueta.");
        return null;
    }
    $t = LISTAS_REGISTRO[$lista]['tabla'];
    if (!valor("SELECT id FROM $t WHERE id = ? AND (activo = 1 OR id = ?)", [$id, (int)$actual])) {
        throw new RuntimeException("Elige $etiqueta de la lista (ese ya no está activo).");
    }
    return $id;
}

/** Canales activos con sus banderas, en orden (para los botones de Registrar venta). */
function canales_activos(?int $incluir_id = null): array
{
    return filas('SELECT * FROM canales_venta WHERE activo = 1 OR id = ? ORDER BY orden, nombre', [(int)$incluir_id]);
}

/** Trabajador ligado a un usuario (para preseleccionar "Quién hizo la venta"). */
function trabajador_de_usuario(int $usuario_id): ?int
{
    $id = valor('SELECT id FROM trabajadores WHERE usuario_id = ? AND activo = 1', [$usuario_id]);
    return $id ? (int)$id : null;
}
