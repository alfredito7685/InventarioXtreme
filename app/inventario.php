<?php
declare(strict_types=1);

/* ---------- Lectura de productos ---------- */

// Campos y uniones para leer un producto con sus catálogos. 'marca', 'submarca', 'color', 'tipo_producto',
// 'piso' y 'seccion' salen de las listas; el producto solo guarda los id.
const SQL_PRODUCTO_CAMPOS = 'p.*, mc.valor marca, sm.valor submarca, co.valor color, ti.valor tipo_producto, ub.piso, ub.seccion';
const SQL_PRODUCTO_UNIONES = ' LEFT JOIN catalogo mc ON mc.id = p.marca_id'
    . ' LEFT JOIN catalogo sm ON sm.id = p.submarca_id'
    . ' LEFT JOIN catalogo co ON co.id = p.color_id'
    . ' LEFT JOIN catalogo ti ON ti.id = p.tipo_id'
    . ' LEFT JOIN ubicaciones ub ON ub.id = p.ubicacion_id';
// Código principal que se muestra en las listas: el primer UPC; si no hay, el interno; si no, otro.
const SQL_CODIGO_PRINCIPAL = "(SELECT c.codigo FROM codigos c WHERE c.producto_id = p.id ORDER BY FIELD(c.tipo, 'upc', 'interno', 'otro'), c.id LIMIT 1)";

/** "marca · submarca · color · tipo" (lo que exista). */
function descripcion_producto(array $p): string
{
    return implode(' · ', array_filter([$p['marca'] ?? null, $p['submarca'] ?? null, $p['color'] ?? null, $p['tipo_producto'] ?? null],
        fn($x) => $x !== null && $x !== ''));
}

/** Formas en que puede llegar un mismo código (con o sin ceros a la izquierda, UPC sin su cero). */
function variantes_codigo(string $codigo): array
{
    $codigo = limpiar_codigo($codigo);
    if ($codigo === '') return [];
    $v = array_unique([$codigo, normalizar_upc($codigo), ltrim($codigo, '0')]);
    return array_values(array_filter($v, fn($x) => $x !== ''));
}

/**
 * Busca productos activos por lo que se escaneó: SKU exacto o cualquiera de sus códigos.
 * Puede regresar varios (código compartido entre variantes).
 */
function buscar_por_codigo(string $codigo): array
{
    $variantes = variantes_codigo($codigo);
    if (!$variantes) return [];
    $marcas = implode(',', array_fill(0, count($variantes), '?'));
    return filas(
        'SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . "
          WHERE p.activo = 1 AND (p.sku IN ($marcas)
                OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo IN ($marcas)))
          ORDER BY p.nombre
          LIMIT 20",
        array_merge($variantes, $variantes)
    );
}

/** Escapa un texto para usarlo dentro de LIKE '%…%'. */
function patron_like(string $texto): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_substr(trim($texto), 0, 100)) . '%';
}

/**
 * Buscador general: si el texto es un código exacto regresa esos productos;
 * si no, busca por texto en nombre, marca, SKU y códigos.
 */
function buscar_productos(string $texto, int $limite = 20): array
{
    $texto = trim($texto);
    if ($texto === '') return [];
    $exactos = buscar_por_codigo($texto);
    if ($exactos) return $exactos;
    $like = patron_like($texto);
    return filas(
        'SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . '
          WHERE p.activo = 1 AND (p.nombre LIKE ? OR mc.valor LIKE ? OR sm.valor LIKE ? OR p.sku LIKE ?
                OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo LIKE ?))
          ORDER BY p.nombre
          LIMIT ' . max(1, min(100, $limite)),
        [$like, $like, $like, $like, $like]
    );
}

/**
 * SELECT base para la tabla de movimientos (_tabla_movimientos.php).
 * Se completa con WHERE / ORDER BY.
 */
function sql_movimientos(): string
{
    return "SELECT m.*, p.nombre, p.sku, mc.valor marca, co.valor color, ti.valor tipo_producto,
                   u.nombre usuario, k.nombre nombre_kit, v.folio venta_folio, cv.nombre canal, tv.nombre vendedor, ef.folio envio_full_folio
              FROM movimientos m
              JOIN productos p ON p.id = m.producto_id
              LEFT JOIN catalogo mc ON mc.id = p.marca_id
              LEFT JOIN catalogo co ON co.id = p.color_id
              LEFT JOIN catalogo ti ON ti.id = p.tipo_id
              LEFT JOIN usuarios u ON u.id = m.usuario_id
              LEFT JOIN productos k ON k.id = m.kit_id
              LEFT JOIN ventas v ON v.id = m.venta_id
              LEFT JOIN canales_venta cv ON cv.id = v.canal_id
              LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
              LEFT JOIN envios_full ef ON ef.id = m.envio_full_id";
}

/** Marca con 'revertido' => true los renglones que ya se deshicieron (una sola consulta por página). */
function marcar_revertidos(array $movs): array
{
    if (!$movs) return $movs;
    $ids = array_map(fn($m) => (int)$m['id'], $movs);
    $rev = array_flip(array_map('intval', array_column(
        filas('SELECT revierte_id FROM movimientos WHERE revierte_id IN (' . implode(',', $ids) . ')'), 'revierte_id')));
    foreach ($movs as &$m) $m['revertido'] = isset($rev[(int)$m['id']]);
    return $movs;
}

