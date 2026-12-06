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
<?php $es_nota = !empty($v['es_nota']); ?>
<p><?php if ($es_nota && puede('ventas_registrar')): ?><a href="?p=notas">← Volver a notas de venta</a><?php else: ?><a href="?p=salidas&amp;estado=<?= e($estado) ?>">← Volver a salidas</a><?php endif; ?></p>
<div class="titulo-fila">
  <h1><?= $es_nota ? 'Nota de venta' : 'Venta' ?> <span class="mono"><?= e($v['folio']) ?></span>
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

<!-- Acción principal según el estado -->
<?php if ($estado === 'pendiente_surtir' && puede('ventas_validar')): ?>
  <section class="tarjeta accion-venta">
    <div>
      <strong>Puerta: <?= $escaneadas ?> de <?= $requeridas ?> piezas escaneadas</strong>
      <div class="barra-avance"><span style="width: <?= $requeridas ? round($escaneadas * 100 / $requeridas) : 0 ?>%"></span></div>
    </div>
    <div class="botones">
      <a class="btn btn-primario" href="?p=venta_validar&amp;id=<?= $vid ?>">Validar (escanear)</a>
      <?php if ($completa): ?>
        <form method="post" action="<?= $url ?>" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="confirmar">
          <button class="btn btn-primario">Confirmar salida</button></form>
      <?php endif; ?>
    </div>
    <?php if (!$completa && $es_admin && $escaneadas > 0): ?>
      <details class="detalle-accion">
        <summary class="link">Confirmar con faltantes (solo administrador)</summary>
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
    <strong>Ya salió de bodega. Falta empacarla.</strong>
    <form method="post" action="<?= $url ?>"><?= campo_csrf() ?><input type="hidden" name="accion" value="empacar">
      <button class="btn btn-primario">Marcar empacada</button></form>
  </section>
<?php elseif ($estado === 'empacada' && puede('ventas_empacar_despachar')): ?>
  <section class="tarjeta accion-venta">
    <strong>Empacada. Falta entregarla a paquetería.</strong>
    <form method="post" action="<?= $url ?>" class="fila-form">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="despachar">
      <label>Paquetería <span class="rojo">*</span>
        <select name="paqueteria_id" required>
          <option value="">Elige…</option>
          <?php foreach ($paqueterias as $id => $n): ?><option value="<?= (int)$id ?>"><?= e($n) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label class="campo-crece">Número de guía <span class="sutil">(opcional)</span><input name="guia" maxlength="80"></label>
      <button class="btn btn-primario">Marcar despachada</button>
    </form>
    <?php if (!$paqueterias): ?><p class="sutil">No hay paqueterías en Listas.</p><?php endif; ?>
  </section>
<?php endif; ?>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Datos</h2>
    <dl class="datos">
      <?php if ($es_nota): $tn = totales_nota($v, $partidas); $cli = cliente((int)$v['cliente_id']); ?>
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
      <dt>Validó (salida)</dt><dd><?= $quien_cuando($v['validada_nombre'], $v['validada']) ?></dd>
      <dt>Empacó</dt><dd><?= $quien_cuando($v['empacada_nombre'], $v['empacada']) ?></dd>
      <dt>Despachó</dt><dd><?= $quien_cuando($v['despachada_nombre'], $v['despachada']) ?></dd>
      <?php if ($v['paqueteria'] || $v['guia']): ?><dt>Paquetería</dt><dd><?= e(trim(($v['paqueteria'] ?? '') . ' ' . ($v['guia'] ? '· guía ' . $v['guia'] : ''))) ?></dd><?php endif; ?>
    </dl>
  </section>
</div>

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
