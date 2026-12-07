<?php
declare(strict_types=1);

const TIPOS_ALERTA = [
    'stock_minimo' => ['Llegó al stock mínimo', 'Se dispara cuando el stock queda igual o abajo del mínimo del producto.', false],
    'agotado' => ['Agotado', 'Se dispara cuando el stock llega a 0.', false],
    'stock_menor_a' => ['Stock menor a un número', 'Se dispara cuando el stock queda abajo del número que pongas.', true],
    'ajuste_grande' => ['Ajuste grande en conteo', 'Se dispara cuando un conteo físico cambia el stock en más piezas de las que pongas.', true],
    'baja_acelerada' => ['Baja acelerada', 'Se dispara antes de llegar al mínimo, cuando la última semana se vende mucho más rápido de lo normal o el stock no alcanza a cubrir el tiempo de reabasto. Número opcional: días de cobertura.', true],
    'sin_movimiento' => ['Sin ventas en X días', 'Se dispara cuando un producto con stock no ha tenido salidas en los días que pongas.', true],
    'full_cobertura_baja' => ['Full: cobertura baja', 'En Full quedan menos días de venta que lo que tarda un envío (días de reabasto de Full + 3).', false],
    'full_minimo' => ['Full: llegó a su mínimo', 'Lo disponible en Full llegó al mínimo propio de la publicación.', false],
    'full_agotado' => ['Full: agotado con ventas', 'Se acabó en Full y en los últimos 30 días sí se vendió: se está perdiendo venta.', false],
    'full_no_disponible' => ['Full: piezas no disponibles', 'Aparecieron piezas no disponibles en Full (dañadas, sin etiqueta…).', false],
    'full_diferencia_recepcion' => ['Full: diferencia en recepción', 'Un envío a Full no cuadra con lo que ML recibió después del tiempo de reabasto + 5 días.', false],
    'full_sin_stock_bodega' => ['Full: bodega sin piezas', 'Full necesita resurtir pero en bodega no hay disponible suficiente.', false],
];

// Reglas cuyo estado se puede "resolver" solo (cuando la condición deja de cumplirse).
const ALERTAS_DE_ESTADO = ['stock_minimo', 'agotado', 'stock_menor_a', 'baja_acelerada', 'sin_movimiento',
                           'full_cobertura_baja', 'full_minimo', 'full_agotado', 'full_sin_stock_bodega'];

// Por dónde avisa cada regla (reglas_alerta.canales).
const CANALES_ALERTA = ['correo' => 'correo', 'whatsapp' => 'WhatsApp', 'telegram' => 'Telegram (administradores)'];

function reglas_activas(): array
{
    return $GLOBALS['__cache_reglas'] ??= filas('SELECT * FROM reglas_alerta WHERE activa = 1');
}

function regla_aplica(array $regla, array $p): bool
{
    $v = mb_strtolower(trim((string)$regla['alcance_valor']));
    return match ($regla['alcance']) {
        'marca' => mb_strtolower(trim((string)($p['marca'] ?? ''))) === $v,
        'linea' => mb_strtolower(trim((string)($p['linea'] ?? ''))) === $v,   // todas las marcas de esa línea
        'sku' => mb_strtolower(trim((string)($p['sku'] ?? ''))) === $v,
        default => true,
    };
}

