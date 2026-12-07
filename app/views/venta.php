<?php
/** Ficha de una venta: datos, productos, avance de la puerta, acciones según estado y movimientos. */
$estado = $v['estado'];
$vid = (int)$v['id'];
$total = array_sum(array_map(fn($p) => (int)$p['cantidad'], $partidas));
$requeridas = array_sum(array_map(fn($a) => (int)$a['requeridas'], $avance));
$escaneadas = array_sum(array_map(fn($a) => (int)$a['escaneadas'], $avance));
$completa = $requeridas > 0 && $escaneadas >= $requeridas;
$url = '?p=venta&amp;id=' . $vid;
$quien_cuando = function (?string $nombre, ?string $fecha) { return $fecha ? e(($nombre ?: '—') . ' · ' . fecha_corta($fecha)) : '—'; };
?>
<?php
$es_nota = !empty($v['es_nota']);
$tn = $totales_nota;
$es_apartado = $es_nota && !empty($v['es_apartado']);
$falta_liquidar = $es_apartado && $estado === 'pendiente_surtir' && $tn['saldo'] > 0.004;
$llego = !$sin_turno;
?>
<p><?php if ($es_nota && puede('ventas_registrar')): ?><a href="?p=notas">← Volver a notas de venta</a><?php else: ?><a href="?p=salidas&amp;estado=<?= e($estado) ?>">← Volver a pedidos</a><?php endif; ?></p>
<div class="titulo-fila">
  <h1><?= $es_nota ? 'Nota de venta' : 'Venta' ?> <span class="mono"><?= e($v['folio']) ?></span>
    <?php if ($es_apartado): ?><span class="chip chip-apartado">Apartado</span><?php endif; ?>
    <span class="chip chip-estado-<?= e($estado) ?>"><?= e(etiqueta_estado_venta($estado)) ?></span></h1>
  <div class="acciones">
    <a class="btn" href="?p=nota_venta&amp;id=<?= $vid ?>" target="_blank">Nota de venta</a>
    <?php if ($estado === 'pendiente_surtir' && puede('ventas_registrar')): ?>
      <a class="btn" href="?p=<?= $es_nota ? 'nota_editar' : 'venta_editar' ?>&amp;id=<?= $vid ?>">✎ Editar</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($v['requiere_revision']): ?><div class="aviso aviso-error">Esta venta llegó por integración con algún producto que no se reconoció. Revísala.</div><?php endif; ?>
<?php if ($v['surtida_incompleta']): ?><div class="aviso aviso-aviso">Se confirmó con faltantes: solo se descontó lo escaneado.</div><?php endif; ?>
<?php if ($estado === 'cancelada'): ?>
  <div class="aviso aviso-error">Cancelada por <?= e($v['cancelada_nombre'] ?? '—') ?> el <?= e(fecha_corta($v['cancelada'])) ?>. Motivo: <?= e($v['motivo_cancelacion']) ?></div>
<?php endif; ?>

<?php if ($falta_liquidar): ?>
  <div class="aviso <?= $llego ? 'aviso-ok' : 'aviso-aviso' ?>">
    <strong>Apartado: falta liquidar <?= e(texto_dinero($tn['saldo'])) ?></strong> (pagado <?= e(texto_dinero($tn['anticipo'])) ?> de <?= e(texto_dinero($tn['total'])) ?>).
    <?= $llego ? 'Ya llegó el producto: avisa al cliente para que liquide y se pueda enviar.' : 'Esperando que llegue el producto.' ?>
    No se surte hasta quedar liquidado.
  </div>
<?php endif; ?>

<?php if ($sin_turno): ?>
  <div class="aviso aviso-aviso">
    <strong>Esperando su turno:</strong> no alcanza la existencia y las piezas son primero de las ventas que entraron antes.
    <ul class="lista-turno"><?php foreach ($sin_turno as $f): ?>
      <li><?= e($f['nombre']) ?>: pide <?= (int)$f['pide'] ?>, hay <?= (int)$f['stock'] ?> y antes esperan <?= (int)$f['antes'] ?> (<?= e((string)$f['folios_antes']) ?>).</li>
    <?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<!-- Acción principal según el estado -->
