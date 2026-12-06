<?php
/** Ficha de una orden de compra: borrador editable, envío, recepción (desde Entradas), cancelación e impresión. */
$id = (int)$o['id'];
$estado = $o['estado'];
$borrador = $estado === 'borrador';
$url = '?p=compras&amp;id=' . $id;
$pedidas = array_sum(array_map(fn($x) => (int)$x['cantidad'], $partidas));
$recibidas = array_sum(array_map(fn($x) => max(0, (int)$x['recibido']), $partidas));
?>
<p class="no-imprimir"><a href="?p=compras">← Órdenes de compra</a></p>
<div class="titulo-fila">
  <h1>Orden <span class="mono"><?= e($folio) ?></span>
    <span class="chip chip-orden-<?= e($estado) ?>"><?= e(ESTADOS_ORDEN[$estado]) ?></span></h1>
  <div class="acciones">
    <button type="button" class="btn" onclick="window.print()">Imprimir</button>
    <a class="btn" href="<?= $url ?>&amp;csv=1">Exportar CSV</a>
  </div>
</div>

<div class="solo-imprimir">
  <strong><?= e(empresa_nombre()) ?></strong> · Orden de compra <?= e($folio) ?> · <?= e(date('d/m/Y', strtotime($o['creada']))) ?>
</div>

<section class="tarjeta datos-orden">
  <dl class="dos-col">
    <div><dt>Proveedor</dt><dd><?= $o['proveedor'] ? e($o['proveedor']) : '<span class="sutil">Sin proveedor</span>' ?>
      <?php $contacto = array_filter([$o['proveedor_contacto'] ?? null, $o['proveedor_telefono'] ?? null, $o['proveedor_email'] ?? null]); ?>
      <?php if ($contacto): ?><div class="mov-sub"><?= e(implode(' · ', $contacto)) ?></div><?php endif; ?></dd></div>
    <div><dt>Creada</dt><dd><?= e(fecha_corta($o['creada'])) ?> · <?= e($o['creada_por_nombre']) ?></dd></div>
    <?php if ($o['enviada']): ?><div><dt>Enviada</dt><dd><?= e(fecha_corta($o['enviada'])) ?></dd></div><?php endif; ?>
    <?php if ($o['recibida']): ?><div><dt>Recibida completa</dt><dd><?= e(fecha_corta($o['recibida'])) ?></dd></div><?php endif; ?>
    <?php if ($o['cancelada']): ?><div><dt>Cancelada</dt><dd><?= e(fecha_corta($o['cancelada'])) ?></dd></div><?php endif; ?>
    <div><dt>Piezas</dt><dd><?= $estado === 'borrador' ? $pedidas : "$recibidas de $pedidas recibidas" ?></dd></div>
    <div><dt>Total</dt><dd class="fuerte"><?= e(texto_dinero($totales['total'])) ?>
      <?php if ($totales['sin_costo']): ?><div class="mov-sub"><?= (int)$totales['sin_costo'] ?> producto(s) sin costo</div><?php endif; ?></dd></div>
    <?php if ($o['nota'] && !$borrador): ?><div><dt>Nota</dt><dd><?= e($o['nota']) ?></dd></div><?php endif; ?>
  </dl>
</section>

<?php if ($borrador): ?>
<form method="post" action="<?= $url ?>" class="tarjeta">
  <?= campo_csrf() ?><input type="hidden" name="accion" value="guardar">
  <div class="form-grid no-imprimir">
    <label>Proveedor
      <select name="proveedor_id">
        <option value="">Sin proveedor</option>
        <?php foreach ($proveedores as $pid => $nom): ?><option value="<?= (int)$pid ?>" <?= (int)$o['proveedor_id'] === (int)$pid ? 'selected' : '' ?>><?= e($nom) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Nota <span class="sutil">(opcional)</span><input name="nota" maxlength="255" value="<?= e((string)$o['nota']) ?>"></label>
  </div>