/** Misma regla que deshacer_movimiento(), para decidir si se muestra el botón. */
function puede_deshacer(array $m): bool
{
    $u = usuario();
    if (!$u || !puede('deshacer') || !empty($m['revierte_id']) || !empty($m['revertido'])) return false;
    if (!empty($m['venta_id']) && ($m['tipo'] === 'salida' || !empty($m['por_cancelacion']))) return false; // se corrige cancelando la venta
    if (!empty($m['envio_full_id'])) return false; // se corrige desde el envío a Full
    if ($u['rol'] === 'admin') return true;
    return (int)$m['usuario_id'] === (int)$u['id'] && (time() - strtotime($m['creado'])) <= 15 * 60;
}

function producto(int $id): ?array
{
    return fila('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [$id]);
}

function codigos_de(int $id): array
{
    return filas("SELECT id, codigo, tipo, compartido FROM codigos WHERE producto_id = ? ORDER BY FIELD(tipo, 'upc', 'interno', 'otro'), id", [$id]);
}

function piezas_kit(int $kit_id): array
{
    return filas(
        'SELECT k.pieza_id, k.cantidad, p.sku, p.nombre, mc.valor marca, p.stock
           FROM kit_piezas k JOIN productos p ON p.id = k.pieza_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
          WHERE k.kit_id = ? ORDER BY p.nombre',
        [$kit_id]
    );
}

/* ---------- Códigos únicos ---------- */

/**
 * Productos (activos o no) que ya usan un código, como SKU o como código escaneable.
 * Regresa [['id','nombre','sku','como' => 'sku'|'codigo']].
 */
function duenos_de_codigo(string $codigo, ?int $ignorar_producto_id = null): array
{
    $variantes = variantes_codigo($codigo);
    if (!$variantes) return [];
    $marcas = implode(',', array_fill(0, count($variantes), '?'));
    $ign = (int)$ignorar_producto_id;
    return filas(
        "SELECT p.id, p.nombre, p.sku, 'sku' como FROM productos p WHERE p.sku IN ($marcas) AND p.id <> ?
         UNION
         SELECT p.id, p.nombre, p.sku, 'codigo' como FROM codigos c JOIN productos p ON p.id = c.producto_id
          WHERE c.codigo IN ($marcas) AND c.producto_id <> ?",
        array_merge($variantes, [$ign], $variantes, [$ign])
    );
}

/** true si nadie más usa ese código (ni como SKU ni como código). */
function codigo_libre(string $codigo, ?int $ignorar_producto_id = null): bool
{
    return !duenos_de_codigo($codigo, $ignorar_producto_id);
}

function nombres_duenos(array $duenos): string
{
    return implode(', ', array_unique(array_map(fn($d) => '"' . $d['nombre'] . '"' . ($d['sku'] ? ' (SKU ' . $d['sku'] . ')' : ''), $duenos)));
}

/**
 * Agrega un código escaneable a un producto respetando la regla de códigos únicos.
 * Solo un administrador puede marcarlo como compartido entre variantes ($compartir = true).
 * Un código que es el SKU de otro producto nunca se comparte. Va dentro de la transacción de quien llama.
 */
function agregar_codigo(int $producto_id, string $codigo, string $tipo, bool $compartir = false): string
{
    $codigo = normalizar_upc($codigo);
    if ($codigo === '') throw new RuntimeException('Escribe o escanea el código.');
    if (!in_array($tipo, ['upc', 'otro', 'interno'], true)) $tipo = 'otro';
    if (valor('SELECT id FROM codigos WHERE producto_id = ? AND codigo = ?', [$producto_id, $codigo])) {
        throw new RuntimeException("El código $codigo ya está en este producto.");
    }
    $sku_propio = valor('SELECT sku FROM productos WHERE id = ?', [$producto_id]);
    if ($sku_propio !== null && in_array((string)$sku_propio, variantes_codigo($codigo), true)) {
        throw new RuntimeException("El código $codigo ya es el SKU de este producto.");
    }
    $duenos = duenos_de_codigo($codigo, $producto_id);
    if ($duenos) {
        $como_sku = array_filter($duenos, fn($d) => $d['como'] === 'sku');
        if ($como_sku) throw new RuntimeException("El código $codigo es el SKU de " . nombres_duenos($como_sku) . '. Un SKU no se comparte.');
        if (!$compartir || usuario()['rol'] !== 'admin') {
            throw new RuntimeException("El código $codigo ya lo tiene " . nombres_duenos($duenos) . '.'
                . (usuario()['rol'] === 'admin' ? ' Si son variantes del mismo artículo, marca "Es un código compartido entre variantes".' : ' Solo un administrador puede compartirlo entre variantes.'));
        }
    }
    q('INSERT INTO codigos (producto_id, codigo, tipo, compartido) VALUES (?,?,?,?)', [$producto_id, $codigo, $tipo, $duenos ? 1 : 0]);
    if ($duenos) {
        $variantes = variantes_codigo($codigo);
        q('UPDATE codigos SET compartido = 1 WHERE codigo IN (' . implode(',', array_fill(0, count($variantes), '?')) . ')', $variantes);
    }
    return $codigo;
}

/** Quita un código y, si ya solo lo tiene un producto, deja de marcarse como compartido. */
function quitar_codigo(int $producto_id, int $codigo_id): ?string
{
    $codigo = valor('SELECT codigo FROM codigos WHERE id = ? AND producto_id = ?', [$codigo_id, $producto_id]);
    if ($codigo === null) return null;
    q('DELETE FROM codigos WHERE id = ?', [$codigo_id]);
    $variantes = variantes_codigo((string)$codigo);
    $marcas = implode(',', array_fill(0, count($variantes), '?'));
    $quedan = (int)valor("SELECT COUNT(DISTINCT producto_id) FROM codigos WHERE codigo IN ($marcas)", $variantes);
    if ($quedan <= 1) q("UPDATE codigos SET compartido = 0 WHERE codigo IN ($marcas)", $variantes);
    return (string)$codigo;
}

/* ---------- Alta y edición de productos ---------- */

/** Nombre de un valor de catálogo o de una ubicación, para la bitácora. */
function nombre_catalogo(?int $id): ?string
{
    return $id ? valor('SELECT valor FROM catalogo WHERE id = ?', [$id]) : null;
}

function nombre_ubicacion(?int $id): ?string
{
    if (!$id) return null;
    $u = fila('SELECT piso, seccion FROM ubicaciones WHERE id = ?', [$id]);
    return $u ? texto_ubicacion($u['piso'], $u['seccion']) : null;
}

/**
 * Lee y valida los datos del formulario de producto. $actual es el producto que se edita (o null).
 */
function datos_producto_de_formulario(array $post, ?array $actual): array
{
    $nombre = trim(preg_replace('/\s+/u', ' ', (string)($post['nombre'] ?? '')));
    if ($nombre === '') throw new RuntimeException('El nombre es obligatorio.');
    if (mb_strlen($nombre) > 255) throw new RuntimeException('El nombre es muy largo (máximo 255 caracteres).');
    $sku = limpiar_codigo((string)($post['sku'] ?? ''));
    $min_txt = trim((string)($post['stock_min'] ?? ''));
    if ($min_txt !== '' && (!is_numeric($min_txt) || (int)$min_txt < 0)) throw new RuntimeException('El aviso de mínimo debe ser un número de 0 en adelante.');
    $min = $min_txt === '' ? null : (int)$min_txt;
    // La submarca es opcional y siempre de su marca; si solo se eligió la submarca, la marca sale de ella.
    [$marca_id, $submarca_id] = cuadrar_marca_submarca(
        id_catalogo_valido($post['marca_id'] ?? '', 'marca', $actual ? (int)$actual['marca_id'] : null),
        id_catalogo_valido($post['submarca_id'] ?? '', 'submarca', $actual ? (int)($actual['submarca_id'] ?? 0) : null));
    return [
        'nombre' => $nombre,
        'sku' => $sku === '' ? null : $sku,
        'marca_id' => $marca_id,
        'submarca_id' => $submarca_id,
        'color_id' => id_catalogo_valido($post['color_id'] ?? '', 'color', $actual ? (int)$actual['color_id'] : null),
        'tipo_id' => id_catalogo_valido($post['tipo_id'] ?? '', 'tipo', $actual ? (int)$actual['tipo_id'] : null),
        'ubicacion_id' => id_ubicacion_valido($post['ubicacion_id'] ?? '', $actual ? (int)$actual['ubicacion_id'] : null),
        'stock_min' => $min === 0 ? null : $min,
        'es_kit' => !empty($post['es_kit']) ? 1 : 0,
        'activo' => $actual ? (!empty($post['activo']) ? 1 : 0) : 1,
        // Los proveedores ya no se usan: se conserva el que tenía (nunca se pide ni se cambia).
        'proveedor_id' => $actual && $actual['proveedor_id'] ? (int)$actual['proveedor_id'] : null,
        // Costo y precio solo los cambia quien tiene el permiso; para los demás se conservan.
        'costo' => puede('costos') ? dinero_de_formulario($post['costo'] ?? '', 'Costo') : ($actual['costo'] ?? null),
        'precio' => puede('costos') ? dinero_de_formulario($post['precio'] ?? '', 'Precio') : ($actual['precio'] ?? null),
        'colchon_global' => max(0, min(100000, entero($post['colchon_global'] ?? ($actual['colchon_global'] ?? 0)))),
    ];
}

/** Revisa que el SKU no lo use otro producto, ni como SKU ni como código. */
function validar_sku(?string $sku, ?int $producto_id): void
{
    if ($sku === null) return;
    $duenos = duenos_de_codigo($sku, $producto_id);
    if ($duenos) throw new RuntimeException("El SKU $sku ya lo usa " . nombres_duenos($duenos) . '.');
}

/**
 * Da de alta un producto con sus códigos en una sola transacción. Nace con stock 0:
 * la existencia solo entra por Entradas. Regresa el id.
 *   $codigos: ['upc' => '...', 'otros' => ['...'], 'interno' => bool, 'compartir' => bool]
 */
function alta_producto(array $d, array $codigos): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        validar_sku($d['sku'], null);
        [$d['marca_id'], $d['submarca_id']] = cuadrar_marca_submarca($d['marca_id'] ? (int)$d['marca_id'] : null, !empty($d['submarca_id']) ? (int)$d['submarca_id'] : null);
        q('INSERT INTO productos (sku, nombre, marca_id, submarca_id, color_id, tipo_id, ubicacion_id, proveedor_id, stock_min, costo, precio, colchon_global, es_kit, activo) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1)',
            [$d['sku'], $d['nombre'], $d['marca_id'], $d['submarca_id'], $d['color_id'], $d['tipo_id'], $d['ubicacion_id'], $d['proveedor_id'], $d['stock_min'], $d['costo'], $d['precio'], $d['colchon_global'], $d['es_kit']]);
        $id = (int)$pdo->lastInsertId();
        $agregados = [];
        $upc = normalizar_upc($codigos['upc'] ?? '');
        if ($upc !== '') $agregados[] = agregar_codigo($id, $upc, 'upc', !empty($codigos['compartir']));
        foreach (array_slice((array)($codigos['otros'] ?? []), 0, 30) as $otro) {
            $otro = normalizar_upc((string)$otro);
            if ($otro === '' || in_array($otro, $agregados, true)) continue;
            $agregados[] = agregar_codigo($id, $otro, 'otro', !empty($codigos['compartir']));
        }
        if (!$agregados && $d['sku'] === null && !empty($codigos['interno'])) {
            $agregados[] = asignar_codigo_interno($id);
        }
        $u = usuario();
        bitacora('producto_alta', $u['nombre'] . ' dio de alta "' . $d['nombre'] . '"'
            . ($d['sku'] ? ' (SKU ' . $d['sku'] . ')' : '')
            . ($agregados ? ' con código ' . implode(', ', $agregados) : ' sin código'), 'producto', $id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $id;
}

/** Guarda los cambios de un producto y deja en la bitácora el antes y el después. */
function editar_producto(array $p, array $d): void
{
    $id = (int)$p['id'];
    if ($d['es_kit'] && !$p['es_kit'] && (int)$p['stock'] !== 0) {
        throw new RuntimeException('No se puede convertir en kit: tiene ' . (int)$p['stock'] . ' piezas en existencia. Un kit no tiene stock propio.');
    }
    // Quien no manda la submarca (la API, por ejemplo) la conserva, salvo que cambie la marca: entonces se quita.
    if (!array_key_exists('submarca_id', $d)) $d['submarca_id'] = (int)$d['marca_id'] === (int)$p['marca_id'] ? ($p['submarca_id'] ? (int)$p['submarca_id'] : null) : null;
    [$d['marca_id'], $d['submarca_id']] = cuadrar_marca_submarca($d['marca_id'] ? (int)$d['marca_id'] : null, $d['submarca_id'] ? (int)$d['submarca_id'] : null);
    $cambios = [];
    if ($p['nombre'] !== $d['nombre']) $cambios[] = 'nombre ' . antes_despues($p['nombre'], $d['nombre']);
    if ((string)$p['sku'] !== (string)$d['sku']) $cambios[] = 'SKU ' . antes_despues($p['sku'], $d['sku']);
    foreach (['marca_id' => 'marca', 'submarca_id' => 'submarca', 'color_id' => 'color', 'tipo_id' => 'tipo'] as $col => $txt) {
        if ((int)$p[$col] !== (int)$d[$col]) $cambios[] = "$txt " . antes_despues(nombre_catalogo((int)$p[$col] ?: null), nombre_catalogo($d[$col]));
    }
    if ((int)$p['ubicacion_id'] !== (int)$d['ubicacion_id']) {
        $cambios[] = 'ubicación ' . antes_despues(nombre_ubicacion((int)$p['ubicacion_id'] ?: null), nombre_ubicacion($d['ubicacion_id']));
    }
    if ((int)$p['stock_min'] !== (int)$d['stock_min']) {
        $cambios[] = 'mínimo ' . antes_despues($p['stock_min'] ? (int)$p['stock_min'] : 'sin aviso', $d['stock_min'] ?? 'sin aviso');
    }
    if ((string)$p['costo'] !== (string)$d['costo']) $cambios[] = 'costo ' . antes_despues($p['costo'], $d['costo']);
    if ((string)$p['precio'] !== (string)$d['precio']) $cambios[] = 'precio ' . antes_despues($p['precio'], $d['precio']);
    if ((int)$p['colchon_global'] !== $d['colchon_global']) $cambios[] = 'colchón para publicaciones ' . antes_despues((int)$p['colchon_global'], $d['colchon_global']);
    if ((int)$p['es_kit'] !== $d['es_kit']) $cambios[] = $d['es_kit'] ? 'ahora es kit' : 'ya no es kit';
    if ((int)$p['activo'] !== $d['activo']) $cambios[] = $d['activo'] ? 'lo reactivó' : 'lo desactivó';
    if (!$cambios) return;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        validar_sku($d['sku'], $id);
        q('UPDATE productos SET sku=?, nombre=?, marca_id=?, submarca_id=?, color_id=?, tipo_id=?, ubicacion_id=?, proveedor_id=?, stock_min=?, costo=?, precio=?, colchon_global=?, es_kit=?, activo=? WHERE id=?',
            [$d['sku'], $d['nombre'], $d['marca_id'], $d['submarca_id'], $d['color_id'], $d['tipo_id'], $d['ubicacion_id'], $d['proveedor_id'], $d['stock_min'], $d['costo'], $d['precio'], $d['colchon_global'], $d['es_kit'], $d['activo'], $id]);
        encolar_stock([$id]);
        bitacora('producto_cambio', usuario()['nombre'] . ' cambió "' . $p['nombre'] . '": ' . implode('; ', $cambios), 'producto', $id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/* ---------- Movimientos ---------- */

/** UUID que manda el navegador (id_cliente) si tiene formato válido; si no, null. */
function id_cliente_valido($v): ?string
{
    $v = is_string($v) ? strtolower(trim($v)) : '';
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v) ? $v : null;
}

/**
 * Lo que ya se registró con ese id_cliente (doble toque o mala señal). El id_cliente se guarda
 * en el primer renglón del envío; también se regresan los renglones ligados a él (el dañado
 * de una devolución en mal estado). Cada renglón trae 'repetido' => true.
 */
function movimientos_de_cliente(string $id_cliente): array
{
    $primero = fila('SELECT * FROM movimientos WHERE id_cliente = ?', [$id_cliente]);
    if (!$primero) return [];
    $rows = array_merge([$primero], filas("SELECT * FROM movimientos WHERE origen_id = ? AND tipo = 'danado' ORDER BY id", [(int)$primero['id']]));
    return array_map(fn($m) => [
        'id' => (int)$m['id'], 'producto_id' => (int)$m['producto_id'], 'tipo' => $m['tipo'],
        'cantidad' => (int)$m['cantidad'], 'stock_antes' => (int)$m['stock_antes'],
        'stock_despues' => (int)$m['stock_despues'], 'repetido' => true,
    ], $rows);
}

/**
 * Registra uno o varios movimientos en UNA transacción (todo o nada) y actualiza el stock.
 * Cada operación: ['producto_id', 'tipo', 'cantidad', y opcionales 'referencia', 'nota', 'motivo',
 *                  'origen_id', 'ligar_anterior' (bool), 'por_cancelacion' (bool), 'venta_id']
 *  - entrada / devolucion: piezas que entran
 *  - salida / danado: piezas que salen
 *  - ajuste: cantidad es el CONTEO FÍSICO; la app calcula la diferencia. Con diferencia exige motivo;
 *    con diferencia 0 se guarda igual (conteo sin diferencia: deja constancia de que se contó).
 * Un kit no tiene stock: su salida, devolución o dañado se aplica a cada pieza.
 * 'ligar_anterior' liga cada renglón con el de la operación anterior del mismo producto (origen_id):
 * así una devolución en mal estado deja devolucion (+N) y danado (−N) ligados.
 * La existencia nunca queda negativa: si no alcanza, se cancela todo ("No hay suficientes piezas").
 * $id_cliente: si ese envío ya se registró, regresa lo anterior sin duplicar.
 * Si ya hay una transacción abierta se suma a ella y no evalúa alertas: quien la abrió llama a
 * evaluar_alertas_de() después de su commit.
 */
function registrar_movimientos(array $operaciones, ?int $usuario_id, ?string $id_cliente = null): array
{
    if ($id_cliente !== null && ($previos = movimientos_de_cliente($id_cliente))) return $previos;

    // Validar todo y expandir kits antes de abrir la transacción.
    $partes = [];
    foreach ($operaciones as $i => $op) {
        $tipo = (string)($op['tipo'] ?? '');
        $cantidad = (int)($op['cantidad'] ?? 0);
        if (!isset(TIPOS_MOVIMIENTO[$tipo])) throw new InvalidArgumentException('Tipo de movimiento no válido.');
        if ($tipo !== 'ajuste' && $cantidad <= 0) throw new InvalidArgumentException('La cantidad debe ser mayor a 0.');
        if ($tipo === 'ajuste' && $cantidad < 0) throw new InvalidArgumentException('El conteo no puede ser negativo.');
        $motivo = mb_substr(trim((string)($op['motivo'] ?? '')), 0, 255);
        if ($tipo === 'danado' && $motivo === '') throw new InvalidArgumentException('Escribe el motivo del dañado.');

        $pid = (int)($op['producto_id'] ?? 0);
        $p = producto($pid);
        if (!$p || !$p['activo']) throw new RuntimeException('Producto no encontrado.');
        // kit_id explícito: la pieza salió como parte de un kit vendido (salida de una venta).
        $piezas = [[$pid, $cantidad, !empty($op['kit_id']) ? (int)$op['kit_id'] : null]];
        if ($p['es_kit']) {
            if ($tipo === 'ajuste' || $tipo === 'entrada') {
                throw new RuntimeException('Un kit no tiene existencia propia: registra la entrada o el conteo de cada pieza.');
            }
            $k = piezas_kit($pid);
            if (!$k) throw new RuntimeException('Este kit no tiene piezas registradas.');
            $piezas = array_map(fn($x) => [(int)$x['pieza_id'], $cantidad * (int)$x['cantidad'], $pid], $k);
        }
        foreach ($piezas as [$pieza_id, $cant, $kit_id]) {
            $partes[] = [
                'producto_id' => $pieza_id, 'tipo' => $tipo, 'cantidad' => $cant, 'kit_id' => $kit_id,
                'referencia' => mb_substr(trim((string)($op['referencia'] ?? '')), 0, 120) ?: null,
                'nota' => mb_substr(trim((string)($op['nota'] ?? '')), 0, 255) ?: null,
                'motivo' => $motivo !== '' ? $motivo : null,
                'origen_id' => !empty($op['origen_id']) ? (int)$op['origen_id'] : null,
                'ligar_anterior' => !empty($op['ligar_anterior']),
                'por_cancelacion' => !empty($op['por_cancelacion']) ? 1 : 0,
                'venta_id' => !empty($op['venta_id']) ? (int)$op['venta_id'] : null,
                'orden_compra_id' => !empty($op['orden_compra_id']) ? (int)$op['orden_compra_id'] : null,
                'conteo_id' => !empty($op['conteo_id']) ? (int)$op['conteo_id'] : null,
                'envio_full_id' => !empty($op['envio_full_id']) ? (int)$op['envio_full_id'] : null,
                'cuenta_ml_id' => !empty($op['cuenta_ml_id']) ? (int)$op['cuenta_ml_id'] : null,
                'proveedor_id' => !empty($op['proveedor_id']) ? (int)$op['proveedor_id'] : null,
                'costo_unitario' => isset($op['costo_unitario']) && $op['costo_unitario'] !== null ? (string)$op['costo_unitario'] : null,
            ];
        }
    }
    if (!$partes) throw new InvalidArgumentException('No hay nada que registrar.');

    $pdo = db();
    $propia = !$pdo->inTransaction();
    if ($propia) $pdo->beginTransaction();
    $creados = [];
    $ultimo = []; // producto_id => id del último renglón creado, para 'ligar_anterior'
    try {
        foreach ($partes as $n => $x) {
            $f = fila('SELECT stock, nombre FROM productos WHERE id = ? FOR UPDATE', [$x['producto_id']]);
            $actual = (int)$f['stock'];
            $delta = match ($x['tipo']) {
                'entrada', 'devolucion', 'retorno_full' => $x['cantidad'],
                'salida', 'danado', 'envio_full' => -$x['cantidad'],
                'ajuste' => $x['cantidad'] - $actual,
            };
            $nuevo = $actual + $delta;
            if ($nuevo < 0) {
                throw new RuntimeException(sprintf('No hay suficientes piezas de %s: hay %d, se piden %d.', $f['nombre'], $actual, -$delta));
            }
            if ($x['tipo'] === 'ajuste' && $delta !== 0 && $x['motivo'] === null) {
                throw new RuntimeException(sprintf('Escribe el motivo de la corrección de %s: el sistema dice %d y contaste %d.', $f['nombre'], $actual, $x['cantidad']));
            }
            $origen = $x['ligar_anterior'] ? ($ultimo[$x['producto_id']] ?? null) : $x['origen_id'];
            q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $x['producto_id']]);
            q(
                'INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, referencia, nota, motivo,
                                          kit_id, origen_id, usuario_id, id_cliente, por_cancelacion, venta_id,
                                          orden_compra_id, conteo_id, envio_full_id, cuenta_ml_id, proveedor_id, costo_unitario)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$x['producto_id'], $x['tipo'], $delta, $actual, $nuevo, $x['referencia'], $x['nota'], $x['motivo'],
                 $x['kit_id'], $origen, $usuario_id, $n === 0 ? $id_cliente : null, $x['por_cancelacion'], $x['venta_id'],
                 $x['orden_compra_id'], $x['conteo_id'], $x['envio_full_id'], $x['cuenta_ml_id'], $x['proveedor_id'], $x['costo_unitario']]
            );
            $id = (int)$pdo->lastInsertId();
            $ultimo[$x['producto_id']] = $id;
            if ($x['tipo'] === 'ajuste' && $delta !== 0) {
                bitacora('correccion', usuario_nombre((int)$usuario_id) . " corrigió la existencia de \"{$f['nombre']}\" de $actual a $nuevo. Motivo: {$x['motivo']}",
                    'producto', (int)$x['producto_id'], $usuario_id);
            }
            $creados[] = [
                'id' => $id, 'producto_id' => $x['producto_id'], 'tipo' => $x['tipo'],
                'cantidad' => $delta, 'stock_antes' => $actual, 'stock_despues' => $nuevo,
            ];
        }
        // Mismo commit que el movimiento: el disponible publicado se actualiza en segundos.
        encolar_stock(array_column($creados, 'producto_id'));
        if ($propia) $pdo->commit();
    } catch (Throwable $ex) {
        if ($propia) {
            $pdo->rollBack();
            // Dos envíos iguales al mismo tiempo: el segundo choca con el UNIQUE de id_cliente.
            if ($id_cliente !== null && es_duplicado($ex) && ($previos = movimientos_de_cliente($id_cliente))) return $previos;
        }
        throw $ex;
    }
    if ($propia) evaluar_alertas_de($creados);
    return $creados;
}

