<?php
declare(strict_types=1);

/**
 * Busca productos por lo que se escaneó: SKU exacto o cualquiera de sus códigos.
 * Puede regresar varios (un UPC compartido por variantes).
 */
function buscar_por_codigo(string $codigo, bool $activos = true): array
{
    $codigo = limpiar_codigo($codigo);
    if ($codigo === '') return [];
    $variantes = array_unique([$codigo, normalizar_upc($codigo), ltrim($codigo, '0')]);
    $variantes = array_values(array_filter($variantes, fn($v) => $v !== ''));
    $marcas = implode(',', array_fill(0, count($variantes), '?'));
    return filas(
        "SELECT DISTINCT p.id, p.sku, p.marca, p.modelo, p.stock, p.stock_min, p.es_kit
           FROM productos p
           LEFT JOIN codigos c ON c.producto_id = p.id
          WHERE p.activo = " . ($activos ? 1 : 0) . " AND (p.sku IN ($marcas) OR c.codigo IN ($marcas))
          ORDER BY p.marca, p.modelo
          LIMIT 20",
        array_merge($variantes, $variantes)
    );
}

function producto(int $id): ?array
{
    return fila('SELECT * FROM productos WHERE id = ?', [$id]);
}

function codigos_de(int $id): array
{
    return filas('SELECT id, codigo, tipo FROM codigos WHERE producto_id = ? ORDER BY tipo, codigo', [$id]);
}

function piezas_kit(int $kit_id): array
{
    return filas(
        'SELECT k.pieza_id, k.cantidad, p.sku, p.marca, p.modelo, p.stock
           FROM kit_piezas k JOIN productos p ON p.id = k.pieza_id
          WHERE k.kit_id = ? ORDER BY p.sku',
        [$kit_id]
    );
}

/**
 * Registra un movimiento y actualiza el stock en una sola transacción.
 *  - entrada / devolucion: $cantidad piezas que entran
 *  - salida: $cantidad piezas que salen
 *  - ajuste: $cantidad es el CONTEO FÍSICO; la app calcula la diferencia
 * Un kit no tiene stock: su salida o devolución se aplica a cada pieza.
 * Regresa la lista de movimientos creados.
 */
// Tope de piezas por movimiento: evita que un código escaneado en "Cantidad" se registre como cantidad.
const MAX_CANTIDAD = 9999;
const MAX_CONTEO = 99999;

/** Una salida dejaría el stock en negativo y nadie lo confirmó todavía. */
class StockInsuficiente extends RuntimeException
{
    public function __construct(public array $faltantes)
    {
        $txt = array_map(fn($f) => "{$f['sku']}: hay {$f['stock']} y salen {$f['salen']}", $faltantes);
        parent::__construct('No alcanza el stock (' . implode('; ', $txt) . ').');
    }
}

function registrar_movimiento(int $producto_id, string $tipo, int $cantidad, ?string $referencia, ?string $nota, ?int $usuario_id, bool $confirmar_sin_stock = false): array
{
    if (!isset(TIPOS_MOVIMIENTO[$tipo])) throw new InvalidArgumentException('Tipo de movimiento no válido.');
    if ($tipo !== 'ajuste' && $cantidad <= 0) throw new InvalidArgumentException('La cantidad debe ser mayor a 0.');
    if ($tipo !== 'ajuste' && $cantidad > MAX_CANTIDAD) throw new InvalidArgumentException('La cantidad máxima por movimiento es ' . number_format(MAX_CANTIDAD) . ' piezas. ¿Se escaneó un código en el campo Cantidad?');
    if ($tipo === 'ajuste' && $cantidad < 0) throw new InvalidArgumentException('El conteo no puede ser negativo.');
    if ($tipo === 'ajuste' && $cantidad > MAX_CONTEO) throw new InvalidArgumentException('Ese conteo es demasiado grande. Revisa el número.');

    $p = producto($producto_id);
    if (!$p || !$p['activo']) throw new RuntimeException('Producto no encontrado.');

    // Qué piezas se mueven
    $partes = [[$producto_id, $cantidad, null]];
    if ($p['es_kit']) {
        if ($tipo === 'ajuste' || $tipo === 'entrada') {
            throw new RuntimeException('Un kit no tiene stock propio: haz la entrada o el conteo de cada pieza.');
        }
        $piezas = piezas_kit($producto_id);
        if (!$piezas) throw new RuntimeException('Este kit no tiene piezas registradas.');
        $partes = array_map(fn($k) => [(int)$k['pieza_id'], $cantidad * (int)$k['cantidad'], $producto_id], $piezas);
    }

    $pdo = db();
    $creados = [];
    $pdo->beginTransaction();
    try {
        // Una salida que deja el stock en negativo necesita confirmación (casi siempre es un error de captura).
        if ($tipo === 'salida' && !$confirmar_sin_stock) {
            $faltantes = [];
            foreach ($partes as [$pid, $cant]) {
                $r = fila('SELECT sku, stock FROM productos WHERE id = ? FOR UPDATE', [$pid]);
                if ((int)$r['stock'] - $cant < 0) $faltantes[] = ['sku' => $r['sku'], 'stock' => (int)$r['stock'], 'salen' => $cant];
            }
            if ($faltantes) throw new StockInsuficiente($faltantes);
        }
        foreach ($partes as [$pid, $cant, $kit_id]) {
            $actual = (int)valor('SELECT stock FROM productos WHERE id = ? FOR UPDATE', [$pid]);
            $delta = match ($tipo) {
                'entrada', 'devolucion' => $cant,
                'salida' => -$cant,
                'ajuste' => $cant - $actual,
            };
            // Un ajuste con diferencia 0 también se guarda: deja constancia de que se contó.
            $nuevo = $actual + $delta;
            q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $pid]);
            q(
                'INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, referencia, nota, kit_id, usuario_id)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [$pid, $tipo, $delta, $actual, $nuevo, $referencia ?: null, $nota ?: null, $kit_id, $usuario_id]
            );
            $creados[] = [
                'id' => (int)$pdo->lastInsertId(), 'producto_id' => $pid, 'tipo' => $tipo,
                'cantidad' => $delta, 'stock_antes' => $actual, 'stock_despues' => $nuevo,
            ];
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    foreach ($creados as $m) {
        try {
            evaluar_alertas_por_movimiento($m);
        } catch (Throwable $ex) {
            error_log('Alertas: ' . $ex->getMessage());
        }
    }
    return $creados;
}

