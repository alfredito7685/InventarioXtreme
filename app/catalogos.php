<?php
declare(strict_types=1);

// Catálogos que se eligen de una lista: línea, marca, color y tipo (tabla catalogo) y ubicaciones.
// Una línea (HUMAREX, AIRVENTURE…) agrupa marcas: la marca apunta a su línea con padre_id (011).
// El producto guarda solo marca_id; su línea sale de la marca (así no se pueden contradecir).

const GRUPOS_CATALOGO = [
    'linea' => ['Línea', 'Líneas'],
    'marca' => ['Marca', 'Marcas'],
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

/** Línea de cada marca [marca_id => linea_id (0 = sin línea)], para filtrar el select de Marca según la Línea. */
function lineas_de_marcas(): array
{
    $out = [];
    foreach (filas("SELECT id, padre_id FROM catalogo WHERE grupo = 'marca'") as $r) $out[(int)$r['id']] = (int)$r['padre_id'];
    return $out;
}

/** Marcas [id => "HUMAREX · COLT"] para los filtros (todas, ordenadas por línea y marca). */
function opciones_marcas_con_linea(): array
{
    $op = [];
    foreach (filas("SELECT m.id, m.valor, l.valor linea FROM catalogo m LEFT JOIN catalogo l ON l.id = m.padre_id
                     WHERE m.grupo = 'marca' ORDER BY l.valor IS NOT NULL, l.valor, m.valor") as $r) $op[(int)$r['id']] = texto_marca($r['linea'], $r['valor']);
    return $op;
}

/** "HUMAREX · COLT", o solo la marca si no tiene línea. */
function texto_marca(?string $linea, ?string $marca): string
{
    return implode(' · ', array_filter([$linea, $marca], fn($x) => $x !== null && $x !== ''));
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
 * Agrega un valor al catálogo, o regresa el que ya existe (sin distinguir mayúsculas).
 * $padre_id: para una marca, su línea (null = sin línea). La misma marca puede estar en dos líneas.
 */
function agregar_a_catalogo(string $grupo, string $valor, ?int $padre_id = null): array
{
    if (!isset(GRUPOS_CATALOGO[$grupo])) throw new InvalidArgumentException('Lista no válida.');
    $valor = mayus(trim(preg_replace('/\s+/u', ' ', $valor)));
    if ($valor === '') throw new RuntimeException('Escribe el nombre.');
    if (mb_strlen($valor) > 100) throw new RuntimeException('Máximo 100 caracteres.');
    $padre_id = $grupo === 'marca' && $padre_id ? $padre_id : null;
    if ($padre_id && !valor("SELECT id FROM catalogo WHERE id = ? AND grupo = 'linea'", [$padre_id])) throw new RuntimeException('Esa línea no existe.');
    // <=> compara también NULL: la llave única de la base acepta varios NULL, así que aquí se evita el duplicado.
    $existe = fila('SELECT id, valor, activo FROM catalogo WHERE grupo = ? AND valor = ? AND padre_id <=> ?', [$grupo, $valor, $padre_id]);
    $txt = mb_strtolower(GRUPOS_CATALOGO[$grupo][0]);
    if ($existe) {
        if (!$existe['activo']) {
            q('UPDATE catalogo SET activo = 1 WHERE id = ?', [$existe['id']]);
            bitacora('listas', 'Reactivó ' . $txt . ' "' . $existe['valor'] . '"', 'catalogo', (int)$existe['id']);
        }
        return ['id' => (int)$existe['id'], 'valor' => $existe['valor'], 'nuevo' => false, 'padre_id' => $padre_id];
    }
    q('INSERT INTO catalogo (grupo, padre_id, valor) VALUES (?,?,?)', [$grupo, $padre_id, $valor]);
    $id = (int)db()->lastInsertId();
    $linea = $padre_id ? (string)valor('SELECT valor FROM catalogo WHERE id = ?', [$padre_id]) : '';
    bitacora('listas', 'Agregó ' . $txt . ' "' . $valor . '"' . ($linea !== '' ? " en la línea \"$linea\"" : ''), 'catalogo', $id);
    return ['id' => $id, 'valor' => $valor, 'nuevo' => true, 'padre_id' => $padre_id];
}

/** Mueve una marca a otra línea (o la deja sin línea). */
function mover_marca_de_linea(int $marca_id, ?int $linea_id): void
{
    $m = fila("SELECT * FROM catalogo WHERE id = ? AND grupo = 'marca'", [$marca_id]);
    if (!$m) throw new RuntimeException('Esa marca no existe.');
    $linea_id = $linea_id ?: null;
    if ((int)$m['padre_id'] === (int)$linea_id) return;
    $linea = $linea_id ? fila("SELECT valor FROM catalogo WHERE id = ? AND grupo = 'linea'", [$linea_id]) : null;
    if ($linea_id && !$linea) throw new RuntimeException('Esa línea no existe.');
    if (valor("SELECT id FROM catalogo WHERE grupo = 'marca' AND valor = ? AND padre_id <=> ? AND id <> ?", [$m['valor'], $linea_id, $marca_id])) {
        throw new RuntimeException('Ya existe la marca "' . $m['valor'] . '" ' . ($linea ? 'en la línea "' . $linea['valor'] . '"' : 'sin línea') . '.');
    }
    $antes = $m['padre_id'] ? (string)valor('SELECT valor FROM catalogo WHERE id = ?', [(int)$m['padre_id']]) : 'sin línea';
    q('UPDATE catalogo SET padre_id = ? WHERE id = ?', [$linea_id, $marca_id]);
    bitacora('listas', usuario()['nombre'] . ' movió la marca "' . $m['valor'] . '" ' . antes_despues($antes, $linea ? $linea['valor'] : 'sin línea'), 'catalogo', $marca_id);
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

/** Nombre de la línea a la que pertenece una marca (null si no tiene). */
function linea_de_marca(?int $marca_id): ?string
{
    if (!$marca_id) return null;
    $v = valor('SELECT l.valor FROM catalogo m JOIN catalogo l ON l.id = m.padre_id WHERE m.id = ?', [$marca_id]);
    return $v === false ? null : $v;
}
