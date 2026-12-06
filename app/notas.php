<?php
declare(strict_types=1);

/* ---------- Notas de venta (migración 007) ----------
   Una nota de venta ES una venta (ventas.es_nota = 1) con su propio folio N-00001: aparta piezas y
   sigue validar → surtir → empacar → despachar como cualquier venta, así el inventario siempre cuadra.
   Son las ventas de WhatsApp (el canal viene elegido). Además lleva cliente, precio por producto,
   condiciones, envío, descuento, IVA y anticipo, y se imprime con formato de nota (?p=nota_venta).
   Los datos del cliente se leen de `clientes` al mostrar o imprimir: si se corrigen, la nota sale
   corregida. La factura fiscal se hace fuera del sistema.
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
        'anticipo' => importe_o_cero($post['anticipo'] ?? '', 'Anticipo'),
        'precios' => $precios,
    ];
    if ((float)$d['descuento'] > $subtotal) throw new RuntimeException('El descuento no puede ser mayor que el subtotal.');
    $t = calcular_totales_nota($subtotal, $d);
    if ((float)$d['anticipo'] > $t['total'] + 0.001) throw new RuntimeException('El anticipo no puede ser mayor que el total.');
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
    q('UPDATE ventas SET es_nota = 1, cliente_id = ?, linea_venta_id = ?, condiciones = ?, envio_via = ?,
                         costo_envio = ?, descuento = ?, iva_tasa = ?, anticipo = ? WHERE id = ?',
        [$n['cliente_id'], $n['linea_venta_id'], $n['condiciones'], $n['envio_via'],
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
 * Resumen: por vendedor, por teléfono de venta y por tarjeta: notas, piezas, total vendido,
 * pagado (anticipo) y por cobrar (saldo). Cada grupo va de mayor a menor venta.
 */
function resumen_notas(array $notas): array
{
    $vacio = ['notas' => 0, 'piezas' => 0, 'total' => 0.0, 'pagado' => 0.0, 'saldo' => 0.0];
    $res = ['vendedor' => [], 'linea' => [], 'tarjeta' => [], 'todo' => $vacio];
    $sumar = function (array &$x, array $n): void {
        $x['notas']++;
        $x['piezas'] += (int)$n['piezas'];
        $x['total'] += $n['totales']['total'];
        $x['pagado'] += $n['totales']['anticipo'];
        $x['saldo'] += $n['totales']['saldo'];
    };
    foreach ($notas as $n) {
        $claves = ['vendedor' => $n['vendedor'] ?? 'SIN VENDEDOR', 'linea' => $n['texto_linea'], 'tarjeta' => $n['texto_tarjeta']];
        foreach ($claves as $grupo => $k) {
            if (!isset($res[$grupo][$k])) $res[$grupo][$k] = $vacio;
            $sumar($res[$grupo][$k], $n);
        }
        $sumar($res['todo'], $n);
    }
    foreach (['vendedor', 'linea', 'tarjeta'] as $g) uasort($res[$g], fn($a, $b) => $b['total'] <=> $a['total']);
    return $res;
}