/** Un solo movimiento (ver registrar_movimientos). $extra: motivo, origen_id, id_cliente… */
function registrar_movimiento(int $producto_id, string $tipo, int $cantidad, ?string $referencia, ?string $nota, ?int $usuario_id, array $extra = []): array
{
    $op = ['producto_id' => $producto_id, 'tipo' => $tipo, 'cantidad' => $cantidad, 'referencia' => $referencia, 'nota' => $nota] + $extra;
    return registrar_movimientos([$op], $usuario_id, $extra['id_cliente'] ?? null);
}

/** ¿El error es una llave única repetida (MySQL/MariaDB 1062)? */
function es_duplicado(Throwable $ex): bool
{
    return $ex instanceof PDOException && (int)($ex->errorInfo[1] ?? 0) === 1062;
}

/** Revisa las alertas de los movimientos ya guardados. Una falla aquí nunca tumba el movimiento. */
function evaluar_alertas_de(array $creados): void
{
    foreach ($creados as $m) {
        if (!empty($m['repetido'])) continue;
        try {
            evaluar_alertas_por_movimiento($m);
        } catch (Throwable $ex) {
            error_log('Alertas: ' . $ex->getMessage());
        }
    }
}

/* ---------- Dañados ---------- */

/** Piezas de un dañado que ya se recuperaron (entradas ligadas que no se deshicieron). */
function recuperado_de(int $danado_id): int
{
    return (int)valor(
        "SELECT COALESCE(SUM(e.cantidad), 0) FROM movimientos e
          WHERE e.origen_id = ? AND e.tipo = 'entrada' AND e.revierte_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM movimientos r WHERE r.revierte_id = e.id)",
        [$danado_id]
    );
}

