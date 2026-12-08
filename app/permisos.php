<?php
declare(strict_types=1);

// Qué puede hacer cada rol. Para cambiar permisos, edita solo esta lista.
const PERMISOS = [
    'admin' => ['ver', 'entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'editar_producto',
                'alertas', 'reglas', 'sugeridos', 'historial', 'importar', 'usuarios', 'deshacer'],
    'compras' => ['ver', 'entrada', 'chequeo', 'editar_producto', 'alertas', 'reglas', 'sugeridos', 'historial'],
    'bodega' => ['ver', 'entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'alertas', 'historial', 'deshacer'],
    'paqueteria' => ['ver', 'salida', 'chequeo', 'deshacer'],
];

const NOMBRES_ROL = [
    'admin' => 'Administrador',
    'compras' => 'Compras',
    'bodega' => 'Bodega',
    'paqueteria' => 'Paquetería',
];

const TIPOS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'devolucion' => 'Devolución',
    'ajuste' => 'Conteo',
];

function usuario(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $id = $_SESSION['uid'] ?? null;
    $u = $id ? fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = ? AND activo = 1', [$id]) : null;
    return $u;
}

function puede(string $permiso): bool
{
    $u = usuario();
    return $u && in_array($permiso, PERMISOS[$u['rol']] ?? [], true);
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