function sql_alcance(array $regla, string $alias = 'p'): array
{
    return match ($regla['alcance']) {
        // La marca vive en el catálogo; la comparación no distingue mayúsculas (collation _ci).
        'marca' => [" AND EXISTS (SELECT 1 FROM catalogo cm WHERE cm.id = $alias.marca_id AND cm.valor = ?)", [trim((string)$regla['alcance_valor'])]],
        'linea' => [" AND EXISTS (SELECT 1 FROM catalogo cm JOIN catalogo cl ON cl.id = cm.padre_id WHERE cm.id = $alias.marca_id AND cl.valor = ?)", [trim((string)$regla['alcance_valor'])]],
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
 * Manda las alertas nuevas por los canales de cada regla: un solo mensaje por persona (correo o
 * WhatsApp) con todas sus alertas. Una alerta se marca notificada aunque algún envío falle (queda en el log).
 */
function notificar_alertas_pendientes(): int
{
    $pend = filas(
        "SELECT a.id, a.mensaje, a.creada, r.nombre regla, r.roles, r.correos, r.canales, p.sku, p.nombre, mc.valor marca, p.stock
           FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
          WHERE a.notificada = 0 AND a.estado = 'abierta' ORDER BY a.creada LIMIT 2000"
    );
    if (!$pend) return 0;

    $usuarios = filas("SELECT email, telefono, rol FROM usuarios WHERE activo = 1
                         AND ((email IS NOT NULL AND email <> '') OR (telefono IS NOT NULL AND telefono <> ''))");
    $por_correo = [];
    $por_whatsapp = [];
    foreach ($pend as $a) {
        $roles = array_map('trim', explode(',', $a['roles']));
        $canales = array_map('trim', explode(',', (string)$a['canales']));
        if (in_array('correo', $canales, true)) {
            $destinos = [];
            foreach ($usuarios as $u) if ($u['email'] && in_array($u['rol'], $roles, true)) $destinos[] = mb_strtolower($u['email']);
            foreach (preg_split('/[\s,;]+/', (string)$a['correos']) as $c) {
                if (filter_var($c, FILTER_VALIDATE_EMAIL)) $destinos[] = mb_strtolower($c);
            }
            foreach (array_unique($destinos) as $d) $por_correo[$d][] = $a;
        }
        if (in_array('whatsapp', $canales, true)) {
            $tels = [];
            foreach ($usuarios as $u) if ($u['telefono'] && in_array($u['rol'], $roles, true)) $tels[] = $u['telefono'];
            foreach (array_unique($tels) as $t) $por_whatsapp[$t][] = $a;
        }
    }

    $remitente = config('correo_remitente');
    $url = rtrim((string)config('url'), '/');
    foreach ($por_correo as $destino => $lista) {
        $asunto = '=?UTF-8?B?' . base64_encode('Inventario: ' . count($lista) . ' alerta(s) nueva(s)') . '?=';
        $cuerpo = "Alertas nuevas del inventario:\n\n" . texto_lista_alertas($lista) . "\nVer todas: $url/?p=alertas\n";
        $cab = "From: Inventario Xtremechiwas <$remitente>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
        if (!@mail($destino, $asunto, $cuerpo, $cab)) error_log("No se pudo mandar correo de alertas a $destino");
    }
    foreach ($por_whatsapp as $tel => $lista) {
        enviar_whatsapp($tel, 'Inventario: ' . count($lista) . " alerta(s) nueva(s)\n" . texto_lista_alertas($lista) . "Ver todas: $url/?p=alertas");
    }
    // Telegram: a cada administrador que ligó su Telegram, las alertas de las reglas con ese canal.
    $por_telegram = array_values(array_filter($pend, fn($a) => in_array('telegram', array_map('trim', explode(',', (string)$a['canales'])), true)));
    if ($por_telegram) {
        foreach (chats_telegram_admins() as $chat) {
            enviar_telegram($chat, '🔔 Inventario: ' . count($por_telegram) . " alerta(s) nueva(s)\n\n" . texto_lista_alertas($por_telegram) . "\nVer todas: $url/?p=alertas");
        }
    }
    $ids = array_column($pend, 'id');
    q('UPDATE alertas SET notificada = 1 WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    return count($pend);
}

/** Renglones de texto de una lista de alertas, para correo o WhatsApp. */
function texto_lista_alertas(array $lista): string
{
    $txt = '';
    foreach ($lista as $a) {
        $txt .= "• [{$a['regla']}] " . trim(($a['marca'] ?? '') . ' ' . $a['nombre']) . ($a['sku'] ? " (SKU {$a['sku']})" : '') . ": {$a['mensaje']}\n";
    }
    return $txt;
}

/**
 * Adaptador de WhatsApp (5.15). Por ahora SOLO escribe en el log del servidor: la conexión real
 * (WhatsApp Cloud API u otro proveedor) se decide después. Cuando se conecte, solo cambia esta función.
 * Regresa true si "se mandó".
 */
function enviar_whatsapp(string $telefono, string $texto): bool
{
    // En el log va el número enmascarado: basta para saber a quién iba sin dejarlo completo.
    $mascara = str_repeat('•', max(0, strlen($telefono) - 4)) . substr($telefono, -4);
    error_log('[WhatsApp pendiente de conectar] a ' . $mascara . ': ' . str_replace("\n", ' | ', mb_substr($texto, 0, 1000)));
    return true;
}

/** Número para WhatsApp: solo dígitos (10 a 15, con lada de país opcional). Vacío → null. */
function telefono_whatsapp($v): ?string
{
    $t = preg_replace('/\D/', '', is_scalar($v) ? (string)$v : '');
    if ($t === '') return null;
    if (strlen($t) < 10 || strlen($t) > 15) throw new RuntimeException('El número de WhatsApp debe tener 10 dígitos (o con lada de país, hasta 15).');
    return $t;
}

/** "correo y WhatsApp" a partir de la columna canales. */
function texto_canales_alerta(string $canales): string
{
    $n = [];
    foreach (array_map('trim', explode(',', $canales)) as $c) if (isset(CANALES_ALERTA[$c])) $n[] = CANALES_ALERTA[$c];
    return $n ? implode(' y ', $n) : CANALES_ALERTA['correo'];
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

/**
 * Aviso urgente de integraciones (cuenta por reautorizar, venta cancelada ya armada…) a los admins
 * activos con correo. No depende de reglas ni de productos. Nunca incluye tokens ni llaves.
 */
function avisar_admins(string $asunto, string $texto, string $ruta = '?p=integraciones'): void
{
    $remitente = config('correo_remitente');
    $url = rtrim((string)config('url'), '/');
    $cab = "From: Inventario Xtremechiwas <$remitente>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    $asunto_mime = '=?UTF-8?B?' . base64_encode('Inventario: ' . $asunto) . '?=';
    foreach (filas("SELECT email FROM usuarios WHERE activo = 1 AND rol = 'admin' AND email IS NOT NULL AND email <> ''") as $u) {
        if (!@mail($u['email'], $asunto_mime, $texto . "\n\nVer: $url/$ruta\n", $cab)) error_log('No se pudo mandar el aviso de integraciones a un admin');
    }
    foreach (chats_telegram_admins() as $chat) enviar_telegram($chat, "⚠️ Inventario: $asunto\n\n$texto\n\nVer: $url/$ruta");
}
