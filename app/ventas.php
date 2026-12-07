<?php
declare(strict_types=1);

/* ---------- Ventas (3.5 y 5.4) ----------
   Una venta registrada NO descuenta: aparta (productos.reservado). Descuenta hasta que en la
   puerta se escanea cada pieza y se confirma la salida (regla de oro 4).
   El avance de la puerta se lleva por pieza física en venta_avance: un kit se abre en sus piezas.
   Siempre: reservado de un producto = SUM(venta_avance.requeridas) de sus ventas pendientes_surtir. */

const ESTADOS_VENTA = [
    // Un solo juego de nombres en toda la app: Por surtir → Por empacar → Por entregar → Entregado.
    'pendiente_surtir' => 'Por surtir',      // falta escanear las piezas y sacarlas del inventario
    'surtida' => 'Por empacar',              // ya se surtió (escaneó); falta empacar
    'empacada' => 'Por entregar',            // empacado; falta entregarlo a paquetería
    'despachada' => 'Entregado',             // ya se entregó a paquetería
    'cancelada' => 'Cancelado',
];

// Única tabla de transiciones permitidas: el ciclo avanza en un solo sentido.
// Una venta despachada ya no se cancela: si el cliente regresa algo, es una devolución.
const TRANSICIONES_VENTA = [
    'pendiente_surtir' => ['surtida', 'cancelada'],
    'surtida' => ['empacada', 'cancelada'],
    'empacada' => ['despachada', 'cancelada'],
    'despachada' => [],
    'cancelada' => [],
];

const CANTIDAD_MAXIMA_PARTIDA = 10000;

/* ---------- Lectura ---------- */

const SQL_VENTA = "SELECT v.*, c.nombre canal, c.pide_cuenta_ml, c.pide_numero_venta, c.pide_telefono,
                          cm.alias cuenta_ml, cp.nombre cuenta_pago, cp.terminacion cuenta_pago_terminacion,
                          lv.nombre linea_venta, lv.numero linea_numero, tv.nombre vendedor, ts.nombre surtidor,
                          pq.nombre paqueteria, ur.nombre registro_nombre, uv.nombre validada_nombre,
                          ue.nombre empacada_nombre, ud.nombre despachada_nombre, uc.nombre cancelada_nombre
                     FROM ventas v
                     JOIN canales_venta c ON c.id = v.canal_id
                     LEFT JOIN cuentas_ml cm ON cm.id = v.cuenta_ml_id
                     LEFT JOIN cuentas_pago cp ON cp.id = v.cuenta_pago_id
                     LEFT JOIN lineas_venta lv ON lv.id = v.linea_venta_id
                     LEFT JOIN trabajadores tv ON tv.id = v.vendedor_id
                     LEFT JOIN trabajadores ts ON ts.id = v.surtidor_id
                     LEFT JOIN paqueterias pq ON pq.id = v.paqueteria_id
                     LEFT JOIN usuarios ur ON ur.id = v.registrada_por
                     LEFT JOIN usuarios uv ON uv.id = v.validada_por
                     LEFT JOIN usuarios ue ON ue.id = v.empacada_por
                     LEFT JOIN usuarios ud ON ud.id = v.despachada_por
                     LEFT JOIN usuarios uc ON uc.id = v.cancelada_por";

function venta(int $id): ?array
{
    return fila(SQL_VENTA . ' WHERE v.id = ?', [$id]);
}

function partidas_venta(int $venta_id): array
{
    return filas(
        'SELECT vp.*, p.nombre, p.sku, p.es_kit, p.stock, p.reservado, mc.valor marca, co.valor color, ti.valor tipo_producto,
                ' . SQL_CODIGO_PRINCIPAL . ' codigo
           FROM venta_partidas vp
           LEFT JOIN productos p ON p.id = vp.producto_id
           LEFT JOIN catalogo mc ON mc.id = p.marca_id
           LEFT JOIN catalogo co ON co.id = p.color_id
           LEFT JOIN catalogo ti ON ti.id = p.tipo_id
          WHERE vp.venta_id = ? ORDER BY vp.id',
        [$venta_id]
    );
}

/** Avance por pieza física (lo que se escanea en la puerta). */
function avance_venta(int $venta_id): array
{
    return filas(
        'SELECT a.*, p.nombre, p.sku, ub.piso, ub.seccion, ' . SQL_CODIGO_PRINCIPAL . ' codigo
           FROM venta_avance a
           JOIN productos p ON p.id = a.producto_id
           LEFT JOIN ubicaciones ub ON ub.id = p.ubicacion_id
          WHERE a.venta_id = ? ORDER BY ub.piso, ub.seccion, p.nombre',
        [$venta_id]
    );
}

/** "V-00029" */
function etiqueta_estado_venta(string $estado): string
{
    return ESTADOS_VENTA[$estado] ?? $estado;
}

/** Texto del canal: "Mercado Libre · Cuenta 3 · 2000012345" */
function texto_canal_venta(array $v): string
{
    return implode(' · ', array_filter([$v['canal'] ?? null, $v['cuenta_ml'] ?? null, $v['numero_venta'] ?? null, $v['telefono'] ?? null]));
}

/**
 * Disponible = existencia − apartado. Un kit está disponible tantas veces como alcancen sus piezas.
 */
function disponible_producto(array $p): int
{
    if (empty($p['es_kit'])) return (int)$p['stock'] - (int)($p['reservado'] ?? 0);
    $min = null;
    foreach (filas('SELECT k.cantidad, p.stock, p.reservado FROM kit_piezas k JOIN productos p ON p.id = k.pieza_id WHERE k.kit_id = ?', [(int)$p['id']]) as $k) {
        $n = intdiv(max(0, (int)$k['stock'] - (int)$k['reservado']), max(1, (int)$k['cantidad']));
        $min = $min === null ? $n : min($min, $n);
    }
    return (int)$min;
}