<?php if ($estado === 'pendiente_surtir' && puede('ventas_validar')): ?>
  <section class="tarjeta accion-venta">
    <div>
      <strong>Por surtir: <?= $escaneadas ?> de <?= $requeridas ?> piezas escaneadas</strong>
      <div class="barra-avance"><span style="width: <?= $requeridas ? round($escaneadas * 100 / $requeridas) : 0 ?>%"></span></div>
    </div>
    <div class="botones">
      <a class="btn btn-primario" href="?p=venta_validar&amp;id=<?= $vid ?>">Surtir (escanear)</a>
      <?php if ($completa && !$falta_liquidar): ?>
        <form method="post" action="<?= $url ?>" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="confirmar">
          <button class="btn btn-primario">Confirmar surtido</button></form>
      <?php endif; ?>
    </div>
    <?php if (!$completa && $es_admin && $escaneadas > 0): ?>
      <details class="detalle-accion">
        <summary class="link">Surtir con faltantes (solo administrador)</summary>
        <form method="post" action="<?= $url ?>" class="fila-form">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="confirmar">
          <label class="campo-crece">Motivo <span class="rojo">*</span><input name="motivo_forzar" required maxlength="255" placeholder="Ej. el cliente aceptó recibir menos piezas"></label>
          <button class="btn">Confirmar con <?= $requeridas - $escaneadas ?> faltantes</button>
        </form>
        <p class="sutil">Se descuenta solo lo escaneado y se libera lo apartado de lo que faltó.</p>
      </details>
    <?php endif; ?>
  </section>
<?php elseif ($estado === 'surtida' && puede('ventas_empacar_despachar')): ?>
  <section class="tarjeta accion-venta">
    <strong>Por empacar: ya se surtió (piezas escaneadas). Falta empacarlo.</strong>
    <form method="post" action="<?= $url ?>"><?= campo_csrf() ?><input type="hidden" name="accion" value="empacar">
      <button class="btn btn-primario">Marcar empacado</button></form>
  </section>
<?php elseif ($estado === 'empacada' && puede('ventas_empacar_despachar')): ?>
  <section class="tarjeta accion-venta">
    <strong>Por entregar: ya está empacado. Falta entregarlo a paquetería.</strong>
    <form method="post" action="<?= $url ?>" class="fila-form">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="despachar">
      <label>Paquetería <span class="rojo">*</span>
        <select name="paqueteria_id" required>
          <option value="">Elige…</option>
          <?php foreach ($paqueterias as $id => $n): ?><option value="<?= (int)$id ?>"><?= e($n) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label class="campo-crece">Número de guía <span class="sutil">(opcional)</span><input name="guia" maxlength="80"></label>
      <button class="btn btn-primario">Marcar entregado</button>
    </form>
    <?php if (!$paqueterias): ?><p class="sutil">No hay paqueterías en Listas.</p><?php endif; ?>
  </section>
