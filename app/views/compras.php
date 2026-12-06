<?php
/** Órdenes de compra: lista con búsqueda y filtros. */
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
?>
<div class="titulo-fila">
  <h1>Órdenes de compra</h1>
  <div class="acciones"><a class="btn btn-primario" href="?p=compras&amp;armar=1">Armar orden de compra</a></div>
</div>
<p class="sutil">Pedidos a proveedores. Se arman desde Por resurtir, se marcan como enviados y se reciben en Entradas eligiendo la orden.</p>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="compras">
    <?php foreach (['estado', 'proveedor'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Folio OC-00012 o producto" autocomplete="off">
  </form>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => $filtros]); ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Orden</th><th>Proveedor</th><th>Estado</th><th class="num">Productos</th><th class="num">Piezas</th><th class="num">Total</th><th>Creada</th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Sin órdenes de compra.', 'texto' => 'Ármalas desde Por resurtir con el botón "Armar orden de compra".']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $o): $id = (int)$o['id']; ?>
    <tr data-href="?p=compras&amp;id=<?= $id ?>" class="<?= $o['estado'] === 'cancelada' ? 'fila-inactiva' : '' ?>">
      <td class="celda-principal"><a href="?p=compras&amp;id=<?= $id ?>" class="mono fuerte"><?= e(folio_orden($id)) ?></a></td>
      <td data-etiqueta="Proveedor"><?= $o['proveedor'] ? e($o['proveedor']) : '<span class="sutil">Sin proveedor</span>' ?></td>
      <td data-etiqueta="Estado"><span class="chip chip-mini chip-orden-<?= e($o['estado']) ?>"><?= e(ESTADOS_ORDEN[$o['estado']]) ?></span></td>
      <td data-etiqueta="Productos" class="num"><?= (int)$o['productos'] ?></td>
      <td data-etiqueta="Piezas" class="num"><?php if (in_array($o['estado'], ['recibida_parcial', 'recibida'], true) || (int)$o['recibidas']): ?><?= (int)$o['recibidas'] ?> de <?php endif; ?><?= (int)$o['piezas'] ?></td>
      <td data-etiqueta="Total" class="num"><?= e(texto_dinero($o['total'])) ?></td>
      <td data-etiqueta="Creada"><?= e(fecha_corta($o['creada'])) ?><div class="mov-sub"><?= e($o['creada_por_nombre']) ?></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
