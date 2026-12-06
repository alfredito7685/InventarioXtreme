<?php
declare(strict_types=1);

/* ---------- Notas de venta (migración 007) ----------
   Una nota de venta ES una venta (ventas.es_nota = 1) con su propio folio N-00001: aparta piezas y
   sigue validar → surtir → empacar → despachar como cualquier venta, así el inventario siempre cuadra.
   Son las ventas de WhatsApp (el canal viene elegido). Además lleva cliente, precio por producto,
   condiciones, envío, descuento, IVA y anticipo, y se imprime con formato de nota (?p=nota_venta).
   Los datos del cliente se leen de `clientes` al mostrar o imprimir: si se corrigen, la nota sale
   corregida. La factura fiscal se hace fuera del sistema.
   Apartado (es_apartado): nota que se paga en varias fechas, por ejemplo un producto sobre pedido:
   se deja un anticipo, sus piezas quedan apartadas (aunque todavía no haya existencia: al llegar la
   mercancía queda reservada para él) y no se surte hasta que el saldo llega a 0.
   Pagos (nota_pagos): anticipo, abonos y liquidación, cada uno con fecha y tarjeta. ventas.anticipo
   guarda la suma de los pagos vigentes ("pagado"). Un pago equivocado se anula, nunca se borra.
   Cuentas: subtotal = Σ cantidad × precio; IVA = (subtotal − descuento) × tasa; total = subtotal −
   descuento + IVA + envío; saldo = total − anticipo. Los precios se capturan SIN IVA cuando se elige 16 %. */

/** Sugerencias para "Condiciones" (se puede escribir otra). */
const CONDICIONES_NOTA = ['CONTADO', 'PREPAGADO', 'CONTRA ENTREGA', 'CRÉDITO 15 DÍAS', 'CRÉDITO 30 DÍAS'];
const TASAS_IVA = ['0' => 'Sin IVA', '16' => 'IVA 16 %'];

function cliente(int $id): ?array
{
    return $id > 0 ? fila('SELECT * FROM clientes WHERE id = ?', [$id]) : null;
}

/** Clientes activos (más el actual) con sus datos, para el formulario de la nota. */
function clientes_para_formulario(?int $incluir_id = null): array
{
    return filas('SELECT id, nombre, rfc, telefono, email, direccion, direccion_envio FROM clientes
                   WHERE activo = 1 OR id = ? ORDER BY nombre', [(int)$incluir_id]);
}

/** "Vendido a" tal como se imprime: nombre, RFC, dirección, teléfono y correo, una cosa por renglón. */
function texto_vendido_a(array $c): string
{
    $l = [$c['nombre']];
    if (!empty($c['rfc'])) $l[] = 'RFC: ' . $c['rfc'];
    if (!empty($c['direccion'])) $l[] = $c['direccion'];
    $contacto = array_filter([!empty($c['telefono']) ? 'TEL. ' . $c['telefono'] : null, $c['email'] ?? null]);
    if ($contacto) $l[] = implode(' · ', $contacto);
    return mb_substr(implode("\n", $l), 0, 500);
}

/** "Enviar a": el nombre y la dirección de envío (o la misma dirección si no tiene otra). */
function texto_enviar_a(array $c): string
{
    $dir = !empty($c['direccion_envio']) ? $c['direccion_envio'] : ($c['direccion'] ?? '');
    return mb_substr(implode("\n", array_filter([$c['nombre'], $dir])), 0, 500);
}

/** Importe del formulario o 0 (envío, descuento, anticipo). */
function importe_o_cero($v, string $etiqueta): string
{
    return dinero_de_formulario($v, $etiqueta) ?? '0.00';
}

/**
 * Valida lo propio de la nota. $partidas = [producto_id => cantidad] ya validadas.
 * $cliente: el registro del cliente elegido (o recién creado). $actual: la nota que se edita (o null).
 * Regresa los datos para registrar_venta / editar_venta.
 */
function datos_nota_de_formulario(array $post, array $partidas, array $cliente, ?array $actual = null): array
{
    $txt = fn(string $k, int $largo) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($post[$k] ?? null) ? (string)$post[$k] : '')), 0, $largo);
    $precios = [];
    $subtotal = 0.0;
    foreach ($partidas as $pid => $cant) {
        $nombre = (string)valor('SELECT nombre FROM productos WHERE id = ?', [$pid]);
        $p = dinero_de_formulario(((array)($post['precios'] ?? []))[$pid] ?? '', "Precio de $nombre");
        if ($p === null) throw new RuntimeException("Escribe el precio de $nombre.");
        $precios[(int)$pid] = $p;
        $subtotal += (float)$p * (int)$cant;
    }
    $tasa = is_scalar($post['iva_tasa'] ?? null) ? (string)(int)$post['iva_tasa'] : '0';
    if (!isset(TASAS_IVA[$tasa])) throw new RuntimeException('Elige si la nota lleva IVA.');
    $d = [
        'cliente_id' => (int)$cliente['id'],
        'linea_venta_id' => id_lista_valido($post['linea_venta_id'] ?? null, 'linea_venta', $actual ? (int)$actual['linea_venta_id'] : null, true, 'el teléfono donde se vendió'),
        'condiciones' => $txt('condiciones', 40) ?: null,
        'envio_via' => $txt('envio_via', 60) ?: null,
        'costo_envio' => importe_o_cero($post['costo_envio'] ?? '', 'Envío'),
        'descuento' => importe_o_cero($post['descuento'] ?? '', 'Descuento'),
        'iva_tasa' => $tasa . '.00',
        // Al editar, lo pagado no se cambia aquí: se registran o anulan pagos desde la nota.
        'anticipo' => $actual ? number_format((float)$actual['anticipo'], 2, '.', '') : importe_o_cero($post['anticipo'] ?? '', 'Anticipo'),
        'es_apartado' => !empty($post['es_apartado']) ? 1 : 0,
        'precios' => $precios,
    ];
    if ($d['es_apartado'] && !$actual && (float)$d['anticipo'] <= 0) throw new RuntimeException('Un apartado necesita un anticipo: escribe cuánto dejó.');
    if ((float)$d['descuento'] > $subtotal) throw new RuntimeException('El descuento no puede ser mayor que el subtotal.');
    $t = calcular_totales_nota($subtotal, $d);
    if ((float)$d['anticipo'] > $t['total'] + 0.001) throw new RuntimeException($actual ? 'El total no puede quedar por debajo de lo que ya pagó (' . texto_dinero($d['anticipo']) . ').' : 'El anticipo no puede ser mayor que el total.');
    return $d;
}