<?php endif; ?>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Datos</h2>
    <dl class="datos">
      <?php if ($es_nota): $cli = cliente((int)$v['cliente_id']); ?>
        <dt>Cliente</dt><dd><?= $cli ? nl2br(e(texto_vendido_a($cli))) : '—' ?>
          <?php if ($cli && puede('ventas_registrar')): ?><div><a href="?p=clientes&amp;q=<?= e(rawurlencode((string)$cli['nombre'])) ?>&amp;editar=<?= (int)$cli['id'] ?>">✎ Editar datos del cliente</a></div><?php endif; ?></dd>
        <?php if ($cli && texto_enviar_a($cli) !== $cli['nombre']): ?><dt>Enviar a</dt><dd><?= nl2br(e(texto_enviar_a($cli))) ?></dd><?php endif; ?>
        <?php if ($v['condiciones']): ?><dt>Condiciones</dt><dd><?= e($v['condiciones']) ?></dd><?php endif; ?>
        <?php if ($v['envio_via']): ?><dt>Envío vía</dt><dd><?= e($v['envio_via']) ?></dd><?php endif; ?>
        <dt>Total</dt><dd class="fuerte"><?= e(texto_dinero($tn['total'])) ?><?php if ($tn['anticipo'] > 0): ?> · saldo <?= e(texto_dinero($tn['saldo'])) ?><?php endif; ?></dd>
      <?php endif; ?>
      <dt>Canal</dt><dd><?= e($v['canal']) ?><?= $v['cuenta_ml'] ? ' · ' . e($v['cuenta_ml']) : '' ?></dd>
      <?php if ($v['numero_venta']): ?><dt>Número de venta</dt><dd class="mono"><?= e($v['numero_venta']) ?></dd><?php endif; ?>
      <?php if ($v['telefono']): ?><dt>Teléfono</dt><dd><a href="tel:<?= e($v['telefono']) ?>"><?= e($v['telefono']) ?></a></dd><?php endif; ?>
      <dt>Día de la venta</dt><dd><?= e(date('d/m/Y', strtotime($v['fecha_venta']))) ?></dd>
      <dt>Vendió</dt><dd><?= e($v['vendedor'] ?? '—') ?></dd>
      <dt>Saca</dt><dd><?= e($v['surtidor'] ?? 'Sin asignar') ?></dd>
      <?php if ($v['linea_venta']): ?><dt>Teléfono de venta</dt><dd><?= e($v['linea_venta'] . ($v['linea_numero'] ? ' · ' . $v['linea_numero'] : '')) ?></dd><?php endif; ?>
      <dt>Pago</dt><dd><?= e(texto_cuenta_pago($v['cuenta_pago'], $v['cuenta_pago_terminacion'])) ?></dd>
      <?php if ($v['nota']): ?><dt>Nota</dt><dd><?= e($v['nota']) ?></dd><?php endif; ?>
    </dl>
  </section>
  <section class="tarjeta">
    <h2>Seguimiento</h2>
    <dl class="datos">
      <dt>Registró</dt><dd><?= $quien_cuando($v['registro_nombre'], $v['creado']) ?></dd>
      <dt>Surtió (escaneó)</dt><dd><?= $quien_cuando($v['validada_nombre'], $v['validada']) ?></dd>
      <dt>Empacó</dt><dd><?= $quien_cuando($v['empacada_nombre'], $v['empacada']) ?></dd>
      <dt>Entregó a paquetería</dt><dd><?= $quien_cuando($v['despachada_nombre'], $v['despachada']) ?></dd>
      <?php if ($v['paqueteria'] || $v['guia']): ?><dt>Paquetería</dt><dd><?= e(trim(($v['paqueteria'] ?? '') . ' ' . ($v['guia'] ? '· guía ' . $v['guia'] : ''))) ?></dd><?php endif; ?>
      <?php if ($v['cuenta_ml_id'] && !$v['es_full'] && $v['fecha_limite_despacho']): ?><dt>Hora de despacho</dt><dd class="<?= strtotime($v['fecha_limite_despacho']) < time() && $v['estado'] !== 'despachada' ? 'rojo fuerte' : '' ?>"><?= e($v['estado'] === 'despachada' ? fecha_corta($v['fecha_limite_despacho']) : (string)texto_despacho($v['fecha_limite_despacho'])) ?><?= $v['ml_atraso'] ? ' · ' . e($v['ml_atraso']) : '' ?></dd><?php endif; ?>
      <?php if (!empty($v['ml_kit_titulo'])): ?><dt>Kit de ML</dt><dd><span class="chip chip-mini">Kit de ML</span> <?= e($v['ml_kit_titulo']) ?> <span class="sutil">· una orden por componente</span></dd><?php endif; ?>
      <?php if (!empty($v['ml_split_desde'])): ?><dt>Paquete dividido</dt><dd class="fuerte">En división: Mercado Libre dividió el paquete <?= e(hace_tiempo($v['ml_split_desde'])) ?> y faltan sus envíos nuevos. La venta sigue activa.</dd><?php endif; ?>
      <?php if (!empty($envios_ml)): ?>
        <dt>Envíos en ML</dt>
        <dd><ul class="lista-simple">
          <?php foreach ($envios_ml as $en): $corte = $en['estado'] === 'cancelled'; ?>
            <li class="<?= $corte ? 'sutil' : '' ?>"><span class="mono"><?= e((string)$en['ml_shipment_id']) ?></span>
              · <?= e($corte && $en['subestado'] === 'pack_splitted' ? 'original, dividido' : str_replace('_', ' ', trim(($en['estado'] ?? '') . ($en['subestado'] ? ' · ' . $en['subestado'] : '')))) ?>
              <?= $en['guia'] ? ' · guía <span class="mono">' . e($en['guia']) . '</span>' : '' ?>
              <?= !$corte && $en['fecha_limite_despacho'] && !in_array($en['estado'], ML_ENVIO_SALIDO, true) ? ' · ' . e((string)texto_despacho($en['fecha_limite_despacho'])) : '' ?>
              <?= $en['guia_impresa'] ? ' · impresa ' . e(hace_tiempo($en['guia_impresa'])) : '' ?></li>
          <?php endforeach; ?>
        </ul></dd>
      <?php elseif ($v['ml_envio_estado']): ?><dt>Envío en ML</dt><dd><?= e(str_replace('_', ' ', $v['ml_envio_estado'] . ($v['ml_envio_subestado'] ? ' · ' . $v['ml_envio_subestado'] : ''))) ?><?= $v['guia_impresa'] ? ' · guía impresa ' . e(hace_tiempo($v['guia_impresa'])) : '' ?></dd><?php endif; ?>
      <?php if (puede('costos') && ($v['comision_ml'] !== null || $v['costo_envio_ml'] !== null)): ?><dt>Mercado Libre cobró</dt><dd>Comisión <?= e(texto_dinero((float)$v['comision_ml'])) ?> · envío <?= e(texto_dinero((float)$v['costo_envio_ml'])) ?></dd><?php endif; ?>
      <?php if ($v['cuenta_ml_id'] && $v['numero_venta'] && !$v['es_nota']): ?>
        <dt>Factura de ML</dt><dd><a href="?p=factura_ml&amp;venta=<?= (int)$v['id'] ?>&amp;formato=pdf">PDF</a> · <a href="?p=factura_ml&amp;venta=<?= (int)$v['id'] ?>&amp;formato=xml">XML</a></dd>
      <?php endif; ?>
      <?php if (puede('posventa') && ($rec = filas('SELECT claim_id, estado FROM reclamos_ml WHERE venta_id = ?', [(int)$v['id']]))): ?>
        <dt>Reclamos</dt><dd><a href="?p=posventa&amp;estado=todos"><?= e(implode(', ', array_map(fn($x) => $x['claim_id'] . ($x['estado'] === 'opened' ? ' (abierto)' : ''), $rec))) ?></a></dd>
      <?php endif; ?>
    </dl>
  </section>