/**
 * Agrega 'por_recuperar' (piezas que aún se pueden recuperar) a los dañados de una página.
 * Una sola consulta. Los demás renglones quedan con 0.
 */
function marcar_recuperables(array $movs): array
{
    $ids = [];
    foreach ($movs as $m) {
        if ($m['tipo'] === 'danado' && (int)$m['cantidad'] < 0 && empty($m['revierte_id']) && empty($m['revertido'])) $ids[] = (int)$m['id'];
    }
    $rec = [];
    if ($ids) {
        foreach (filas(
            "SELECT e.origen_id, SUM(e.cantidad) n FROM movimientos e
              WHERE e.origen_id IN (" . implode(',', $ids) . ") AND e.tipo = 'entrada' AND e.revierte_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM movimientos r WHERE r.revierte_id = e.id)
              GROUP BY e.origen_id") as $r) {
            $rec[(int)$r['origen_id']] = (int)$r['n'];
        }
    }
    foreach ($movs as &$m) {
        $m['por_recuperar'] = in_array((int)$m['id'], $ids, true) ? max(0, -(int)$m['cantidad'] - ($rec[(int)$m['id']] ?? 0)) : 0;
    }
    return $movs;
}

/**
 * "Recuperar" un dañado (reparado o cambiado): entrada de $cantidad piezas
 * con la nota "Recuperado del dañado #id", ligada al dañado. No se recupera más de lo que se dañó.
 */
