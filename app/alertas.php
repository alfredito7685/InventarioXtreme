<?php
declare(strict_types=1);

const TIPOS_ALERTA = [
    'stock_minimo' => ['Llegó al stock mínimo', 'Se dispara cuando el stock queda igual o abajo del mínimo del producto.', false],
    'agotado' => ['Agotado', 'Se dispara cuando el stock llega a 0.', false],
    'stock_menor_a' => ['Stock menor a un número', 'Se dispara cuando el stock queda abajo del número que pongas.', true],
    'ajuste_grande' => ['Ajuste grande en conteo', 'Se dispara cuando un conteo físico cambia el stock en más piezas de las que pongas.', true],
    'baja_acelerada' => ['Baja acelerada', 'Se dispara antes de llegar al mínimo, cuando la última semana se vende mucho más rápido de lo normal o el stock no alcanza a cubrir el tiempo de reabasto. Número opcional: días de cobertura.', true],
    'sin_movimiento' => ['Sin ventas en X días', 'Se dispara cuando un producto con stock no ha tenido salidas en los días que pongas.', true],
];

// Reglas cuyo estado se puede "resolver" solo (cuando la condición deja de cumplirse).
const ALERTAS_DE_ESTADO = ['stock_minimo', 'agotado', 'stock_menor_a', 'baja_acelerada', 'sin_movimiento'];

function reglas_activas(): array
{
    static $r = null;
    if ($r === null) $r = filas('SELECT * FROM reglas_alerta WHERE activa = 1');
    return $r;
}

function regla_aplica(array $regla, array $p): bool
{
    $v = mb_strtolower(trim((string)$regla['alcance_valor']));
    return match ($regla['alcance']) {
        'marca' => mb_strtolower(trim($p['marca'])) === $v,
        'sku' => mb_strtolower(trim($p['sku'])) === $v,
        default => true,
    };
}

function sql_alcance(array $regla, string $alias = 'p'): array
{
    return match ($regla['alcance']) {
        'marca' => [" AND LOWER($alias.marca) = LOWER(?)", [trim((string)$regla['alcance_valor'])]],
        'sku' => [" AND LOWER($alias.sku) = LOWER(?)", [trim((string)$regla['alcance_valor'])]],
        default => ['', []],
    };
}

function abrir_alerta(array $regla, int $producto_id, string $mensaje): void
{
    if (in_array($regla['tipo'], ALERTAS_DE_ESTADO, true)) {
        $abierta = valor("SELECT id FROM alertas WHERE regla_id = ? AND producto_id = ? AND estado = 'abierta'", [$regla['id'], $producto_id]);
        if ($abierta) {
            q('UPDATE alertas SET mensaje = ? WHERE id = ?', [mb_substr($mensaje, 0, 500), $abierta]);
            return;
        }
    }
    q('INSERT INTO alertas (regla_id, producto_id, mensaje) VALUES (?,?,?)', [$regla['id'], $producto_id, mb_substr($mensaje, 0, 500)]);
}

function resolver_alerta(array $regla, int $producto_id): void
{
    q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW() WHERE regla_id = ? AND producto_id = ? AND estado = 'abierta'", [$regla['id'], $producto_id]);
}

function mensaje_aceleracion(array $r, int $stock): string
{
    $partes = ["Salieron {$r['venta_7']} en 7 días"];
    if ($r['prom_diario'] > 0 && is_finite($r['veces_normal'])) {
        $partes[] = number_format($r['veces_normal'], 1) . ' veces más rápido de lo normal';
    } elseif ($r['prom_diario'] == 0) {
        $partes[] = 'antes casi no se vendía';
    }
    $msg = implode(', ', $partes) . '.';
    if ($r['dias_alcanza'] !== null) {
        $msg .= " Con $stock en stock, alcanza para unos " . max(0, (int)floor($r['dias_alcanza'])) . ' días';
        $msg .= ' (el reabasto tarda ' . (int)ajuste_app('dias_reabasto', 30) . ' días).';
    }
    return $msg;
}

/**
 * Condición de "baja acelerada" para un producto. Regresa el mensaje o null.
 */
function revisar_aceleracion(array $regla, array $p): ?string
{
    $stock = (int)$p['stock'];
    if ($stock <= 0 || $stock <= (int)$p['stock_min']) return null; // ahí ya avisan "agotado" o "stock mínimo"
    $r = ritmo_venta((int)$p['id'], $stock);
    if ($r['venta_7'] < (int)ajuste_app('min_piezas_acelerada', 3)) return null;
    $dias_cobertura = $regla['umbral'] !== null ? (float)$regla['umbral'] : (float)ajuste_app('dias_reabasto', 30);
    $acelera = $r['veces_normal'] >= (float)ajuste_app('factor_acelerada', 2);
    $no_alcanza = $r['dias_alcanza'] !== null && $r['dias_alcanza'] < $dias_cobertura;
    return ($acelera || $no_alcanza) ? mensaje_aceleracion($r, $stock) : null;
}