</div>

<?php $evid = evidencias_de_venta((int)$v['id']); $n_evid = array_sum(array_map(fn($pasos) => count(array_filter($pasos)), $evid));
if ((telegram_activo() && !$v['es_full'] && $v['estado'] !== 'cancelada') || $n_evid): $mi_chat = telegram_chat_de((int)usuario()['id']); ?>
<section class="tarjeta" id="evidencia">
  <h2>Evidencia · <?= $n_evid ?> de 6 fotos</h2>
  <div class="evidencia-rejilla">
    <?php foreach ($evid as $etapa => $pasos): ?>
      <div class="evidencia-fila">
        <strong><?= e(ETAPAS_EVIDENCIA[$etapa]) ?></strong>
        <?php foreach ($pasos as $paso => $ev): ?>
          <?php if ($ev): ?>
            <a class="evidencia-casilla" href="?p=evidencia_tg&amp;id=<?= (int)$ev['id'] ?>" target="_blank" rel="noopener"><img src="?p=evidencia_tg&amp;id=<?= (int)$ev['id'] ?>" alt="<?= e(texto_evidencia($ev)) ?>" loading="lazy"><span class="mov-sub"><?= e(TEXTOS_PASO[$etapa][$paso]) ?></span></a>
          <?php else: ?>
            <span class="evidencia-casilla vacia"><span>Falta</span><span class="mov-sub"><?= e(TEXTOS_PASO[$etapa][$paso]) ?></span></span>
          <?php endif; ?>
        <?php endforeach; ?>
        <?php if (telegram_activo() && $mi_chat && $v['estado'] !== 'cancelada'): ?>
          <form method="post" action="?p=evidencia_enlace" target="_blank" class="en-linea"><?= campo_csrf() ?>
            <input type="hidden" name="venta" value="<?= (int)$v['id'] ?>"><input type="hidden" name="etapa" value="<?= e($etapa) ?>">
            <button class="btn btn-chico">Enviar evidencia (<?= e(mb_strtolower(ETAPAS_EVIDENCIA[$etapa])) ?>)</button></form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if (telegram_activo() && !$mi_chat): ?><p class="sutil">Para mandar fotos desde aquí, liga tu Telegram en <a href="?p=cuenta#telegram">Mi cuenta</a>. También puedes escribirle al bot el folio <span class="mono"><?= e($v['folio']) ?></span>.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($es_nota): $hay_tarjetas = (bool)$cuentas_pago; ?>
