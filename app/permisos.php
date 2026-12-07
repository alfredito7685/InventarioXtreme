<?php
declare(strict_types=1);

// Qué puede hacer cada rol. Para cambiar permisos, edita solo esta lista.
// Cada rol ve solo lo que usa (idea 4; los perfiles definitivos están por decidirse):
//   - Administrador principal (el dueño): todo, y es el único que crea o cambia cuentas de administrador.
//     Es un administrador marcado en ajustes_app 'admin_principal' (si no hay, el admin activo más antiguo).
//   - Administrador: todo, incluido dinero, utilidad, seguridad y ajustes. Es el único que hace Ajustes de stock
//     ('ajuste') y aprueba conteos ('conteo_aprobar').
//   - Compras: ve costos y precios (transparencia: varias personas revisan que las ventas sean rentables). Sin Full.
//   - Bodega: Escanear (entrada, devolución, dañado, chequeo), surtir pedidos y Contar anaquel. Sin precios.
//     La salida manual no es suya: lo vendido sale de bodega al surtir el pedido.
//   - Paquetería: empacar y entregar pedidos. Sin Full, entradas, compras, precios ni ajustes.
//   - Full: el área de Mercado Libre Full (otra persona): Por modelo (SKU por cuenta, mínimos en Full), armar,
//     preparar y enviar envíos a Full, retornos y ligar publicaciones. Sin precios ni ajustes.
// 'costos' = ver y editar costo y precio, y las cifras en dinero de Reportes.
// 'posventa' = reclamos y devoluciones de ML (bodega revisa lo que regresa); 'preguntas' = responder preguntas de ML.
// Imprimir guías de ML va con 'ventas_empacar_despachar' (paquetería).
const PERMISOS = [
    'admin' => ['ver', 'entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'editar_producto',
                'alertas', 'reglas', 'sugeridos', 'historial', 'importar', 'usuarios', 'deshacer', 'listas', 'danado',
                'dashboard', 'ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar',
                'cuentas', 'seguridad', 'configuracion', 'integraciones', 'ligar_publicaciones',
                'full_planear', 'full_preparar', 'costos', 'conteo', 'conteo_aprobar', 'compras', 'resurtir', 'posventa', 'preguntas'],
    'compras' => ['ver', 'entrada', 'chequeo', 'editar_producto', 'alertas', 'reglas', 'sugeridos', 'historial', 'listas', 'resurtir',
                  'dashboard', 'ventas_registrar', 'ligar_publicaciones', 'costos', 'compras', 'posventa', 'preguntas'],
    'bodega' => ['ver', 'entrada', 'devolucion', 'danado', 'chequeo', 'ventas_validar', 'conteo', 'posventa'],
    'paqueteria' => ['ver', 'ventas_empacar_despachar'],
    'full' => ['ver', 'chequeo', 'alertas', 'full_planear', 'full_preparar', 'ligar_publicaciones'],
];

/** Id del administrador principal: el marcado en ajustes, o el admin activo más antiguo. */
function admin_principal_id(): int
{
    $id = (int)ajuste_app('admin_principal', 0);
    if ($id && valor("SELECT id FROM usuarios WHERE id = ? AND rol = 'admin' AND activo = 1", [$id])) return $id;
    return (int)valor("SELECT MIN(id) FROM usuarios WHERE rol = 'admin' AND activo = 1 AND usuario <> ?", [USUARIO_INTEGRACIONES]);
}

function es_admin_principal(?int $usuario_id = null): bool
{
    $usuario_id ??= (int)(usuario()['id'] ?? 0);
    return $usuario_id > 0 && $usuario_id === admin_principal_id();
}

/** Nombre del rol para mostrar: "Administrador principal" o el del rol. */
function nombre_rol(array $u): string
{
    if (($u['rol'] ?? '') === 'admin' && es_admin_principal((int)$u['id'])) return 'Administrador principal';
    return NOMBRES_ROL[$u['rol'] ?? ''] ?? (string)($u['rol'] ?? '');
}

/** ¿Tiene al menos uno de estos permisos? */
function puede_alguno(string ...$permisos): bool
{
    foreach ($permisos as $p) if (puede($p)) return true;
    return false;
}

const NOMBRES_ROL = [
    'admin' => 'Administrador',
    'compras' => 'Compras',
    'bodega' => 'Bodega',
    'paqueteria' => 'Paquetería',
    'full' => 'Full (Mercado Libre)',
];

// Tipos de movimiento que acepta registrar_movimiento() hoy.
const TIPOS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'devolucion' => 'Devolución',
    'danado' => 'Dañado',
    'ajuste' => 'Ajuste',
    'envio_full' => 'Envío a Full',      // solo desde Envíos a Full (no hay permiso con ese nombre: api_mover lo rechaza)
    'retorno_full' => 'Retorno de Full', // solo desde Envíos a Full → Retorno
];

// Motivos de un dañado (5.6). "OTRO" pide escribir el detalle. En mayúsculas, como todo lo capturado.
const MOTIVOS_DANADO = ['GOLPEADO', 'INCOMPLETO', 'DEFECTO DE FÁBRICA', 'OTRO'];

// Etiquetas visibles de los movimientos: el único lugar donde se definen.
// Incluye los tipos que llegan en etapas siguientes (dañado, Full) para que las pantallas no cambien.
const ETIQUETAS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'salida_venta' => 'Salida por venta',
    'devolucion' => 'Devolución',
    'danado' => 'Dañado',
    'ajuste' => 'Ajuste',
    'envio_full' => 'Envío a Full',
    'retorno_full' => 'Retorno de Full',
];

/** Etiqueta de un renglón de movimientos: una salida ligada a una venta es "Salida por venta". */
function etiqueta_movimiento(array $m): string
{
    $tipo = (string)($m['tipo'] ?? '');
    if ($tipo === 'salida' && !empty($m['venta_id'])) return ETIQUETAS_MOVIMIENTO['salida_venta'];
    return ETIQUETAS_MOVIMIENTO[$tipo] ?? $tipo;
}

function usuario(): ?array
{
    // api.php actúa en nombre de una llave: usuario "Integraciones" con los permisos de la llave.
    if (isset($GLOBALS['__usuario_api'])) return $GLOBALS['__usuario_api'];
    static $u = false;
    if ($u !== false) return $u;
    $id = $_SESSION['uid'] ?? null;
    $u = $id ? fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = ? AND activo = 1', [$id]) : null;
    return $u;
}

function puede(string $permiso): bool
{
    $u = usuario();
    return $u && in_array($permiso, $u['permisos'] ?? PERMISOS[$u['rol']] ?? [], true);
}

function exigir(string $permiso): void
{
    if (!usuario()) {
        redirigir('?p=login');
    }
    if (!puede($permiso)) {
        http_response_code(403);
        vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'Tu rol no tiene acceso a esta sección.']);
        exit;
    }
}
