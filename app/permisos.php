<?php
declare(strict_types=1);

// Qué puede hacer cada rol. Para cambiar permisos, edita solo esta lista.
// Por ahora hay dos vistas (los perfiles definitivos están por decidirse):
//   - Administrador: todo, incluido dinero, utilidad, seguridad y corrección de existencias.
//   - Operativa (bodega y paquetería): solo escanear pedidos (validar, empacar, despachar) y conteo físico.
//   Compras se queda como estaba mientras se decide su perfil.
// Matriz de la sección 4 (fase 2). 'ajuste' (Corrección) es solo de admin: bodega usa Conteo físico,
// que propone correcciones y las deja pendientes hasta que un admin las aprueba ('conteo_aprobar').
// 'costos' = ver y editar costo y precio, y las cifras en dinero del panel.
const VISTA_OPERATIVA = ['ver', 'chequeo', 'ventas_validar', 'ventas_empacar_despachar', 'conteo'];

const PERMISOS = [
    'admin' => ['ver', 'entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'editar_producto',
                'alertas', 'reglas', 'sugeridos', 'historial', 'importar', 'usuarios', 'deshacer', 'listas', 'danado',
                'dashboard', 'ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar',
                'cuentas', 'seguridad', 'configuracion', 'integraciones', 'ligar_publicaciones',
                'full_planear', 'full_preparar', 'costos', 'conteo', 'conteo_aprobar', 'compras', 'resurtir'],
    'compras' => ['ver', 'entrada', 'chequeo', 'editar_producto', 'alertas', 'reglas', 'sugeridos', 'historial', 'listas', 'resurtir',
                  'dashboard', 'ventas_registrar', 'ligar_publicaciones', 'full_planear', 'costos', 'compras'],
    'bodega' => VISTA_OPERATIVA,
    'paqueteria' => VISTA_OPERATIVA,
];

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
];

// Tipos de movimiento que acepta registrar_movimiento() hoy.
const TIPOS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'devolucion' => 'Devolución',
    'danado' => 'Dañado',
    'ajuste' => 'Corrección',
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
    'ajuste' => 'Corrección',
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