/* ---------- Partidas → piezas ---------- */

/**
 * Abre las partidas [producto_id => cantidad] en piezas físicas:
 * [pieza_id => ['requeridas' => n, 'kits' => [kit_id => piezas que vienen de ese kit]]]
 */
function piezas_de_partidas(array $partidas): array
{
    $piezas = [];
    foreach ($partidas as $pid => $cant) {
        $p = fila('SELECT id, es_kit FROM productos WHERE id = ?', [(int)$pid]);
        if (!$p) continue;
        if ($p['es_kit']) {
            $k = piezas_kit((int)$pid);
            if (!$k) throw new RuntimeException('Un kit de la venta no tiene piezas registradas.');
            foreach ($k as $x) {
                $pz = (int)$x['pieza_id'];
                $n = (int)$cant * (int)$x['cantidad'];
                $piezas[$pz]['requeridas'] = ($piezas[$pz]['requeridas'] ?? 0) + $n;
                $piezas[$pz]['kits'][(int)$pid] = ($piezas[$pz]['kits'][(int)$pid] ?? 0) + $n;
            }
        } else {
            $piezas[(int)$pid]['requeridas'] = ($piezas[(int)$pid]['requeridas'] ?? 0) + (int)$cant;
            $piezas[(int)$pid]['kits'] = $piezas[(int)$pid]['kits'] ?? [];
        }
    }
    ksort($piezas); // siempre el mismo orden de bloqueo: evita bloqueos cruzados entre dos ventas
    return $piezas;
}

/** Suma (o resta) al apartado de cada pieza. Va dentro de la transacción de la venta. */
function ajustar_reservado(array $cambios): void
{
    ksort($cambios);
    foreach ($cambios as $pid => $n) {
        if ((int)$n === 0) continue;
        valor('SELECT id FROM productos WHERE id = ? FOR UPDATE', [(int)$pid]);
        q('UPDATE productos SET reservado = GREATEST(0, reservado + ?) WHERE id = ?', [(int)$n, (int)$pid]);
    }
    encolar_stock(array_keys(array_filter($cambios)));
}

/* ---------- Formulario ---------- */

/**
 * Valida los datos generales de la venta. Según el canal, la cuenta ML, el número de venta y el
 * teléfono son obligatorios; si el canal no los pide, se guardan vacíos.
 */
function datos_venta_de_formulario(array $post, ?array $actual): array
{
    $txt = fn(string $k, int $largo) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($post[$k] ?? null) ? (string)$post[$k] : '')), 0, $largo);
    $d = [];
    $d['vendedor_id'] = id_lista_valido($post['vendedor_id'] ?? null, 'trabajador', $actual ? (int)$actual['vendedor_id'] : null, true, 'quién hizo la venta');
    $d['surtidor_id'] = id_lista_valido($post['surtidor_id'] ?? null, 'trabajador', $actual ? (int)$actual['surtidor_id'] : null, false, 'quién va a hacer el paquete');

    $fecha = (string)($post['fecha_venta'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !checkdate((int)substr($fecha, 5, 2), (int)substr($fecha, 8, 2), (int)substr($fecha, 0, 4))) {
        throw new RuntimeException('Escribe el día de la venta.');
    }
    if ($fecha > date('Y-m-d')) throw new RuntimeException('El día de la venta no puede ser futuro.');
    if ($fecha < date('Y-m-d', strtotime('-1 year'))) throw new RuntimeException('El día de la venta es de hace más de un año: revísalo.');
    $d['fecha_venta'] = $fecha;

    $d['canal_id'] = id_lista_valido($post['canal_id'] ?? null, 'canal', $actual ? (int)$actual['canal_id'] : null, true, 'el canal de la venta');
    $canal = fila('SELECT * FROM canales_venta WHERE id = ?', [$d['canal_id']]);
    $d['cuenta_ml_id'] = $canal['pide_cuenta_ml']
        ? id_lista_valido($post['cuenta_ml_id'] ?? null, 'cuenta_ml', $actual ? (int)$actual['cuenta_ml_id'] : null, true, 'la cuenta de Mercado Libre')
        : null;
    $d['numero_venta'] = null;
    if ($canal['pide_numero_venta']) {
        $num = $txt('numero_venta', 60);
        if ($num === '') throw new RuntimeException('Escribe el número de venta.');
        $d['numero_venta'] = $num;
    }
    $d['telefono'] = null;
    if ($canal['pide_telefono']) {
        $tel = preg_replace('/\D/', '', (string)($post['telefono'] ?? ''));
        if (strlen($tel) === 12 && str_starts_with($tel, '52')) $tel = substr($tel, 2); // quita la lada de país
        if (strlen($tel) !== 10) throw new RuntimeException('El teléfono debe tener 10 dígitos.');
        $d['telefono'] = $tel;
    }
    $d['cuenta_pago_id'] = id_lista_valido($post['cuenta_pago_id'] ?? null, 'cuenta_pago', $actual ? (int)$actual['cuenta_pago_id'] : null, false, 'la cuenta del pago');
    $nota = $txt('nota', 255);
    $d['nota'] = $nota !== '' ? $nota : null;
    return $d;
}