function recuperar_danado(int $danado_id, int $cantidad, int $usuario_id, ?string $id_cliente = null): array
{
    if ($id_cliente !== null && ($previos = movimientos_de_cliente($id_cliente))) return $previos;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $d = fila('SELECT * FROM movimientos WHERE id = ?', [$danado_id]);
        if (!$d || $d['tipo'] !== 'danado' || (int)$d['cantidad'] >= 0 || $d['revierte_id']) throw new RuntimeException('Ese movimiento no es un dañado.');
        // Bloquea el producto: dos personas recuperando el mismo dañado no pasan del total.
        valor('SELECT stock FROM productos WHERE id = ? FOR UPDATE', [$d['producto_id']]);
        if (valor('SELECT id FROM movimientos WHERE revierte_id = ?', [$danado_id])) throw new RuntimeException('Ese dañado se deshizo: ya no hay nada que recuperar.');
        $quedan = -(int)$d['cantidad'] - recuperado_de($danado_id);
        if ($quedan <= 0) throw new RuntimeException('Ese dañado ya se recuperó completo.');
        if ($cantidad < 1 || $cantidad > $quedan) throw new RuntimeException("De ese dañado quedan $quedan piezas por recuperar.");
        $creados = registrar_movimientos([[
            'producto_id' => (int)$d['producto_id'], 'tipo' => 'entrada', 'cantidad' => $cantidad,
            'referencia' => $d['referencia'], 'nota' => 'Recuperado del dañado #' . $danado_id, 'origen_id' => $danado_id,
        ]], $usuario_id, $id_cliente);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        if ($id_cliente !== null && es_duplicado($ex) && ($previos = movimientos_de_cliente($id_cliente))) return $previos;
        throw $ex;
    }
    evaluar_alertas_de($creados);
    return $creados;
}