<section class="tarjeta" id="pagos">
  <h2>Pagos · pagado <?= e(texto_dinero($tn['anticipo'])) ?> de <?= e(texto_dinero($tn['total'])) ?></h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Día</th><th>Concepto</th><th>Tarjeta</th><th>Registró</th><th class="num">Importe</th><th></th></tr></thead>
    <tbody>
    <?php if (!$pagos): ?><tr class="fila-vacia"><td colspan="6"><span class="sutil">Todavía no hay pagos.</span></td></tr><?php endif; ?>
    <?php foreach ($pagos as $pg): $anulado = (bool)$pg['anulado']; ?>
      <tr class="<?= $anulado ? 'fila-inactiva' : '' ?>">
        <td class="celda-principal"><?= e(date('d/m/Y', strtotime($pg['fecha']))) ?></td>
        <td data-etiqueta="Concepto"><?= e((string)$pg['nota']) ?>
          <?php if ($anulado): ?><div class="mov-sub rojo">Anulado por <?= e($pg['anulado_nombre'] ?? '—') ?> el <?= e(fecha_corta($pg['anulado'])) ?>: <?= e($pg['motivo_anulado']) ?></div><?php endif; ?></td>
        <td data-etiqueta="Tarjeta"><?= e(texto_cuenta_pago($pg['cuenta'], $pg['terminacion'])) ?></td>
        <td data-etiqueta="Registró"><?= e($pg['registrado_nombre']) ?></td>
        <td data-etiqueta="Importe" class="num fuerte"><?= $anulado ? '<s>' . e(texto_dinero($pg['importe'])) . '</s>' : e(texto_dinero($pg['importe'])) ?></td>
        <td class="der celda-accion">
          <?php if (!$anulado && puede('ventas_cancelar') && in_array($estado, ['pendiente_surtir', 'cancelada'], true)): ?>
            <details class="detalle-accion">
              <summary class="link-rojo">Anular</summary>
              <form method="post" action="<?= $url ?>#pagos" class="fila-form" onsubmit="return confirm('¿Anular este pago? Deja de contar en la nota.')">
                <?= campo_csrf() ?><input type="hidden" name="accion" value="anular_pago"><input type="hidden" name="pago_id" value="<?= (int)$pg['id'] ?>">
                <label class="campo-crece">Motivo <span class="rojo">*</span><input name="motivo" required maxlength="255"></label>
                <button class="btn">Anular pago</button>
              </form>
            </details>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($estado !== 'cancelada' && $tn['saldo'] > 0.004 && puede('ventas_registrar')): ?>
    <form method="post" action="<?= $url ?>#pagos" class="fila-form form-pago">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="pago"><input type="hidden" name="id_cliente" value="<?= e(uuid_v4()) ?>">
      <label>Importe <span class="rojo">*</span><input name="importe" required inputmode="decimal" value="<?= e(number_format($tn['saldo'], 2, '.', '')) ?>" size="10"></label>
      <label>Tarjeta donde se recibió <span class="rojo">*</span>
        <select name="cuenta_pago_id" required>
          <option value="">Elige…</option>
          <?php foreach ($cuentas_pago as $cid => $cn): ?><option value="<?= (int)$cid ?>"<?= (int)$cid === (int)$v['cuenta_pago_id'] ? ' selected' : '' ?>><?= e($cn) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Día <input type="date" name="fecha" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
      <label class="campo-crece">Concepto <span class="sutil">(opcional)</span><input name="nota" maxlength="255" placeholder="Si se deja vacío: ABONO o LIQUIDACIÓN"></label>
      <button class="btn btn-primario">Registrar pago</button>
    </form>
    <?php if (!$hay_tarjetas): ?><p class="sutil">No hay tarjetas en Listas → Cuentas de pago.</p><?php endif; ?>
  <?php elseif ($estado !== 'cancelada' && $tn['saldo'] <= 0.004): ?>
    <p class="verde fuerte">Pagada completa.</p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="tarjeta">
  <h2>Productos · <?= $total ?> pz</h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Producto</th><th>Código</th><th class="num">Cantidad</th><?php if ($estado === 'pendiente_surtir'): ?><th class="num">Escaneadas</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($partidas as $p): ?>
      <tr>
        <td class="celda-principal">
          <?php if ($p['producto_id']): ?><a href="?p=producto&amp;id=<?= (int)$p['producto_id'] ?>"><?= e($p['nombre']) ?></a><?php else: ?>SKU <?= e((string)$p['sku_externo']) ?> <span class="chip chip-mini chip-rojo">Sin ligar</span><?php if (puede('integraciones')): ?> <a class="btn btn-chico" href="?p=integraciones&amp;partida=<?= (int)$p['id'] ?>">Elegir producto</a><?php endif; ?><?php endif; ?>
          <?php if (descripcion_producto($p) !== ''): ?><div class="mov-sub"><?= e(descripcion_producto($p)) ?></div><?php endif; ?>
          <?php if ($p['es_kit']): ?><div class="mov-sub">Kit: se escanea cada pieza</div><?php endif; ?>
        </td>
        <td data-etiqueta="Código" class="mono"><?= e($p['codigo'] ?? ($p['sku'] ?? '—')) ?></td>
        <td data-etiqueta="Cantidad" class="num fuerte"><?= (int)$p['cantidad'] ?></td>
        <?php if ($estado === 'pendiente_surtir'): ?><td data-etiqueta="Escaneadas" class="num"><?= $p['es_kit'] ? '—' : (int)$p['escaneadas'] ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<?php if ($movs): ?>