/** Cuentas de la nota a partir del subtotal y los datos de la venta (costo_envio, descuento, iva_tasa, anticipo). */
function calcular_totales_nota(float $subtotal, array $v): array
{
    $descuento = (float)($v['descuento'] ?? 0);
    $envio = (float)($v['costo_envio'] ?? 0);
    $tasa = (float)($v['iva_tasa'] ?? 0);
    $anticipo = (float)($v['anticipo'] ?? 0);
    $iva = round(($subtotal - $descuento) * $tasa / 100, 2);
    $total = round($subtotal - $descuento + $iva + $envio, 2);
    return ['subtotal' => round($subtotal, 2), 'descuento' => $descuento, 'iva' => $iva, 'tasa' => $tasa, 'envio' => $envio,
            'total' => $total, 'anticipo' => $anticipo, 'saldo' => round($total - $anticipo, 2)];
}

/** Totales de una venta guardada (con sus partidas de partidas_venta). */
function totales_nota(array $venta, array $partidas): array
{
    $subtotal = 0.0;
    foreach ($partidas as $p) $subtotal += (float)($p['precio_unitario'] ?? 0) * (int)$p['cantidad'];
    return calcular_totales_nota($subtotal, $venta);
}

/** Guarda en la venta lo propio de la nota (dentro de la transacción de registrar_venta / editar_venta). */
function guardar_datos_nota(int $venta_id, array $n): void
{
    q('UPDATE ventas SET es_nota = 1, es_apartado = ?, cliente_id = ?, linea_venta_id = ?, condiciones = ?, envio_via = ?,
                         costo_envio = ?, descuento = ?, iva_tasa = ?, anticipo = ? WHERE id = ?',
        [$n['es_apartado'], $n['cliente_id'], $n['linea_venta_id'], $n['condiciones'], $n['envio_via'],
         $n['costo_envio'], $n['descuento'], $n['iva_tasa'], $n['anticipo'], $venta_id]);
}

/** Canal de las notas: WhatsApp (por nombre; si no, el primero que pide teléfono). */
function canal_whatsapp_id(): ?int
{
    $id = valor("SELECT id FROM canales_venta WHERE activo = 1 AND nombre = 'WHATSAPP' LIMIT 1")
        ?: valor('SELECT id FROM canales_venta WHERE activo = 1 AND pide_telefono = 1 AND pide_cuenta_ml = 0 ORDER BY orden, id LIMIT 1');
    return $id ? (int)$id : null;
}

