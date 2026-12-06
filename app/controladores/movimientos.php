<?php
declare(strict_types=1);

/* ---------- Entradas, Devoluciones y Dañados (5.3, 5.5, 5.6) ----------
   Las tres pantallas comparten vista (movimientos.php) y script (assets/movimientos.js):
   escanear o buscar → producto → cantidad y datos → registrar, y abajo la tabla del tipo. */

const PANTALLAS_MOVIMIENTO = [
    'entradas' => [
        'tipo' => 'entrada', 'permiso' => 'entrada', 'titulo' => 'Entradas',
        'proposito' => 'Registra la mercancía que llega a la bodega; la existencia aumenta sola.',
        'boton' => 'Registrar entrada', 'tabla' => 'Entradas recientes',
    ],
    'devoluciones' => [
        'tipo' => 'devolucion', 'permiso' => 'devolucion', 'titulo' => 'Devoluciones',
        'proposito' => 'Producto que regresa un cliente: vuelve al inventario y queda en el historial como devolución.',
        'boton' => 'Registrar devolución', 'tabla' => 'Devoluciones recientes',
    ],
    'danados' => [
        'tipo' => 'danado', 'permiso' => 'danado', 'titulo' => 'Dañados',
        'proposito' => 'Las piezas dañadas se descuentan de lo disponible y quedan listadas aquí.',
        'boton' => 'Registrar dañado', 'tabla' => 'Dañados',
    ],
];

function pagina_entradas(string $metodo): void { pantalla_movimientos('entradas'); }
function pagina_devoluciones(string $metodo): void { pantalla_movimientos('devoluciones'); }
function pagina_danados(string $metodo): void { pantalla_movimientos('danados'); }

/** WHERE de la tabla de una pantalla: tipo, fechas y búsqueda. */
function filtros_pantalla_movimientos(string $tipo): array
{
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-30 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    $w = ['m.tipo = ?', 'm.creado >= ?', 'm.creado <= ?'];
    $par = [$tipo, $desde . ' 00:00:00', $hasta . ' 23:59:59'];
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $like = patron_like($q);
        $w[] = '(p.nombre LIKE ? OR p.sku LIKE ? OR m.referencia LIKE ? OR m.motivo LIKE ?
                 OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo LIKE ?))';
        array_push($par, $like, $like, $like, $like, $like);
    }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pantalla_movimientos(string $clave): void
{
    $cfg = PANTALLAS_MOVIMIENTO[$clave];
    exigir($cfg['permiso']);
    [$w, $par, $desde, $hasta] = filtros_pantalla_movimientos($cfg['tipo']);
    $pg = paginar(
        "SELECT COUNT(*) FROM movimientos m JOIN productos p ON p.id = m.producto_id WHERE $w",
        sql_movimientos() . " WHERE $w ORDER BY m.id DESC",
        $par,
        15
    );
    $movs = marcar_revertidos($pg['filas']);
    $recuperar = $clave === 'danados';
    if ($recuperar) $movs = marcar_recuperables($movs);
    $tabla = [
        'movimientos' => $movs, 'deshacer' => true, 'recuperar' => $recuperar,
        'vacio_titulo' => 'Sin movimientos.', 'vacio_texto' => 'Todavía no hay registros en ese periodo.',
    ];

    // Después de registrar, la pantalla pide solo la tabla para refrescarla sin recargar.
    if (($_GET['parcial'] ?? '') === '1') {
        header('Content-Type: text/html; charset=utf-8');
        parcial('tabla_movimientos', $tabla);
        parcial('paginacion', ['pg' => $pg]);
        exit;
    }

    // Producto ya elegido (regreso del alta de producto nuevo).
    $elegido = null;
    $pid = entero($_GET['producto'] ?? 0);
    if ($pid && ($p = producto($pid)) && $p['activo']) $elegido = api_producto($p);

    $es_entrada = $clave === 'entradas';
    $ordenes = $es_entrada ? ordenes_para_recibir() : [];
    $orden_elegida = entero($_GET['orden'] ?? 0);
    vista('movimientos', [
        'ordenes' => $ordenes,
        'orden_elegida' => isset($ordenes[$orden_elegida]) ? $orden_elegida : 0,
        'proveedores' => $es_entrada ? opciones_proveedores() : [],
        'ver_costos' => $es_entrada && puede('costos'),
        'titulo' => $cfg['titulo'],
        'clave' => $clave,
        'cfg' => $cfg,
        'tabla' => $tabla,
        'pg' => $pg,
        'desde' => $desde,
        'hasta' => $hasta,
        'elegido' => $elegido,
    ]);
}