/** partidas[producto_id] = cantidad → [producto_id => cantidad] validado. */
function partidas_de_formulario(array $post, ?int $venta_id = null): array
{
    $out = [];
    foreach ((array)($post['partidas'] ?? []) as $pid => $cant) {
        $pid = (int)$pid;
        $cant = entero(is_scalar($cant) ? $cant : 0);
        if ($pid <= 0 || $cant <= 0) continue;
        if ($cant > CANTIDAD_MAXIMA_PARTIDA) throw new RuntimeException('Revisa las cantidades: hay una demasiado grande.');
        $out[$pid] = ($out[$pid] ?? 0) + $cant; // un producto una sola vez por venta
    }
    if (!$out) throw new RuntimeException('Agrega al menos un producto a la venta.');
    // Productos activos; al editar se aceptan los que ya estaban aunque se hayan desactivado después.
    foreach ($out as $pid => $c) {
        $ok = valor('SELECT id FROM productos WHERE id = ? AND (activo = 1 OR id IN (SELECT producto_id FROM venta_partidas WHERE venta_id = ?))', [$pid, (int)$venta_id]);
        if (!$ok) throw new RuntimeException('Uno de los productos no existe o está desactivado.');
    }
    return $out;
}

/** Revisa que no esté ya registrada la misma venta (canal + cuenta + número). */
function validar_venta_no_repetida(array $d, ?int $ignorar_id): void
{
    if ($d['numero_venta'] === null) return;
    $otra = valor(
        'SELECT folio FROM ventas WHERE canal_id = ? AND cuenta_ml_id <=> ? AND numero_venta = ? AND id <> ?',
        [$d['canal_id'], $d['cuenta_ml_id'], $d['numero_venta'], (int)$ignorar_id]
    );
    if ($otra) throw new RuntimeException("Esa venta ya está registrada con el folio $otra.");
}

/** Siguiente folio "V-00001". Va dentro de la transacción de la venta: nunca deja huecos ni repite. */
function siguiente_folio(string $clave = 'venta', string $prefijo = 'V-'): string
{
    q('UPDATE folios SET ultimo = LAST_INSERT_ID(ultimo + 1) WHERE clave = ?', [$clave]);
    $n = (int)valor('SELECT LAST_INSERT_ID()');
    if ($n <= 0) throw new RuntimeException('No está configurado el folio "' . $clave . '" (¿falta correr la migración?).');
    return $prefijo . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
}

/* ---------- Registrar y editar ---------- */

/**
 * Registra la venta y aparta sus piezas en una sola transacción. Regresa el id.
 * Con el mismo $id_cliente regresa la venta que ya se había creado (doble envío).
 * $nota: si es nota de venta, lo que regresa datos_nota_de_formulario() (cliente, precios, envío, IVA…).
 */
function registrar_venta(array $d, array $partidas, int $usuario_id, ?string $id_cliente = null, string $origen = 'manual', ?array $nota = null): int
{
    if ($id_cliente !== null && ($ya = valor('SELECT id FROM ventas WHERE id_cliente = ?', [$id_cliente]))) return (int)$ya;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        validar_venta_no_repetida($d, null);
        $piezas = piezas_de_partidas($partidas);
        // Avisar (sin bloquear) si se pide más de lo disponible: puede haber piezas sin registrar.
        $rebasa = 0;
        foreach ($piezas as $pid => $x) {
            $f = fila('SELECT stock, reservado FROM productos WHERE id = ? FOR UPDATE', [$pid]);
            if ($x['requeridas'] > (int)$f['stock'] - (int)$f['reservado']) $rebasa = 1;
        }
        $folio = $nota ? siguiente_folio('nota', 'N-') : siguiente_folio();   // las notas llevan su propio folio
        q('INSERT INTO ventas (folio, canal_id, cuenta_ml_id, numero_venta, telefono, cuenta_pago_id, vendedor_id, surtidor_id,
                               fecha_venta, nota, origen, rebasa_disponible, registrada_por, id_cliente)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$folio, $d['canal_id'], $d['cuenta_ml_id'], $d['numero_venta'], $d['telefono'], $d['cuenta_pago_id'],
             $d['vendedor_id'], $d['surtidor_id'], $d['fecha_venta'], $d['nota'], $origen, $rebasa, $usuario_id, $id_cliente]);
        $id = (int)$pdo->lastInsertId();
        foreach ($partidas as $pid => $cant) {
            // En una nota, el precio es el que se capturó; el costo, el vigente del producto.
            $previo = $nota ? [$nota['precios'][(int)$pid], precio_costo_actual((int)$pid)[1]] : null;
            insertar_partida_venta($id, (int)$pid, (int)$cant, $previo);
        }
        if ($nota) {
            guardar_datos_nota($id, $nota);
            // El anticipo queda como el primer pago, con la tarjeta donde se recibió.
            if ((float)$nota['anticipo'] > 0) {
                if (!$d['cuenta_pago_id']) throw new RuntimeException('Elige la tarjeta donde se recibió el pago.');
                insertar_pago_nota($id, $nota['anticipo'], (int)$d['cuenta_pago_id'], $d['fecha_venta'], $usuario_id, 'ANTICIPO');
            }
        }
        foreach ($piezas as $pid => $x) {
            q('INSERT INTO venta_avance (venta_id, producto_id, requeridas) VALUES (?,?,?)', [$id, $pid, $x['requeridas']]);
        }
        ajustar_reservado(array_map(fn($x) => $x['requeridas'], $piezas));
        bitacora('venta_alta', usuario_nombre($usuario_id) . ' registró ' . ($nota ? 'la nota de venta' : 'la venta') . " $folio (" . array_sum($partidas) . ' pz)', 'venta', $id, $usuario_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        if ($id_cliente !== null && es_duplicado($ex) && ($ya = valor('SELECT id FROM ventas WHERE id_cliente = ?', [$id_cliente]))) return (int)$ya;
        if (es_duplicado($ex)) throw new RuntimeException('Esa venta ya está registrada (mismo canal, cuenta y número de venta).');
        throw $ex;
    }
    return $id;
}