/** Formato de código de barras para JsBarcode según el código (UPC de 12, EAN de 13, si no CODE128). */
function formato_barras(string $codigo): string
{
    if (preg_match('/^\d{12}$/', $codigo)) return 'UPC';
    if (preg_match('/^\d{13}$/', $codigo)) return 'EAN13';
    return 'CODE128';
}

/* ---------- Resumen de notas (ventas y pagos por vendedor, teléfono y tarjeta) ---------- */

/** Notas de un periodo (por día de la venta), sin las canceladas, con sus cuentas. */
function notas_del_periodo(string $desde, string $hasta): array
{
    $out = [];
    foreach (filas("SELECT v.id, v.folio, v.estado, v.fecha_venta, v.costo_envio, v.descuento, v.iva_tasa, v.anticipo,
                           c.nombre cliente, tv.nombre vendedor, lv.nombre linea, lv.numero linea_numero, cp.nombre cuenta, cp.terminacion,
                           (SELECT COALESCE(SUM(vp.cantidad * COALESCE(vp.precio_unitario, 0)), 0) FROM venta_partidas vp WHERE vp.venta_id = v.id) subtotal,
                           (SELECT COALESCE(SUM(vp.cantidad), 0) FROM venta_partidas vp WHERE vp.venta_id = v.id) piezas
                      FROM ventas v
                      LEFT JOIN clientes c ON c.id = v.cliente_id
                      LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
                      LEFT JOIN lineas_venta lv ON lv.id = v.linea_venta_id
                      LEFT JOIN cuentas_pago cp ON cp.id = v.cuenta_pago_id
                     WHERE v.es_nota = 1 AND v.estado <> 'cancelada' AND v.fecha_venta BETWEEN ? AND ?
                     ORDER BY v.fecha_venta, v.id", [$desde, $hasta]) as $r) {
        $r['totales'] = calcular_totales_nota((float)$r['subtotal'], $r);
        $r['texto_linea'] = $r['linea'] ? ($r['linea_numero'] ? "{$r['linea']} · {$r['linea_numero']}" : $r['linea']) : 'SIN TELÉFONO';
        $r['texto_tarjeta'] = $r['cuenta'] ? texto_cuenta_pago($r['cuenta'], $r['terminacion']) : 'SIN PAGO REGISTRADO';
        $out[] = $r;
    }
    return $out;
}

/**
 * Resumen: por vendedor y por teléfono de venta: notas, piezas, total vendido, pagado y por cobrar
 * (saldo). Cada grupo va de mayor a menor venta. Los pagos por tarjeta salen de pagos_por_tarjeta().
 */
function resumen_notas(array $notas): array
{
    $vacio = ['notas' => 0, 'piezas' => 0, 'total' => 0.0, 'pagado' => 0.0, 'saldo' => 0.0];
    $res = ['vendedor' => [], 'linea' => [], 'todo' => $vacio];
    $sumar = function (array &$x, array $n): void {
        $x['notas']++;
        $x['piezas'] += (int)$n['piezas'];
        $x['total'] += $n['totales']['total'];
        $x['pagado'] += $n['totales']['anticipo'];
        $x['saldo'] += $n['totales']['saldo'];
    };
    foreach ($notas as $n) {
        $claves = ['vendedor' => $n['vendedor'] ?? 'SIN VENDEDOR', 'linea' => $n['texto_linea']];
        foreach ($claves as $grupo => $k) {
            if (!isset($res[$grupo][$k])) $res[$grupo][$k] = $vacio;
            $sumar($res[$grupo][$k], $n);
        }
        $sumar($res['todo'], $n);
    }
    foreach (['vendedor', 'linea'] as $g) uasort($res[$g], fn($a, $b) => $b['total'] <=> $a['total']);
    return $res;
}

/* ---------- Pagos de una nota (anticipo, abonos, liquidación) ---------- */

/** Pagos de la nota, del más viejo al más nuevo (también los anulados, marcados). */
function pagos_nota(int $venta_id): array
{
    return filas('SELECT np.*, cp.nombre cuenta, cp.terminacion, u.nombre registrado_nombre, ua.nombre anulado_nombre
                    FROM nota_pagos np
                    JOIN cuentas_pago cp ON cp.id = np.cuenta_pago_id
                    JOIN usuarios u ON u.id = np.registrado_por
                    LEFT JOIN usuarios ua ON ua.id = np.anulado_por
                   WHERE np.venta_id = ? ORDER BY np.fecha, np.id', [$venta_id]);
}

/** Saldo de una nota con lo que hay hoy en la base. */
function saldo_nota(array $venta): float
{
    return totales_nota($venta, filas('SELECT cantidad, precio_unitario FROM venta_partidas WHERE venta_id = ?', [(int)$venta['id']]))['saldo'];
}

/** Inserta el renglón del pago (sin tocar ventas.anticipo). Dentro de una transacción. */
function insertar_pago_nota(int $venta_id, string $importe, int $cuenta_pago_id, string $fecha, int $usuario_id, ?string $nota, ?string $id_cliente = null): int
{
    if (!valor('SELECT id FROM cuentas_pago WHERE id = ?', [$cuenta_pago_id])) throw new RuntimeException('Elige la tarjeta donde se recibió el pago.');
    q('INSERT INTO nota_pagos (venta_id, fecha, importe, cuenta_pago_id, nota, registrado_por, id_cliente) VALUES (?,?,?,?,?,?,?)',
        [$venta_id, $fecha, $importe, $cuenta_pago_id, $nota, $usuario_id, $id_cliente]);
    return (int)db()->lastInsertId();
}

/**
 * Registra un abono o la liquidación de una nota. No puede pasar del saldo.
 * Regresa el saldo que queda. Con el mismo $id_cliente no se registra dos veces.
 */
function registrar_pago_nota(int $venta_id, $importe_txt, $cuenta_pago_id, $fecha, int $usuario_id, string $nota = '', ?string $id_cliente = null): float
{
    if ($id_cliente !== null && valor('SELECT id FROM nota_pagos WHERE id_cliente = ?', [$id_cliente])) {
        return saldo_nota(fila('SELECT * FROM ventas WHERE id = ?', [$venta_id]));
    }
    $importe = dinero_de_formulario($importe_txt, 'Importe');
    if ($importe === null || (float)$importe <= 0) throw new RuntimeException('Escribe cuánto pagó.');
    $cuenta = id_lista_valido($cuenta_pago_id, 'cuenta_pago', null, true, 'la tarjeta donde se recibió el pago');
    $fecha = is_string($fecha) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? $fecha : date('Y-m-d');
    if ($fecha > date('Y-m-d')) throw new RuntimeException('El día del pago no puede ser futuro.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v || !$v['es_nota']) throw new RuntimeException('Esa nota de venta no existe.');
        if ($v['estado'] === 'cancelada') throw new RuntimeException('La nota está cancelada: ya no recibe pagos.');
        $saldo = saldo_nota($v);
        if ((float)$importe > $saldo + 0.001) throw new RuntimeException('El pago (' . texto_dinero($importe) . ') es mayor que el saldo (' . texto_dinero($saldo) . ').');
        $nota = mb_substr((string)mayus(trim($nota)), 0, 255);
        if ($nota === '') $nota = abs((float)$importe - $saldo) < 0.005 ? 'LIQUIDACIÓN' : 'ABONO';
        insertar_pago_nota($venta_id, $importe, (int)$cuenta, $fecha, $usuario_id, $nota, $id_cliente);
        q('UPDATE ventas SET anticipo = anticipo + ?, cuenta_pago_id = COALESCE(cuenta_pago_id, ?) WHERE id = ?', [$importe, $cuenta, $venta_id]);
        $queda = round($saldo - (float)$importe, 2);
        bitacora('nota_pago', usuario_nombre($usuario_id) . " registró un pago de " . texto_dinero($importe) . " en la nota {$v['folio']}"
            . ($queda <= 0 ? ($v['es_apartado'] ? ' y quedó LIQUIDADA: ya se puede surtir' : ' y quedó pagada') : '; saldo ' . texto_dinero($queda)), 'venta', $venta_id, $usuario_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        if ($id_cliente !== null && es_duplicado($ex)) return saldo_nota(fila('SELECT * FROM ventas WHERE id = ?', [$venta_id]));
        throw $ex;
    }
    return max(0.0, $queda);
}

/** Anula un pago capturado por error (queda en la nota y en la bitácora, ya no cuenta). */
function anular_pago_nota(int $pago_id, array $usuario, string $motivo): void
{
    $motivo = mb_substr((string)mayus(trim($motivo)), 0, 255);
    if ($motivo === '') throw new RuntimeException('Escribe por qué se anula el pago.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $p = fila('SELECT * FROM nota_pagos WHERE id = ? FOR UPDATE', [$pago_id]);
        if (!$p) throw new RuntimeException('Ese pago no existe.');
        if ($p['anulado']) throw new RuntimeException('Ese pago ya estaba anulado.');
        $v = fila('SELECT id, folio, estado FROM ventas WHERE id = ? FOR UPDATE', [$p['venta_id']]);
        if (in_array($v['estado'], ['surtida', 'empacada', 'despachada'], true)) throw new RuntimeException('La nota ya salió de bodega: el pago no se anula aquí.');
        q('UPDATE nota_pagos SET anulado = NOW(), anulado_por = ?, motivo_anulado = ? WHERE id = ?', [$usuario['id'], $motivo, $pago_id]);
        q('UPDATE ventas SET anticipo = GREATEST(0, anticipo - ?) WHERE id = ?', [$p['importe'], $v['id']]);
        bitacora('nota_pago', "{$usuario['nombre']} anuló un pago de " . texto_dinero($p['importe']) . " de la nota {$v['folio']}. Motivo: $motivo", 'venta', (int)$v['id'], (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/**
 * Un apartado no se surte mientras tenga saldo. Se llama dentro de confirmar_salida_venta
 * (con la venta ya bloqueada).
 */
function exigir_apartado_liquidado(array $venta): void
{
    if (empty($venta['es_apartado'])) return;
    $saldo = saldo_nota($venta);
    if ($saldo > 0.004) throw new RuntimeException('Es un apartado: falta liquidar ' . texto_dinero($saldo) . ' antes de surtirlo. Registra el pago en la nota.');
}

/**
 * Apartados abiertos (pendientes de surtir) con sus cuentas y si ya hay piezas para surtirlos:
 * llego = cada pieza tiene existencia suficiente contando lo que tienen apartado las otras ventas.
 */
function apartados_abiertos(): array
{
    $out = [];
    foreach (filas("SELECT v.id, v.folio, v.fecha_venta, v.costo_envio, v.descuento, v.iva_tasa, v.anticipo, c.nombre cliente, c.telefono,
                           tv.nombre vendedor,
                           (SELECT COALESCE(SUM(vp.cantidad * COALESCE(vp.precio_unitario, 0)), 0) FROM venta_partidas vp WHERE vp.venta_id = v.id) subtotal
                      FROM ventas v
                      LEFT JOIN clientes c ON c.id = v.cliente_id
                      LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
                     WHERE v.es_apartado = 1 AND v.estado = 'pendiente_surtir'
                     ORDER BY v.fecha_venta, v.id") as $r) {
        $r['totales'] = calcular_totales_nota((float)$r['subtotal'], $r);
        $r['productos'] = filas('SELECT p.nombre, vp.cantidad FROM venta_partidas vp JOIN productos p ON p.id = vp.producto_id WHERE vp.venta_id = ? ORDER BY vp.id', [$r['id']]);
        $r['llego'] = apartado_llego((int)$r['id']);
        $out[] = $r;
    }
    return $out;
}

/** Ya hay existencia para surtir la venta: a cada pieza le alcanza lo que no tienen apartado las demás ventas. */
function apartado_llego(int $venta_id): bool
{
    return (int)valor('SELECT COUNT(*) FROM venta_avance a JOIN productos p ON p.id = a.producto_id
                        WHERE a.venta_id = ? AND p.stock - (p.reservado - a.requeridas) < a.requeridas', [$venta_id]) === 0;
}

/** Pagos vigentes de un periodo (por día del pago), para "Pagos por tarjeta" del resumen. */
function pagos_del_periodo(string $desde, string $hasta): array
{
    return filas("SELECT np.importe, np.fecha, cp.nombre cuenta, cp.terminacion
                    FROM nota_pagos np
                    JOIN cuentas_pago cp ON cp.id = np.cuenta_pago_id
                    JOIN ventas v ON v.id = np.venta_id
                   WHERE np.anulado IS NULL AND v.estado <> 'cancelada' AND np.fecha BETWEEN ? AND ?", [$desde, $hasta]);
}

/** Pagos por tarjeta: [tarjeta => ['pagos' => n, 'importe' => x]], de mayor a menor. */
function pagos_por_tarjeta(array $pagos): array
{
    $out = [];
    foreach ($pagos as $p) {
        $k = texto_cuenta_pago($p['cuenta'], $p['terminacion']);
        $out[$k] ??= ['pagos' => 0, 'importe' => 0.0];
        $out[$k]['pagos']++;
        $out[$k]['importe'] += (float)$p['importe'];
    }
    uasort($out, fn($a, $b) => $b['importe'] <=> $a['importe']);
    return $out;
}