/** Motivo de un dañado a partir del formulario: uno de MOTIVOS_DANADO; "Otro" exige el detalle. */
function motivo_danado_de_formulario(array $post): string
{
    $motivo = (string)($post['motivo'] ?? '');
    $detalle = mb_substr(trim((string)($post['detalle'] ?? '')), 0, 200);
    if (!in_array($motivo, MOTIVOS_DANADO, true)) throw new InvalidArgumentException('Elige el motivo del dañado.');
    if ($motivo === 'Otro') {
        if ($detalle === '') throw new InvalidArgumentException('Escribe qué le pasó a la pieza.');
        return $detalle;
    }
    return $detalle !== '' ? "$motivo: $detalle" : $motivo;
}

/**
 * POST ?p=api_registrar · pantalla, producto_id, cantidad, referencia, id_cliente
 *   devoluciones: estado (bueno|danado) y, si llegó dañada, motivo y detalle
 *   danados: motivo y detalle
 */
function pagina_api_registrar(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    $clave = (string)($_POST['pantalla'] ?? '');
    $cfg = PANTALLAS_MOVIMIENTO[$clave] ?? null;
    if (!$cfg || !puede($cfg['permiso'])) json_respuesta(['error' => 'Tu rol no puede hacer este movimiento.'], 403);

    $pid = entero($_POST['producto_id'] ?? 0);
    $cantidad = entero($_POST['cantidad'] ?? 0);
    $referencia = mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120);
    $id_cliente = id_cliente_valido($_POST['id_cliente'] ?? null);
    try {
        if ($cantidad < 1) throw new InvalidArgumentException('La cantidad debe ser 1 o más.');
        if ($cantidad > 100000) throw new InvalidArgumentException('Revisa la cantidad: es demasiado grande.');
        $op = ['producto_id' => $pid, 'tipo' => $cfg['tipo'], 'cantidad' => $cantidad, 'referencia' => $referencia];
        // Devolución con folio o número de venta del sistema: se liga y no se devuelve más de lo que salió.
        if ($clave === 'devoluciones' && ($venta = venta_por_referencia($referencia))) {
            validar_devolucion_de_venta($venta, $pid, $cantidad);
            $op['venta_id'] = (int)$venta['id'];
            $op['referencia'] = $venta['folio'];
        }
        $ops = [$op];
        if ($clave === 'danados') {
            $ops[0]['motivo'] = motivo_danado_de_formulario($_POST);
        } elseif ($clave === 'devoluciones' && ($_POST['estado'] ?? 'bueno') === 'danado') {
            // Llegó dañada: entra como devolución y sale como dañado, ligados. El disponible no se infla.
            $motivo = motivo_danado_de_formulario($_POST);
            $ops[0]['nota'] = 'Llegó dañado';
            $ops[] = ['producto_id' => $pid, 'tipo' => 'danado', 'cantidad' => $cantidad, 'referencia' => $ops[0]['referencia'],
                      'motivo' => $motivo, 'nota' => 'De una devolución', 'ligar_anterior' => true, 'venta_id' => $ops[0]['venta_id'] ?? null];
        }
        if ($clave === 'entradas') {
            $movs = registrar_entrada($ops[0], $_POST, $id_cliente);
        } else {
            $movs = registrar_movimientos($ops, (int)usuario()['id'], $id_cliente);
        }
        json_respuesta(['ok' => true, 'repetido' => !empty($movs[0]['repetido']), 'movimientos' => movimientos_para_api($movs)]);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}