/**
 * Se llama justo después de cada movimiento: las alertas salen al momento, no al día siguiente.
 */
function evaluar_alertas_por_movimiento(array $m): void
{
    $p = producto((int)$m['producto_id']);
    if (!$p) return;
    $stock = (int)$p['stock'];
    foreach (reglas_activas() as $regla) {
        if (!regla_aplica($regla, $p)) continue;
        switch ($regla['tipo']) {
            case 'stock_minimo':
                if ((int)$p['stock_min'] > 0 && $stock > 0 && $stock <= (int)$p['stock_min']) {
                    abrir_alerta($regla, (int)$p['id'], "Quedan $stock (mínimo {$p['stock_min']}).");
                } else {
                    resolver_alerta($regla, (int)$p['id']);
                }
                break;
            case 'agotado':
                if ($stock <= 0) abrir_alerta($regla, (int)$p['id'], $stock < 0 ? "Stock negativo ($stock): revisar conteo." : 'Se agotó.');
                else resolver_alerta($regla, (int)$p['id']);
                break;
            case 'stock_menor_a':
                if ($regla['umbral'] !== null && $stock < (float)$regla['umbral']) {
                    abrir_alerta($regla, (int)$p['id'], "Quedan $stock (aviso abajo de " . (int)$regla['umbral'] . ').');
                } else {
                    resolver_alerta($regla, (int)$p['id']);
                }
                break;
            case 'ajuste_grande':
                if ($m['tipo'] === 'ajuste' && abs((int)$m['cantidad']) >= (float)($regla['umbral'] ?? 5)) {
                    $signo = $m['cantidad'] > 0 ? '+' : '';
                    abrir_alerta($regla, (int)$p['id'], "Conteo cambió el stock de {$m['stock_antes']} a {$m['stock_despues']} ($signo{$m['cantidad']}).");
                }
                break;
            case 'baja_acelerada':
                if ($m['tipo'] === 'salida') {
                    $msg = revisar_aceleracion($regla, $p);
                    if ($msg) abrir_alerta($regla, (int)$p['id'], $msg);
                } elseif ($m['tipo'] === 'entrada' && $stock > 0) {
                    if (!revisar_aceleracion($regla, $p)) resolver_alerta($regla, (int)$p['id']);
                }
                break;
            case 'sin_movimiento':
                if ($m['tipo'] === 'salida') resolver_alerta($regla, (int)$p['id']);
                break;
        }
    }
}

/**
 * Revisión completa (la corre el cron). Atrapa lo que no pasó por un movimiento,
 * como una importación, y cierra alertas que ya no aplican.
 */