/**
 * Deshace un movimiento creando el movimiento contrario (nunca se borra nada).
 * No se deshace si de él depende otro que sigue vigente (el dañado de una devolución en mal
 * estado, o la recuperación de un dañado): primero se deshace ese. La existencia no queda negativa.
 */
function deshacer_movimiento(int $mov_id, array $usuario): array
{
    $m = fila('SELECT * FROM movimientos WHERE id = ?', [$mov_id]);
    if (!$m) throw new RuntimeException('Movimiento no encontrado.');
    if ($m['revierte_id']) throw new RuntimeException('Ese movimiento ya es una reversa.');
    if ($m['venta_id'] && ($m['tipo'] === 'salida' || $m['por_cancelacion'])) throw new RuntimeException('La salida de una venta y su cancelación no se deshacen: si la venta no debía salir, un administrador la cancela.');
    if ($m['envio_full_id']) throw new RuntimeException('La salida de un envío a Full no se deshace aquí.');
    $minutos = (time() - strtotime($m['creado'])) / 60;
    if ($usuario['rol'] !== 'admin' && ($minutos > 15 || (int)$m['usuario_id'] !== (int)$usuario['id'])) {
        throw new RuntimeException('Solo puedes deshacer tus propios movimientos de los últimos 15 minutos. Pide ayuda a un administrador.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $f = fila('SELECT stock, nombre FROM productos WHERE id = ? FOR UPDATE', [$m['producto_id']]);
        // Ya con el producto bloqueado: dos clics a "Deshacer" no generan dos reversas.
        if (valor('SELECT id FROM movimientos WHERE revierte_id = ?', [$mov_id])) throw new RuntimeException('Ese movimiento ya se deshizo.');
        $hijo = valor(
            'SELECT o.id FROM movimientos o
              WHERE o.origen_id = ? AND o.revierte_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM movimientos r WHERE r.revierte_id = o.id)
              LIMIT 1',
            [$mov_id]
        );
        if ($hijo) throw new RuntimeException("Primero deshaz el movimiento #$hijo, que depende de este.");
        $actual = (int)$f['stock'];
        $delta = -(int)$m['cantidad'];
        $nuevo = $actual + $delta;
        if ($nuevo < 0) {
            throw new RuntimeException(sprintf('No se puede deshacer: no hay suficientes piezas de %s (hay %d, se quitarían %d).', $f['nombre'], $actual, -$delta));
        }
        q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $m['producto_id']]);
        q(
            'INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, referencia, nota, kit_id, revierte_id, usuario_id, orden_compra_id, cuenta_ml_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$m['producto_id'], $m['tipo'], $delta, $actual, $nuevo, $m['referencia'], 'Deshace el movimiento #' . $mov_id, $m['kit_id'], $mov_id, $usuario['id'], $m['orden_compra_id'], $m['cuenta_ml_id'] ?? null]
        );
        // La entrada de una orden de compra se deshizo: la orden vuelve a "recibida parcial" o "enviada".
        if ($m['orden_compra_id']) actualizar_estado_orden((int)$m['orden_compra_id']);
        encolar_stock([(int)$m['producto_id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return ['producto_id' => (int)$m['producto_id'], 'stock' => $nuevo];
}

/**
 * Venta neta (salidas menos devoluciones) en los últimos $dias días.
 */
function venta_neta(int $producto_id, int $dias): int
{
    return (int)valor(
        "SELECT COALESCE(-SUM(cantidad), 0) FROM movimientos
          WHERE producto_id = ? AND tipo IN ('salida','devolucion') AND creado >= NOW() - INTERVAL ? DAY",
        [$producto_id, $dias]
    );
}

/**
 * Ritmo de venta de un producto: promedio diario normal, ritmo de la última semana,
 * cuántos días le alcanza el stock y el stock mínimo sugerido.
 */
function ritmo_venta(int $producto_id, ?int $stock = null): array
{
    $dias_hist = max(14, (int)ajuste_app('dias_historial', 60));
    $dias_reab = max(1, (int)ajuste_app('dias_reabasto', 30));
    $v7 = max(0, venta_neta($producto_id, 7));
    $vh = max(0, venta_neta($producto_id, $dias_hist));
    $prom_hist = $vh / $dias_hist;
    $prom_7 = $v7 / 7;
    if ($stock === null) $stock = (int)valor('SELECT stock FROM productos WHERE id = ?', [$producto_id]);
    $ritmo = max($prom_7, $prom_hist);
    return [
        'venta_7' => $v7,
        'venta_hist' => $vh,
        'dias_hist' => $dias_hist,
        'prom_diario' => $prom_hist,
        'prom_diario_7' => $prom_7,
        'veces_normal' => $prom_hist > 0 ? $prom_7 / $prom_hist : ($v7 > 0 ? INF : 0),
        'dias_alcanza' => $ritmo > 0 ? $stock / $ritmo : null,
        'sugerido' => (int)ceil($prom_hist * $dias_reab * 1.2), // 20% extra de seguridad
    ];
}

/**
 * Genera un código interno para productos sin UPC (Code 128, lo leen todos los lectores).
 */
function asignar_codigo_interno(int $producto_id): string
{
    $existe = valor("SELECT codigo FROM codigos WHERE producto_id = ? AND tipo = 'interno'", [$producto_id]);
    if ($existe) return $existe;
    $codigo = 'XC' . str_pad((string)$producto_id, 7, '0', STR_PAD_LEFT);
    q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?, ?, 'interno')", [$producto_id, $codigo]);
    return $codigo;
}