/**
 * Edita una venta pendiente de surtir. Ajusta lo apartado con la diferencia y conserva el avance
 * de escaneo, salvo en las piezas donde la nueva cantidad queda por debajo de lo escaneado:
 * ahí el escaneo se reinicia. Regresa los avisos para el usuario.
 * $nota: en una nota de venta, los datos nuevos de la nota (precios, cliente, envío, IVA…).
 */
function editar_venta(int $venta_id, array $d, array $partidas, int $usuario_id, ?array $nota = null): array
{
    $avisos = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        if ($v['estado'] !== 'pendiente_surtir') throw new RuntimeException('Solo se edita un pedido que está por surtir.');
        if ($v['origen'] !== 'manual') throw new RuntimeException('Esta venta entró sola desde ' . ($v['origen'] === 'api_ml' ? 'Mercado Libre' : 'la página') . ': no se edita aquí. Si un renglón no tiene producto, resuélvelo en Integraciones → Ventas por revisar.');
        validar_venta_no_repetida($d, $venta_id);

        $antes_partidas = [];
        foreach (filas('SELECT producto_id, cantidad FROM venta_partidas WHERE venta_id = ?', [$venta_id]) as $r) $antes_partidas[(int)$r['producto_id']] = (int)$r['cantidad'];
        $antes = [];
        foreach (filas('SELECT producto_id, requeridas, escaneadas FROM venta_avance WHERE venta_id = ?', [$venta_id]) as $r) $antes[(int)$r['producto_id']] = $r;
        $nuevas = piezas_de_partidas($partidas);

        // Apartado: diferencia por pieza.
        $cambios = [];
        foreach ($antes as $pid => $r) $cambios[$pid] = -(int)$r['requeridas'];
        foreach ($nuevas as $pid => $x) $cambios[$pid] = ($cambios[$pid] ?? 0) + $x['requeridas'];
        ajustar_reservado($cambios);

        // Avance por pieza
        foreach ($antes as $pid => $r) {
            if (!isset($nuevas[$pid])) q('DELETE FROM venta_avance WHERE venta_id = ? AND producto_id = ?', [$venta_id, $pid]);
        }
        foreach ($nuevas as $pid => $x) {
            if (isset($antes[$pid])) {
                $esc = (int)$antes[$pid]['escaneadas'];
                if ($esc > $x['requeridas']) {
                    $esc = 0;
                    $avisos[] = 'Se reinició el escaneo de ' . valor('SELECT nombre FROM productos WHERE id = ?', [$pid]) . ': la cantidad nueva es menor a lo que ya se había escaneado.';
                }
                q('UPDATE venta_avance SET requeridas = ?, escaneadas = ? WHERE venta_id = ? AND producto_id = ?', [$x['requeridas'], $esc, $venta_id, $pid]);
            } else {
                q('INSERT INTO venta_avance (venta_id, producto_id, requeridas) VALUES (?,?,?)', [$venta_id, $pid, $x['requeridas']]);
            }
        }
        // Partidas: se reemplazan (la venta sigue en captura; la bitácora guarda el antes y el después).
        // Lo que ya estaba conserva el precio y costo con que se registró.
        $valores_previos = [];
        foreach (filas('SELECT producto_id, precio_unitario, costo_unitario FROM venta_partidas WHERE venta_id = ?', [$venta_id]) as $r) {
            $valores_previos[(int)$r['producto_id']] = [$r['precio_unitario'], $r['costo_unitario']];
        }
        q('DELETE FROM venta_partidas WHERE venta_id = ?', [$venta_id]);
        $precios_antes = array_map(fn($x) => $x[0], $valores_previos);
        foreach ($partidas as $pid => $cant) {
            $previo = $valores_previos[(int)$pid] ?? null;
            if ($nota) $previo = [$nota['precios'][(int)$pid], $previo[1] ?? precio_costo_actual((int)$pid)[1]];
            insertar_partida_venta($venta_id, (int)$pid, (int)$cant, $previo);
        }
        if ($nota) guardar_datos_nota($venta_id, $nota);
        sincronizar_escaneadas_partidas($venta_id);

        q('UPDATE ventas SET canal_id = ?, cuenta_ml_id = ?, numero_venta = ?, telefono = ?, cuenta_pago_id = ?, vendedor_id = ?,
                             surtidor_id = ?, fecha_venta = ?, nota = ? WHERE id = ?',
            [$d['canal_id'], $d['cuenta_ml_id'], $d['numero_venta'], $d['telefono'], $d['cuenta_pago_id'], $d['vendedor_id'],
             $d['surtidor_id'], $d['fecha_venta'], $d['nota'], $venta_id]);

        $cambios_txt = [];
        foreach (['canal_id' => 'canal', 'cuenta_ml_id' => 'cuenta ML', 'numero_venta' => 'número de venta', 'telefono' => 'teléfono',
                  'cuenta_pago_id' => 'cuenta de pago', 'vendedor_id' => 'vendedor', 'surtidor_id' => 'quién saca',
                  'fecha_venta' => 'día', 'nota' => 'nota'] as $c => $txt) {
            if ((string)$v[$c] !== (string)$d[$c]) $cambios_txt[] = "$txt " . antes_despues((string)$v[$c], (string)$d[$c]);
        }
        if ($antes_partidas != $partidas) $cambios_txt[] = 'productos ' . antes_despues(texto_partidas($antes_partidas), texto_partidas($partidas));
        if ($nota) {
            foreach ($nota['precios'] as $pid => $precio) {
                if (isset($precios_antes[$pid]) && (string)$precios_antes[$pid] !== (string)$precio) $cambios_txt[] = "precio #$pid " . antes_despues((string)$precios_antes[$pid], $precio);
            }
            foreach (['es_apartado' => 'apartado', 'cliente_id' => 'cliente', 'linea_venta_id' => 'teléfono de venta', 'condiciones' => 'condiciones', 'envio_via' => 'envío vía', 'costo_envio' => 'costo de envío',
                      'descuento' => 'descuento', 'iva_tasa' => 'IVA', 'anticipo' => 'anticipo'] as $c => $txt) {
                if ((string)$v[$c] !== (string)$nota[$c]) $cambios_txt[] = "$txt " . antes_despues((string)$v[$c], (string)$nota[$c]);
            }
        }
        if ($cambios_txt) bitacora('venta_cambio', usuario_nombre($usuario_id) . " editó la venta {$v['folio']}: " . implode('; ', $cambios_txt), 'venta', $venta_id, $usuario_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        if (es_duplicado($ex)) throw new RuntimeException('Ya existe otra venta con ese canal, cuenta y número de venta.');
        throw $ex;
    }
    return $avisos;
}