function evaluar_todas_las_alertas(): array
{
    $abiertas = 0;
    foreach (reglas_activas() as $regla) {
        [$w, $par] = sql_alcance($regla);
        $cumplen = [];
        switch ($regla['tipo']) {
            case 'stock_minimo':
                $rs = filas("SELECT id, stock, stock_min FROM productos p WHERE activo = 1 AND es_kit = 0 AND stock_min > 0 AND stock > 0 AND stock <= stock_min$w", $par);
                foreach ($rs as $p) $cumplen[$p['id']] = "Quedan {$p['stock']} (mínimo {$p['stock_min']}).";
                break;
            case 'agotado':
                $rs = filas("SELECT id, stock FROM productos p WHERE activo = 1 AND es_kit = 0 AND stock <= 0$w", $par);
                foreach ($rs as $p) $cumplen[$p['id']] = $p['stock'] < 0 ? "Stock negativo ({$p['stock']}): revisar conteo." : 'Se agotó.';
                break;
            case 'stock_menor_a':
                if ($regla['umbral'] === null) break;
                $rs = filas("SELECT id, stock FROM productos p WHERE activo = 1 AND es_kit = 0 AND stock < ?$w", array_merge([(float)$regla['umbral']], $par));
                foreach ($rs as $p) $cumplen[$p['id']] = "Quedan {$p['stock']} (aviso abajo de " . (int)$regla['umbral'] . ').';
                break;
            case 'baja_acelerada':
                $min = (int)ajuste_app('min_piezas_acelerada', 3);
                $rs = filas(
                    "SELECT p.* FROM productos p
                       JOIN (SELECT producto_id, -SUM(cantidad) v FROM movimientos
                              WHERE tipo IN ('salida','devolucion') AND creado >= NOW() - INTERVAL 7 DAY
                              GROUP BY producto_id HAVING v >= ?) s ON s.producto_id = p.id
                      WHERE p.activo = 1 AND p.es_kit = 0$w",
                    array_merge([$min], $par)
                );
                foreach ($rs as $p) {
                    $msg = revisar_aceleracion($regla, $p);
                    if ($msg) $cumplen[$p['id']] = $msg;
                }
                break;
            case 'sin_movimiento':
                $dias = (int)($regla['umbral'] ?? 90);
                $rs = filas(
                    "SELECT p.id, p.stock FROM productos p
                      WHERE p.activo = 1 AND p.es_kit = 0 AND p.stock > 0 AND p.creado < NOW() - INTERVAL ? DAY$w
                        AND NOT EXISTS (SELECT 1 FROM movimientos m WHERE m.producto_id = p.id AND m.tipo = 'salida' AND m.creado >= NOW() - INTERVAL ? DAY)",
                    array_merge([$dias], $par, [$dias])
                );
                foreach ($rs as $p) $cumplen[$p['id']] = "Sin ventas en $dias días con {$p['stock']} en stock.";
                break;
            default:
                continue 2; // ajuste_grande solo se dispara al momento del conteo
        }
        foreach ($cumplen as $pid => $msg) {
            abrir_alerta($regla, (int)$pid, $msg);
            $abiertas++;
        }
        // Cierra las abiertas de esta regla que ya no se cumplen
        $ab = filas("SELECT producto_id FROM alertas WHERE regla_id = ? AND estado = 'abierta'", [$regla['id']]);
        foreach ($ab as $a) {
            if (!isset($cumplen[$a['producto_id']])) resolver_alerta($regla, (int)$a['producto_id']);
        }
    }
    return ['revisadas' => $abiertas];
}

/**
 * Manda por correo las alertas nuevas: un solo correo por persona con todas sus alertas.
 */
function notificar_alertas_pendientes(): int
{
    $pend = filas(
        "SELECT a.id, a.mensaje, a.creada, r.nombre regla, r.roles, r.correos, p.sku, p.marca, p.modelo, p.stock
           FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
          WHERE a.notificada = 0 AND a.estado = 'abierta' ORDER BY a.creada LIMIT 2000"
    );
    if (!$pend) return 0;

    $usuarios = filas("SELECT email, rol FROM usuarios WHERE activo = 1 AND email IS NOT NULL AND email <> ''");
    $por_correo = [];
    foreach ($pend as $a) {
        $roles = array_map('trim', explode(',', $a['roles']));
        $destinos = [];
        foreach ($usuarios as $u) if (in_array($u['rol'], $roles, true)) $destinos[] = mb_strtolower($u['email']);
        foreach (preg_split('/[\s,;]+/', (string)$a['correos']) as $c) {
            if (filter_var($c, FILTER_VALIDATE_EMAIL)) $destinos[] = mb_strtolower($c);
        }
        foreach (array_unique($destinos) as $d) $por_correo[$d][] = $a;
    }

    $remitente = config('correo_remitente');
    $url = rtrim((string)config('url'), '/');
    foreach ($por_correo as $destino => $lista) {
        $asunto = '=?UTF-8?B?' . base64_encode('Inventario: ' . count($lista) . ' alerta(s) nueva(s)') . '?=';
        $cuerpo = "Alertas nuevas del inventario:\n\n";
        foreach ($lista as $a) {
            $cuerpo .= "• [{$a['regla']}] {$a['marca']} {$a['modelo']} (SKU {$a['sku']}): {$a['mensaje']}\n";
        }
        $cuerpo .= "\nVer todas: $url/?p=alertas\n";
        $cab = "From: Inventario Xtremechiwas <$remitente>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
        if (!@mail($destino, $asunto, $cuerpo, $cab)) error_log("No se pudo mandar correo de alertas a $destino");
    }
    $ids = array_column($pend, 'id');
    q('UPDATE alertas SET notificada = 1 WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    return count($pend);
}

function contar_alertas_abiertas(): int
{
    $u = usuario();
    if (!$u) return 0;
    if ($u['rol'] === 'admin') return (int)valor("SELECT COUNT(*) FROM alertas WHERE estado = 'abierta'");
    return (int)valor(
        "SELECT COUNT(*) FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id
          WHERE a.estado = 'abierta' AND FIND_IN_SET(?, REPLACE(r.roles, ' ', ''))",
        [$u['rol']]
    );
}
