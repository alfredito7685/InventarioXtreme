<?php
declare(strict_types=1);

/* ---------- Conteo físico por anaquel (5.13) ----------
   1. Bodega elige una ubicación y escanea todo lo que hay ahí (cada escaneo suma 1; para cajas
      cerradas se teclea la cantidad). El conteo queda "abierto" en el servidor: recargar no lo pierde.
   2. Al terminar lo envía: se guarda la existencia del sistema de cada producto en ese instante
      (sistema) y el último movimiento (ultimo_mov_id). Los esperados que no se escanearon quedan en 0.
   3. Un admin lo aprueba (puede rechazar renglones sueltos). Cada renglón con diferencia crea una
      corrección con motivo "Conteo físico #id". Si hubo movimientos después del envío, se suman:
      la existencia final = contado + lo que entró o salió desde entonces. */

const ESTADOS_CONTEO = [
    'abierto' => 'Contando',
    'enviado' => 'Por aprobar',
    'aprobado' => 'Aprobado',
    'rechazado' => 'Rechazado',
];

function conteo_por_id(int $id): ?array
{
    return fila('SELECT c.*, ub.piso, ub.seccion, u.nombre creado_por_nombre, a.nombre aprobado_por_nombre
                   FROM conteos c
                   JOIN ubicaciones ub ON ub.id = c.ubicacion_id
                   JOIN usuarios u ON u.id = c.creado_por
                   LEFT JOIN usuarios a ON a.id = c.aprobado_por
                  WHERE c.id = ?', [$id]);
}

/**
 * Abre un conteo para la ubicación, o regresa el que ya está abierto ahí (dos personas pueden
 * contar el mismo anaquel a la vez y suman al mismo conteo).
 */
function iniciar_conteo(int $ubicacion_id, int $usuario_id): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $u = fila('SELECT id, piso, seccion, activo FROM ubicaciones WHERE id = ? FOR UPDATE', [$ubicacion_id]);
        if (!$u || !$u['activo']) throw new RuntimeException('Elige una ubicación de la lista.');
        $id = (int)valor("SELECT id FROM conteos WHERE ubicacion_id = ? AND estado = 'abierto' ORDER BY id LIMIT 1", [$ubicacion_id]);
        if (!$id) {
            q('INSERT INTO conteos (ubicacion_id, creado_por) VALUES (?, ?)', [$ubicacion_id, $usuario_id]);
            $id = (int)$pdo->lastInsertId();
            bitacora('conteo', usuario_nombre($usuario_id) . " empezó el conteo físico #$id en " . texto_ubicacion($u['piso'], $u['seccion']), 'conteo', $id, $usuario_id);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $id;
}

/**
 * Suma (o fija, con $fijar) lo contado de un producto en un conteo abierto. Regresa lo contado.
 * $cantidad puede ser negativa para quitar un escaneo de más; nunca queda abajo de 0.
 */
function contar_producto(int $conteo_id, int $producto_id, int $cantidad, bool $fijar): int
{
    if (abs($cantidad) > 100000) throw new InvalidArgumentException('Revisa la cantidad: es demasiado grande.');
    if ($fijar && $cantidad < 0) throw new InvalidArgumentException('Lo contado no puede ser negativo.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $c = fila('SELECT estado FROM conteos WHERE id = ? FOR UPDATE', [$conteo_id]);
        if (!$c) throw new RuntimeException('Ese conteo no existe.');
        if ($c['estado'] !== 'abierto') throw new RuntimeException('Este conteo ya se envió: no se le puede sumar más.');
        $p = fila('SELECT id, nombre, es_kit, activo FROM productos WHERE id = ?', [$producto_id]);
        if (!$p || !$p['activo']) throw new RuntimeException('Producto no encontrado.');
        if ($p['es_kit']) throw new RuntimeException('Un kit no se cuenta: escanea cada una de sus piezas.');
        if ($fijar) {
            q('INSERT INTO conteo_partidas (conteo_id, producto_id, contado) VALUES (?,?,?) ON DUPLICATE KEY UPDATE contado = VALUES(contado)',
                [$conteo_id, $producto_id, $cantidad]);
        } else {
            q('INSERT INTO conteo_partidas (conteo_id, producto_id, contado) VALUES (?,?,?) ON DUPLICATE KEY UPDATE contado = GREATEST(0, contado + ?)',
                [$conteo_id, $producto_id, max(0, $cantidad), $cantidad]);
        }
        $n = (int)valor('SELECT contado FROM conteo_partidas WHERE conteo_id = ? AND producto_id = ?', [$conteo_id, $producto_id]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $n;
}

/**
 * Renglones para mostrar: los productos escaneados más los que el sistema dice que están en esa
 * ubicación (activos y que no son kit). En un conteo abierto "sistema" es la existencia de ahora;
 * después del envío es la que se guardó. 'esperado' = el producto es de esa ubicación.
 * Con diferencia primero.
 */
function renglones_conteo(array $c): array
{
    $abierto = $c['estado'] === 'abierto';
    $rows = filas(
        'SELECT p.id producto_id, p.nombre, p.sku, p.stock, p.ubicacion_id, mc.valor marca, co.valor color, ti.valor tipo_producto,
                ' . SQL_CODIGO_PRINCIPAL . ' codigo,
                cp.sistema, COALESCE(cp.contado, 0) contado, cp.estado, cp.movimiento_id, cp.producto_id escaneado
           FROM productos p
           LEFT JOIN conteo_partidas cp ON cp.conteo_id = ? AND cp.producto_id = p.id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
           LEFT JOIN catalogo co ON co.id = p.color_id
           LEFT JOIN catalogo ti ON ti.id = p.tipo_id
          WHERE cp.producto_id IS NOT NULL'
        . ($abierto ? ' OR (p.ubicacion_id = ? AND p.activo = 1 AND p.es_kit = 0)' : ''),
        $abierto ? [$c['id'], $c['ubicacion_id']] : [$c['id']]
    );
    foreach ($rows as &$r) {
        $r['esperado'] = (int)$r['ubicacion_id'] === (int)$c['ubicacion_id'];
        $r['sistema'] = $abierto || $r['sistema'] === null ? (int)$r['stock'] : (int)$r['sistema'];
        $r['contado'] = (int)$r['contado'];
        $r['diferencia'] = $r['contado'] - $r['sistema'];
        // Movimientos desde el envío (para avisar y para la existencia final al aprobar).
        $r['despues'] = 0;
        if (!$abierto && $c['ultimo_mov_id'] !== null && $r['estado'] === 'pendiente') {
            $r['despues'] = (int)valor('SELECT COALESCE(SUM(cantidad), 0) FROM movimientos WHERE producto_id = ? AND id > ?', [$r['producto_id'], $c['ultimo_mov_id']]);
        }
        $r['final'] = $r['contado'] + $r['despues'];
    }
    unset($r);
    usort($rows, fn($a, $b) => [$a['diferencia'] === 0, $a['nombre']] <=> [$b['diferencia'] === 0, $b['nombre']]);
    return $rows;
}

/**
 * Envía el conteo para aprobación. Los esperados sin escanear quedan con contado 0.
 * Guarda la existencia del sistema de cada renglón y el último movimiento, con los productos bloqueados.
 */
function enviar_conteo(int $conteo_id, int $usuario_id, string $nota): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $c = fila('SELECT * FROM conteos WHERE id = ? FOR UPDATE', [$conteo_id]);
        if (!$c) throw new RuntimeException('Ese conteo no existe.');
        if ($c['estado'] !== 'abierto') throw new RuntimeException('Este conteo ya se había enviado.');
        q("INSERT IGNORE INTO conteo_partidas (conteo_id, producto_id, contado)
           SELECT ?, p.id, 0 FROM productos p WHERE p.ubicacion_id = ? AND p.activo = 1 AND p.es_kit = 0", [$conteo_id, $c['ubicacion_id']]);
        $ids = array_map('intval', array_column(filas('SELECT producto_id FROM conteo_partidas WHERE conteo_id = ? ORDER BY producto_id', [$conteo_id]), 'producto_id'));
        if (!$ids) throw new RuntimeException('No hay nada contado en este anaquel. Escanea lo que hay o descarta el conteo.');
        // Mismo orden que los demás bloqueos (por id) para no cruzarse con otra transacción.
        filas('SELECT id FROM productos WHERE id IN (' . implode(',', $ids) . ') ORDER BY id FOR UPDATE');
        q('UPDATE conteo_partidas cp JOIN productos p ON p.id = cp.producto_id SET cp.sistema = p.stock WHERE cp.conteo_id = ?', [$conteo_id]);
        $ultimo = valor('SELECT MAX(id) FROM movimientos');
        q("UPDATE conteos SET estado = 'enviado', enviado = NOW(), ultimo_mov_id = ?, nota = ? WHERE id = ?",
            [$ultimo === null ? 0 : (int)$ultimo, $nota !== '' ? mb_substr($nota, 0, 255) : null, $conteo_id]);
        $dif = (int)valor('SELECT COUNT(*) FROM conteo_partidas WHERE conteo_id = ? AND contado <> sistema', [$conteo_id]);
        bitacora('conteo', usuario_nombre($usuario_id) . " envió el conteo físico #$conteo_id: " . count($ids) . " producto(s), $dif con diferencia", 'conteo', $conteo_id, $usuario_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Descarta un conteo abierto (quien lo empezó o un admin), o rechaza uno enviado (admin). */
function rechazar_conteo(int $conteo_id, array $usuario, string $nota): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $c = fila('SELECT * FROM conteos WHERE id = ? FOR UPDATE', [$conteo_id]);
        if (!$c || !in_array($c['estado'], ['abierto', 'enviado'], true)) throw new RuntimeException('Ese conteo ya no se puede rechazar.');
        $es_aprobador = in_array('conteo_aprobar', PERMISOS[$usuario['rol']] ?? [], true);
        if ($c['estado'] === 'enviado' && !$es_aprobador) throw new RuntimeException('Solo un administrador puede rechazar un conteo enviado.');
        if ($c['estado'] === 'enviado' && $nota === '') throw new RuntimeException('Escribe por qué se rechaza el conteo.');
        if ($c['estado'] === 'abierto' && !$es_aprobador && (int)$c['creado_por'] !== (int)$usuario['id']) {
            throw new RuntimeException('Solo quien empezó el conteo o un administrador lo puede descartar.');
        }
        q("UPDATE conteo_partidas SET estado = 'rechazada' WHERE conteo_id = ? AND estado = 'pendiente'", [$conteo_id]);
        q("UPDATE conteos SET estado = 'rechazado', aprobado_por = ?, aprobado = NOW(), nota = ? WHERE id = ?",
            [$usuario['id'], $nota !== '' ? mb_substr($nota, 0, 255) : $c['nota'], $conteo_id]);
        bitacora('conteo', $usuario['nombre'] . ($c['estado'] === 'abierto' ? ' descartó' : ' rechazó') . " el conteo físico #$conteo_id"
            . ($nota !== '' ? ". Motivo: $nota" : ''), 'conteo', $conteo_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/**
 * Aprueba un conteo enviado. $rechazados: producto_id de los renglones que no se aplican.
 * Cada renglón con diferencia crea una corrección (ajuste) a contado + movimientos posteriores.
 * Regresa ['aplicadas' => n, 'sin_diferencia' => n, 'rechazadas' => n].
 */
function aprobar_conteo(int $conteo_id, array $rechazados, array $usuario): array
{
    $rechazados = array_flip(array_map('intval', $rechazados));
    $pdo = db();
    $pdo->beginTransaction();
    $creados = [];
    $cuenta = ['aplicadas' => 0, 'sin_diferencia' => 0, 'rechazadas' => 0];
    try {
        $c = fila('SELECT * FROM conteos WHERE id = ? FOR UPDATE', [$conteo_id]);
        if (!$c) throw new RuntimeException('Ese conteo no existe.');
        if ($c['estado'] !== 'enviado') throw new RuntimeException('Solo se aprueba un conteo enviado (este está ' . mb_strtolower(ESTADOS_CONTEO[$c['estado']]) . ').');
        $partidas = filas("SELECT cp.*, p.nombre FROM conteo_partidas cp JOIN productos p ON p.id = cp.producto_id
                            WHERE cp.conteo_id = ? AND cp.estado = 'pendiente' ORDER BY cp.producto_id", [$conteo_id]);
        foreach ($partidas as $x) {
            $pid = (int)$x['producto_id'];
            if (isset($rechazados[$pid])) {
                q("UPDATE conteo_partidas SET estado = 'rechazada' WHERE conteo_id = ? AND producto_id = ?", [$conteo_id, $pid]);
                $cuenta['rechazadas']++;
                continue;
            }
            $stock = (int)valor('SELECT stock FROM productos WHERE id = ? FOR UPDATE', [$pid]);
            $despues = (int)valor('SELECT COALESCE(SUM(cantidad), 0) FROM movimientos WHERE producto_id = ? AND id > ?', [$pid, (int)$c['ultimo_mov_id']]);
            $final = (int)$x['contado'] + $despues;
            if ($final < 0) {
                throw new RuntimeException(sprintf('%s: se contaron %d pero desde el conteo salieron %d. Rechaza ese renglón y vuelve a contarlo.',
                    $x['nombre'], (int)$x['contado'], -$despues));
            }
            if ($final === $stock) {
                q("UPDATE conteo_partidas SET estado = 'sin_diferencia' WHERE conteo_id = ? AND producto_id = ?", [$conteo_id, $pid]);
                $cuenta['sin_diferencia']++;
                continue;
            }
            $movs = registrar_movimientos([[
                'producto_id' => $pid, 'tipo' => 'ajuste', 'cantidad' => $final,
                'motivo' => "Conteo físico #$conteo_id", 'referencia' => "Conteo #$conteo_id", 'conteo_id' => $conteo_id,
            ]], (int)$usuario['id']);
            $creados = array_merge($creados, $movs);
            q("UPDATE conteo_partidas SET estado = 'aplicada', movimiento_id = ? WHERE conteo_id = ? AND producto_id = ?", [$movs[0]['id'], $conteo_id, $pid]);
            $cuenta['aplicadas']++;
        }
        q("UPDATE conteos SET estado = 'aprobado', aprobado_por = ?, aprobado = NOW() WHERE id = ?", [$usuario['id'], $conteo_id]);
        bitacora('conteo', "{$usuario['nombre']} aprobó el conteo físico #$conteo_id: {$cuenta['aplicadas']} corrección(es), "
            . "{$cuenta['sin_diferencia']} sin diferencia, {$cuenta['rechazadas']} renglón(es) rechazado(s)", 'conteo', $conteo_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    // La regla "Ajuste grande en conteo" se revisa con estas correcciones.
    evaluar_alertas_de($creados);
    return $cuenta;
}

function contar_conteos_por_aprobar(): int
{
    return (int)valor("SELECT COUNT(*) FROM conteos WHERE estado = 'enviado'");
}