<section class="tarjeta">
  <h2>Movimientos de esta venta</h2>
  <?php parcial('tabla_movimientos', ['movimientos' => $movs]); ?>
</section>
<?php endif; ?>

<?php if ($historial): ?>
<section class="tarjeta">
  <h2>Historial <span class="sutil">(quién hizo cada cosa · solo administradores)</span></h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Fecha y hora</th><th>Usuario</th><th>Qué hizo</th></tr></thead>
    <tbody>
    <?php foreach ($historial as $h): ?>
      <tr>
        <td class="celda-principal mono"><?= e(date('d/m/y H:i', strtotime($h['creado']))) ?></td>
        <td data-etiqueta="Usuario"><?= e($h['nombre'] ?? '—') ?><div class="mov-sub"><?= e(TIPOS_BITACORA[$h['tipo']] ?? $h['tipo']) ?></div></td>
        <td data-etiqueta="Qué hizo" class="bitacora-detalle"><?= e($h['detalle']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif; ?>

<?php if (puede('ventas_cancelar') && in_array($estado, ['pendiente_surtir', 'surtida', 'empacada'], true)): ?>
<section class="tarjeta zona-peligro">
  <details>
    <summary class="link-rojo">Cancelar venta</summary>
    <form method="post" action="<?= $url ?>" class="fila-form" onsubmit="return confirm('¿Cancelar la venta <?= e($v['folio']) ?>? No se puede deshacer.')">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="cancelar">
      <label class="campo-crece">Motivo <span class="rojo">*</span><input name="motivo" required maxlength="255"></label>
      <button class="btn">Cancelar venta</button>
    </form>
    <p class="sutil"><?= $estado === 'pendiente_surtir' ? 'Se libera lo apartado.' : 'Las piezas que ya salieron regresan al inventario como devolución por cancelación.' ?></p>
  </details>
</section>
<?php endif; ?>