/** "3×#12, 1×#40" para la bitácora. */
function texto_partidas(array $partidas): string
{
    ksort($partidas);
    return implode(', ', array_map(fn($pid, $c) => "{$c}×#{$pid}", array_keys($partidas), $partidas));
}

/** venta_partidas.escaneadas = avance de su pieza (solo partidas que no son kit). */
function sincronizar_escaneadas_partidas(int $venta_id): void
{
    q('UPDATE venta_partidas vp
         JOIN productos p ON p.id = vp.producto_id AND p.es_kit = 0
         JOIN venta_avance a ON a.venta_id = vp.venta_id AND a.producto_id = vp.producto_id
          SET vp.escaneadas = LEAST(vp.cantidad, a.escaneadas)
        WHERE vp.venta_id = ?', [$venta_id]);
}

/** Nombre de un usuario (para textos de bitácora). */
function usuario_nombre(int $id): string
{
    $u = usuario();
    if ($u && (int)$u['id'] === $id) return $u['nombre'];
    return (string)(valor('SELECT nombre FROM usuarios WHERE id = ?', [$id]) ?: 'Sistema');
}

/* ---------- Validación en puerta ---------- */

/**
 * Un escaneo en la puerta. Regresa ['resultado' => ok|no_va|completa|no_encontrado|elegir, ...].
 *  - ok: el código es de la venta y faltaba: suma 1.
 *  - no_va: el producto no va en la venta (no suma; queda en chequeos).
 *  - completa: ya se escanearon todas las piezas de ese producto.
 *  - no_encontrado: el código no existe (queda en chequeos).
 *  - elegir: código compartido entre variantes y hay varias en la venta: el cliente manda producto_id.
 * El avance se guarda en el servidor: se puede seguir desde otro celular.
 */
function escanear_en_venta(int $venta_id, string $codigo, ?int $producto_id, int $usuario_id): array
{
    $codigo = limpiar_codigo($codigo);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT id, folio, estado FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        if ($v['estado'] !== 'pendiente_surtir') throw new RuntimeException('Este pedido ya no está por surtir.');
        $res = buscar_por_codigo($codigo);
        if ($producto_id) $res = array_values(array_filter($res, fn($r) => (int)$r['id'] === $producto_id));
        $avance = [];
        foreach (filas('SELECT producto_id, requeridas, escaneadas FROM venta_avance WHERE venta_id = ?', [$venta_id]) as $a) $avance[(int)$a['producto_id']] = $a;

        if (!$res) {
            q("INSERT INTO chequeos (codigo, producto_id, resultado, referencia, usuario_id, venta_id) VALUES (?,?,'no_encontrado',?,?,?)",
                [mb_substr($codigo, 0, 64), null, $v['folio'], $usuario_id, $venta_id]);
            $pdo->commit();
            return ['resultado' => 'no_encontrado', 'mensaje' => 'Código no registrado.'];
        }
        $en_venta = array_values(array_filter($res, fn($r) => isset($avance[(int)$r['id']])));
        if (!$en_venta) {
            q("INSERT INTO chequeos (codigo, producto_id, resultado, referencia, usuario_id, venta_id) VALUES (?,?,'no_coincide',?,?,?)",
                [mb_substr($codigo, 0, 64), (int)$res[0]['id'], $v['folio'], $usuario_id, $venta_id]);
            $pdo->commit();
            return ['resultado' => 'no_va', 'mensaje' => 'Este producto no va en la venta.', 'producto' => $res[0]['nombre']];
        }
        $pendientes = array_values(array_filter($en_venta, fn($r) => (int)$avance[(int)$r['id']]['escaneadas'] < (int)$avance[(int)$r['id']]['requeridas']));
        if (!$pendientes) {
            $pdo->commit();
            return ['resultado' => 'completa', 'mensaje' => 'Ya se escanearon todas las piezas de este producto.', 'producto' => $en_venta[0]['nombre']];
        }
        if (count($pendientes) > 1) {
            $pdo->commit();
            return ['resultado' => 'elegir', 'opciones' => array_map(fn($r) => ['id' => (int)$r['id'], 'nombre' => $r['nombre'], 'descripcion' => descripcion_producto($r)], $pendientes)];
        }
        $pid = (int)$pendientes[0]['id'];
        q('UPDATE venta_avance SET escaneadas = escaneadas + 1 WHERE venta_id = ? AND producto_id = ? AND escaneadas < requeridas', [$venta_id, $pid]);
        sincronizar_escaneadas_partidas($venta_id);
        $pdo->commit();
        $a = fila('SELECT requeridas, escaneadas FROM venta_avance WHERE venta_id = ? AND producto_id = ?', [$venta_id, $pid]);
        return ['resultado' => 'ok', 'producto_id' => $pid, 'producto' => $pendientes[0]['nombre'],
                'escaneadas' => (int)$a['escaneadas'], 'requeridas' => (int)$a['requeridas'], 'completa' => venta_completa($venta_id)];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
}

function venta_completa(int $venta_id): bool
{
    return !valor('SELECT 1 FROM venta_avance WHERE venta_id = ? AND escaneadas < requeridas LIMIT 1', [$venta_id]);
}

/** Vuelve a cero el escaneo de una venta pendiente (por ejemplo, si se armó mal el paquete). */
function reiniciar_escaneo_venta(int $venta_id, int $usuario_id): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT folio, estado FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v || $v['estado'] !== 'pendiente_surtir') throw new RuntimeException('Solo se reinicia el escaneo de un pedido que está por surtir.');
        q('UPDATE venta_avance SET escaneadas = 0 WHERE venta_id = ?', [$venta_id]);
        q('UPDATE venta_partidas SET escaneadas = 0 WHERE venta_id = ?', [$venta_id]);
        bitacora('venta_cambio', usuario_nombre($usuario_id) . " reinició el escaneo de la venta {$v['folio']}", 'venta', $venta_id, $usuario_id);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/* ---------- Estados ---------- */