/**
 * Entrada con datos opcionales: orden_compra_id (recibir una orden), proveedor_id y costo.
 * Con orden: la orden se bloquea, se revisa que el producto venga en ella y que no se reciba de más,
 * y la orden pasa sola a "recibida en parte" o "recibida". El proveedor y el costo salen de la orden.
 */
function registrar_entrada(array $op, array $post, ?string $id_cliente): array
{
    if ($id_cliente !== null && ($previos = movimientos_de_cliente($id_cliente))) return $previos;
    $orden_id = entero($post['orden_compra_id'] ?? 0);
    $uid = (int)usuario()['id'];
    if (!$orden_id) {
        $op['proveedor_id'] = id_lista_valido($post['proveedor_id'] ?? '', 'proveedor', null, false, 'un proveedor');
        if (puede('costos')) $op['costo_unitario'] = dinero_de_formulario($post['costo'] ?? '', 'Costo por pieza');
        return registrar_movimientos([$op], $uid, $id_cliente);
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $o = validar_entrada_de_orden($orden_id, (int)$op['producto_id'], (int)$op['cantidad']);
        $op['orden_compra_id'] = $orden_id;
        $op['proveedor_id'] = $o['proveedor_id'];
        $op['costo_unitario'] = $o['costo_unitario'];
        if (($op['referencia'] ?? '') === '') $op['referencia'] = folio_orden($orden_id);
        $movs = registrar_movimientos([$op], $uid, $id_cliente);
        actualizar_estado_orden($orden_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        // Doble envío simultáneo: el segundo choca con el UNIQUE de id_cliente.
        if ($id_cliente !== null && es_duplicado($ex) && ($previos = movimientos_de_cliente($id_cliente))) return $previos;
        throw $ex;
    }
    evaluar_alertas_de($movs);
    return $movs;
}

/** POST ?p=api_recuperar · id (del dañado), cantidad, id_cliente */
function pagina_api_recuperar(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    if (!puede('danado')) json_respuesta(['error' => 'Tu rol no puede recuperar dañados.'], 403);
    try {
        $movs = recuperar_danado(entero($_POST['id'] ?? 0), entero($_POST['cantidad'] ?? 0), (int)usuario()['id'],
            id_cliente_valido($_POST['id_cliente'] ?? null));
        json_respuesta(['ok' => true, 'movimientos' => movimientos_para_api($movs)]);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}

/** GET ?p=api_piezas_kit&id= · piezas de un kit, para registrar su entrada pieza por pieza. */
function pagina_api_piezas_kit(string $metodo): void
{
    exigir('ver');
    $piezas = [];
    foreach (piezas_kit(entero($_GET['id'] ?? 0)) as $k) {
        $p = producto((int)$k['pieza_id']);
        if ($p && $p['activo']) $piezas[] = api_producto($p) + ['por_kit' => (int)$k['cantidad']];
    }
    json_respuesta(['piezas' => $piezas]);
}

/** GET ?p=api_venta_referencia&ref= · en Devoluciones: qué salió en esa venta y cuánto se puede devolver. */
function pagina_api_venta_referencia(string $metodo): void
{
    if (!puede('devolucion')) json_respuesta(['error' => 'Sin permiso.'], 403);
    $v = venta_por_referencia((string)($_GET['ref'] ?? ''));
    if (!$v) json_respuesta(['venta' => null]);
    $piezas = [];
    foreach (devoluciones_posibles((int)$v['id']) as $pid => $x) {
        $piezas[] = ['producto_id' => $pid, 'nombre' => $x['nombre'], 'salio' => $x['salio'], 'devuelto' => $x['devuelto']];
    }
    json_respuesta(['venta' => [
        'id' => (int)$v['id'], 'folio' => $v['folio'], 'estado' => etiqueta_estado_venta($v['estado']),
        'canal' => texto_canal_venta($v), 'fecha' => date('d/m/Y', strtotime($v['fecha_venta'])),
    ], 'piezas' => $piezas]);
}