<?php endif; ?>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Producto</th><th>Código</th><th class="num">Pedido</th><th class="num">Costo unitario</th><th class="num">Importe</th><?php if (!$borrador): ?><th class="num">Recibido</th><?php endif; ?></tr></thead>
  <tbody>
  <?php if (!$partidas): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'La orden no tiene productos.', 'texto' => 'Cancélala o arma una nueva.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($partidas as $x): $pid = (int)$x['producto_id']; $rec = (int)$x['recibido']; ?>
    <tr class="<?= !$borrador && $rec >= (int)$x['cantidad'] ? 'fila-completa' : '' ?>">
      <td class="celda-principal"><a href="?p=producto&amp;id=<?= $pid ?>"><strong><?= e($x['nombre']) ?></strong></a>
        <?php if (descripcion_producto($x) !== ''): ?><div class="mov-sub"><?= e(descripcion_producto($x)) ?></div><?php endif; ?></td>
      <td data-etiqueta="Código" class="mono"><?= e($x['codigo'] ?: ($x['sku'] ?: '—')) ?></td>
      <?php if ($borrador): ?>
        <td data-etiqueta="Pedido" class="num"><input type="number" name="cantidad[<?= $pid ?>]" value="<?= (int)$x['cantidad'] ?>" min="0" max="100000" class="campo-cantidad" inputmode="numeric" aria-label="Cantidad de <?= e($x['nombre']) ?>"></td>
        <td data-etiqueta="Costo unitario" class="num"><input name="costo[<?= $pid ?>]" value="<?= e((string)$x['costo_unitario']) ?>" inputmode="decimal" class="campo-dinero" placeholder="0.00" aria-label="Costo de <?= e($x['nombre']) ?>"></td>
      <?php else: ?>
        <td data-etiqueta="Pedido" class="num"><?= (int)$x['cantidad'] ?></td>
        <td data-etiqueta="Costo unitario" class="num"><?= e(texto_dinero($x['costo_unitario'])) ?></td>
      <?php endif; ?>
      <td data-etiqueta="Importe" class="num"><?= $x['costo_unitario'] !== null ? e(texto_dinero((float)$x['costo_unitario'] * (int)$x['cantidad'])) : '—' ?></td>
      <?php if (!$borrador): ?>
        <td data-etiqueta="Recibido" class="num <?= $rec >= (int)$x['cantidad'] ? '' : ($rec > 0 ? 'fuerte' : 'sutil') ?>"><?= $rec ?><?= $rec >= (int)$x['cantidad'] ? ' ✓' : '' ?></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<?php if ($borrador): ?>
  <p class="sutil no-imprimir">Pon 0 en la cantidad para quitar un producto de la orden.</p>
  <div class="botones no-imprimir"><button class="btn btn-primario">Guardar cambios</button></div>
</form>
<?php endif; ?>

<div class="no-imprimir">
<?php if ($borrador && $partidas): ?>
  <section class="tarjeta accion-venta">
    <div><strong>¿Ya se la mandaste al proveedor?</strong><div class="sutil">Al marcarla como enviada ya no se edita y se puede recibir en Entradas. Guarda antes tus cambios.</div></div>
    <form method="post" action="<?= $url ?>" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="enviar">
      <button class="btn btn-primario">Marcar como enviada</button></form>
  </section>
<?php elseif (in_array($estado, ESTADOS_ORDEN_ABIERTA, true) && puede('entrada')): ?>
  <section class="tarjeta accion-venta">
    <div><strong>Cuando llegue la mercancía</strong><div class="sutil">Regístrala en Entradas eligiendo esta orden: cada producto que escanees se suma a lo recibido.</div></div>
    <a class="btn btn-primario" href="?p=entradas&amp;orden=<?= $id ?>">Recibir en Entradas</a>
  </section>
<?php endif; ?>

<?php if ($entradas): ?>
  <section class="seccion-tabla">
    <h2>Entradas de esta orden</h2>
    <?php parcial('tabla_movimientos', ['movimientos' => $entradas, 'deshacer' => true, 'recuperar' => false,
        'vacio_titulo' => '', 'vacio_texto' => '']); ?>
  </section>
<?php endif; ?>

<?php if (in_array($estado, ['borrador', 'enviada', 'recibida_parcial'], true)): ?>
  <details class="zona-peligro">
    <summary><?= $estado === 'recibida_parcial' ? 'Cancelar lo que falta por llegar' : 'Cancelar la orden' ?></summary>
    <form method="post" action="<?= $url ?>" class="form-grid" onsubmit="return confirm('¿Cancelar la orden <?= e($folio) ?>?')">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="cancelar">
      <?php if ($estado === 'recibida_parcial'): ?><p class="sutil">Lo que ya llegó se queda en el inventario; la orden deja de esperar el resto.</p><?php endif; ?>
      <label>Motivo <?= $borrador ? '<span class="sutil">(opcional)</span>' : '<span class="rojo">*</span>' ?>
        <input name="motivo" maxlength="200" <?= $borrador ? '' : 'required' ?>></label>
      <div><button class="btn link-rojo">Cancelar la orden</button></div>
    </form>
  </details>
<?php endif; ?>
</div>