/**
 * Único lugar donde cambia el estado de una venta. Va DENTRO de una transacción y con la venta
 * bloqueada (SELECT … FOR UPDATE). Valida la transición y guarda quién y cuándo.
 * $extra: columnas adicionales (paqueteria_id, guia, motivo_cancelacion, surtida_incompleta).
 */
function cambiar_estado_venta(array $venta, string $nuevo, int $usuario_id, array $extra = []): void
{
    if (!db()->inTransaction()) throw new LogicException('cambiar_estado_venta() va dentro de una transacción.');
    $de = $venta['estado'];
    if (!in_array($nuevo, TRANSICIONES_VENTA[$de] ?? [], true)) {
        if ($nuevo === 'cancelada' && $de === 'despachada') throw new RuntimeException('Una venta despachada ya no se cancela. Si el cliente regresa el producto, registra una devolución.');
        throw new RuntimeException('No se puede pasar de "' . etiqueta_estado_venta($de) . '" a "' . etiqueta_estado_venta($nuevo) . '".');
    }
    $quien = ['surtida' => ['validada_por', 'validada'], 'empacada' => ['empacada_por', 'empacada'],
              'despachada' => ['despachada_por', 'despachada'], 'cancelada' => ['cancelada_por', 'cancelada']][$nuevo];
    $permitidas = ['paqueteria_id', 'guia', 'motivo_cancelacion', 'surtida_incompleta'];
    $sets = ['estado = ?', "{$quien[0]} = ?", "{$quien[1]} = NOW()"];
    $par = [$nuevo, $usuario_id];
    foreach ($extra as $c => $val) {
        if (!in_array($c, $permitidas, true)) throw new LogicException("Columna no permitida: $c");
        $sets[] = "$c = ?";
        $par[] = $val;
    }
    $par[] = (int)$venta['id'];
    $par[] = $de;
    $st = q('UPDATE ventas SET ' . implode(', ', $sets) . ' WHERE id = ? AND estado = ?', $par);
    if ($st->rowCount() !== 1) throw new RuntimeException('La venta cambió mientras tanto. Recarga la página.');
}

/**
 * Confirmar salida: crea las salidas (por pieza, ligadas a la venta), libera lo apartado y deja la
 * venta surtida. Sin todo escaneado solo un admin la confirma ("forzar"), con motivo: se descuenta
 * solo lo escaneado y se libera lo que faltó.
 */
/**
 * Turno por orden de entrada: cuando no alcanza la existencia para todas las ventas pendientes de un
 * producto, las piezas le tocan primero a la venta que entró antes (menor id). Regresa las piezas de
 * esta venta que todavía no le alcanzan: pide (requeridas o escaneadas), stock, antes (lo que piden las
 * ventas pendientes que entraron antes) y sus folios.
 */