/**
 * Deshace un movimiento creando el movimiento contrario (nunca se borra nada).
 */
function deshacer_movimiento(int $mov_id, array $usuario): array
{
    $m = fila('SELECT * FROM movimientos WHERE id = ?', [$mov_id]);
    if (!$m) throw new RuntimeException('Movimiento no encontrado.');
    if ($m['revierte_id']) throw new RuntimeException('Ese movimiento ya es una reversa.');
    if (valor('SELECT id FROM movimientos WHERE revierte_id = ?', [$mov_id])) throw new RuntimeException('Ese movimiento ya se deshizo.');
    $minutos = (time() - strtotime($m['creado'])) / 60;
    if ($usuario['rol'] !== 'admin' && ($minutos > 15 || (int)$m['usuario_id'] !== (int)$usuario['id'])) {
        throw new RuntimeException('Solo puedes deshacer tus propios movimientos de los últimos 15 minutos. Pide ayuda a un administrador.');
    }
    // Después de un conteo el stock ya es el real: deshacer algo anterior lo descuadraría.
    if (valor("SELECT id FROM movimientos WHERE producto_id = ? AND tipo = 'ajuste' AND id > ? AND revierte_id IS NULL LIMIT 1", [$m['producto_id'], $mov_id])) {
        throw new RuntimeException('Este producto se contó después de ese movimiento, así que su stock ya es el real. Si hace falta, haz un nuevo conteo.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $actual = (int)valor('SELECT stock FROM productos WHERE id = ? FOR UPDATE', [$m['producto_id']]);
        $delta = -(int)$m['cantidad'];
        $nuevo = $actual + $delta;
        q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $m['producto_id']]);
        q(
            'INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, referencia, nota, kit_id, revierte_id, usuario_id)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$m['producto_id'], $m['tipo'], $delta, $actual, $nuevo, $m['referencia'], 'Deshace el movimiento #' . $mov_id, $m['kit_id'], $mov_id, $usuario['id']]
        );
        $mov = ['id' => (int)$pdo->lastInsertId(), 'producto_id' => (int)$m['producto_id'], 'tipo' => $m['tipo'],
                'cantidad' => $delta, 'stock_antes' => $actual, 'stock_despues' => $nuevo];
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    try {
        evaluar_alertas_por_movimiento($mov);
    } catch (Throwable $ex) {
        error_log('Alertas: ' . $ex->getMessage());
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
    // Si el producto lleva poco tiempo en la app, se promedia sobre los días que lleva (mínimo 7),
    // para no comparar contra días sin datos y dar avisos falsos de "baja acelerada".
    $primer = valor('SELECT MIN(creado) FROM movimientos WHERE producto_id = ?', [$producto_id]);
    $dias_vida = $primer ? (int)ceil((time() - strtotime($primer)) / 86400) : $dias_hist;
    $dias_base = max(7, min($dias_hist, $dias_vida));
    $prom_hist = $vh / $dias_base;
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