function piezas_sin_turno(int $venta_id, string $campo = 'requeridas'): array
{
    $campo = $campo === 'escaneadas' ? 'escaneadas' : 'requeridas';
    $antes = "FROM venta_avance a2 JOIN ventas v2 ON v2.id = a2.venta_id
              WHERE a2.producto_id = a.producto_id AND v2.estado = 'pendiente_surtir' AND v2.id < a.venta_id";
    return filas("SELECT p.id, p.nombre, p.stock, a.$campo pide,
                         (SELECT COALESCE(SUM(a2.requeridas), 0) $antes) antes,
                         (SELECT GROUP_CONCAT(v2.folio ORDER BY v2.id SEPARATOR ', ') $antes) folios_antes
                    FROM venta_avance a JOIN productos p ON p.id = a.producto_id
                   WHERE a.venta_id = ? AND a.$campo > 0
                  HAVING pide > GREATEST(0, stock - antes)
                   ORDER BY p.nombre", [$venta_id]);
}

/** Texto para avisar qué piezas le tocan primero a otras ventas. */
function texto_sin_turno(array $faltan): string
{
    return implode(' ', array_map(fn($f) => "{$f['nombre']}: hay {$f['stock']} y antes esperan {$f['antes']} ({$f['folios_antes']}).", $faltan));
}

function confirmar_salida_venta(int $venta_id, array $usuario, ?string $motivo_forzar = null): array
{
    $motivo_forzar = $motivo_forzar !== null ? mb_substr(trim($motivo_forzar), 0, 255) : null;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        if ($v['estado'] !== 'pendiente_surtir') throw new RuntimeException('Este pedido ya no está por surtir.');
        exigir_apartado_liquidado($v);   // un apartado no sale de bodega con saldo
        if ($v['requiere_revision']) throw new RuntimeException('Esta venta tiene renglones sin producto: primero di qué producto es en Integraciones → Ventas por revisar.');
        $avance = filas('SELECT * FROM venta_avance WHERE venta_id = ? ORDER BY producto_id', [$venta_id]);
        // Se bloquean los productos (en orden, sin abrazos mortales) y se respeta el turno: si no alcanza
        // para todas, las piezas son de las ventas que entraron antes.
        foreach ($avance as $a) fila('SELECT id FROM productos WHERE id = ? FOR UPDATE', [$a['producto_id']]);
        if ($sin_turno = piezas_sin_turno($venta_id, 'escaneadas')) {
            throw new RuntimeException('Estas piezas le tocan primero a ventas que entraron antes. ' . texto_sin_turno($sin_turno));
        }
        $faltan = array_sum(array_map(fn($a) => (int)$a['requeridas'] - (int)$a['escaneadas'], $avance));
        $escaneadas = array_sum(array_map(fn($a) => (int)$a['escaneadas'], $avance));
        $forzada = $faltan > 0;
        if ($forzada) {
            if ($usuario['rol'] !== 'admin') throw new RuntimeException("Faltan $faltan piezas por escanear. Solo un administrador puede confirmar con faltantes.");
            if (!$motivo_forzar) throw new RuntimeException('Escribe el motivo para confirmar con faltantes.');
            if ($escaneadas === 0) throw new RuntimeException('No se ha escaneado ninguna pieza. Si la venta no va a salir, cancélala.');
        }

        // De qué kit viene cada pieza (si viene de uno solo), para el kardex.
        $kits_de = [];
        foreach (piezas_de_partidas(array_column(filas('SELECT producto_id, cantidad FROM venta_partidas WHERE venta_id = ? AND producto_id IS NOT NULL', [$venta_id]), 'cantidad', 'producto_id')) as $pid => $x) {
            $directa = (int)$x['requeridas'] - array_sum($x['kits']);
            $kits_de[$pid] = ($directa === 0 && count($x['kits']) === 1) ? (int)array_key_first($x['kits']) : null;
        }
        $ops = [];
        $liberar = [];
        foreach ($avance as $a) {
            $pid = (int)$a['producto_id'];
            $liberar[$pid] = -(int)$a['requeridas'];
            if ((int)$a['escaneadas'] > 0) {
                $ops[] = ['producto_id' => $pid, 'tipo' => 'salida', 'cantidad' => (int)$a['escaneadas'], 'referencia' => $v['folio'],
                          'venta_id' => $venta_id, 'kit_id' => $kits_de[$pid] ?? null,
                          'nota' => $forzada ? 'Salida con faltantes' : null];
            }
        }
        ajustar_reservado($liberar);
        $creados = $ops ? registrar_movimientos($ops, (int)$usuario['id']) : [];
        cambiar_estado_venta($v, 'surtida', (int)$usuario['id'], $forzada ? ['surtida_incompleta' => 1] : []);
        bitacora($forzada ? 'venta_forzada' : 'venta_surtida',
            $usuario['nombre'] . ($forzada ? " confirmó la venta {$v['folio']} con $faltan piezas faltantes. Motivo: $motivo_forzar"
                                           : " confirmó la salida de la venta {$v['folio']} ($escaneadas pz)"),
            'venta', $venta_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    evaluar_alertas_de($creados);
    return $creados;
}

/** Marca empacada (una o varias desde la lista). */
function marcar_empacada(int $venta_id, array $usuario): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        cambiar_estado_venta($v, 'empacada', (int)$usuario['id']);
        bitacora('venta_estado', $usuario['nombre'] . " marcó empacada la venta {$v['folio']}", 'venta', $venta_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Marca despachada con la paquetería (de la lista) y la guía (opcional). */
function marcar_despachada(int $venta_id, array $usuario, $paqueteria_id, string $guia): void
{
    $paq = id_lista_valido($paqueteria_id, 'paqueteria', null, true, 'la paquetería');
    $guia = mb_substr(trim($guia), 0, 80);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        exigir_evidencia_empaque($v);
        cambiar_estado_venta($v, 'despachada', (int)$usuario['id'], ['paqueteria_id' => $paq, 'guia' => $guia !== '' ? $guia : null]);
        bitacora('venta_estado', $usuario['nombre'] . " entregó a paquetería el pedido {$v['folio']}" . ($guia !== '' ? " (guía $guia)" : ''), 'venta', $venta_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/**
 * Cancela (solo admin, motivo obligatorio). Pendiente: libera lo apartado. Surtida o empacada: regresa
 * cada pieza con una devolución por_cancelacion ligada a la venta. Nada se borra.
 */
function cancelar_venta(int $venta_id, array $usuario, string $motivo): array
{
    if ($usuario['rol'] !== 'admin') throw new RuntimeException('Solo un administrador cancela ventas.');
    $motivo = mb_substr(trim($motivo), 0, 255);
    if ($motivo === '') throw new RuntimeException('Escribe el motivo de la cancelación.');
    $creados = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $v = fila('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$venta_id]);
        if (!$v) throw new RuntimeException('Venta no encontrada.');
        if ($v['estado'] === 'pendiente_surtir') {
            $liberar = [];
            foreach (filas('SELECT producto_id, requeridas FROM venta_avance WHERE venta_id = ?', [$venta_id]) as $a) $liberar[(int)$a['producto_id']] = -(int)$a['requeridas'];
            ajustar_reservado($liberar);
        } elseif (in_array($v['estado'], ['surtida', 'empacada'], true)) {
            $salidas = filas(
                "SELECT m.* FROM movimientos m
                  WHERE m.venta_id = ? AND m.tipo = 'salida' AND m.cantidad < 0 AND m.revierte_id IS NULL
                    AND NOT EXISTS (SELECT 1 FROM movimientos r WHERE r.revierte_id = m.id)
                  ORDER BY m.producto_id",
                [$venta_id]);
            $ops = array_map(fn($m) => [
                'producto_id' => (int)$m['producto_id'], 'tipo' => 'devolucion', 'cantidad' => -(int)$m['cantidad'],
                'referencia' => $v['folio'], 'venta_id' => $venta_id, 'kit_id' => $m['kit_id'], 'por_cancelacion' => true,
                'motivo' => 'Cancelación ' . $v['folio'], 'nota' => $motivo,
            ], $salidas);
            if ($ops) $creados = registrar_movimientos($ops, (int)$usuario['id']);
        }
        cambiar_estado_venta($v, 'cancelada', (int)$usuario['id'], ['motivo_cancelacion' => $motivo]);
        bitacora('venta_cancelada', $usuario['nombre'] . ' canceló ' . ($v['es_nota'] ? 'la nota' : 'la venta') . " {$v['folio']} (estaba " . mb_strtolower(etiqueta_estado_venta($v['estado'])) . "). Motivo: $motivo",
            'venta', $venta_id, (int)$usuario['id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    evaluar_alertas_de($creados);
    return $creados;
}

/* ---------- Devoluciones ligadas a una venta (5.5) ---------- */

/** Venta por folio ("V-00012", "12" o una nota "N-00003") o por número de venta del canal. */
function venta_por_referencia(string $ref): ?array
{
    $ref = trim($ref);
    if ($ref === '') return null;
    $folio = preg_match('/^(?:([VN])-?)?0*(\d{1,9})$/i', $ref, $m) ? strtoupper($m[1] ?: 'V') . '-' . str_pad($m[2], 5, '0', STR_PAD_LEFT) : null;
    $v = $folio ? fila(SQL_VENTA . ' WHERE v.folio = ?', [$folio]) : null;
    if (!$v) $v = fila(SQL_VENTA . " WHERE v.numero_venta = ? ORDER BY v.estado = 'cancelada', v.id DESC LIMIT 1", [$ref]);
    return $v ?: null;
}

/**
 * Por pieza: cuánto salió en la venta y cuánto ya regresó (devoluciones de clientes y por cancelación). [pieza_id => ['salio' => n, 'devuelto' => n, 'nombre' => …]]
 */
function devoluciones_posibles(int $venta_id): array
{
    $out = [];
    foreach (filas(
        "SELECT m.producto_id, p.nombre,
                SUM(CASE WHEN m.tipo = 'salida' THEN -m.cantidad ELSE 0 END) salio,
                SUM(CASE WHEN m.tipo = 'devolucion' THEN m.cantidad ELSE 0 END) devuelto
           FROM movimientos m JOIN productos p ON p.id = m.producto_id
          WHERE m.venta_id = ? AND m.tipo IN ('salida','devolucion')
          GROUP BY m.producto_id, p.nombre", [$venta_id]) as $r) {
        $out[(int)$r['producto_id']] = ['salio' => (int)$r['salio'], 'devuelto' => (int)$r['devuelto'], 'nombre' => $r['nombre']];
    }
    return $out;
}

/** Revisa que la devolución no pase de lo que salió en esa venta. Lanza el error si pasa. */
function validar_devolucion_de_venta(array $venta, int $producto_id, int $cantidad): void
{
    $posibles = devoluciones_posibles((int)$venta['id']);
    if (!$posibles) throw new RuntimeException("De la venta {$venta['folio']} todavía no ha salido nada: no hay qué devolver.");
    $piezas = piezas_de_partidas([$producto_id => $cantidad]);
    foreach ($piezas as $pid => $x) {
        if (!isset($posibles[$pid])) throw new RuntimeException("Ese producto no salió en la venta {$venta['folio']}.");
        $queda = $posibles[$pid]['salio'] - $posibles[$pid]['devuelto'];
        if ($x['requeridas'] > $queda) {
            throw new RuntimeException("De {$posibles[$pid]['nombre']} en la venta {$venta['folio']} se pueden devolver $queda piezas como máximo.");
        }
    }
}

/**
 * Guarda una partida con el precio y el costo vigentes del producto (o los de antes, al editar),
 * para que el panel en dinero no cambie si después cambia el precio.
 */
function insertar_partida_venta(int $venta_id, int $producto_id, int $cantidad, ?array $previo = null): void
{
    [$precio, $costo] = $previo ?? precio_costo_actual($producto_id);
    q('INSERT INTO venta_partidas (venta_id, producto_id, cantidad, precio_unitario, costo_unitario) VALUES (?,?,?,?,?)',
        [$venta_id, $producto_id, $cantidad, $precio, $costo]);
}
