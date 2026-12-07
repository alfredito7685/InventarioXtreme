<?php
/** Lista para liquidar: productos con existencia que no se han vendido en $dias días (los de más dinero parado primero). */
$n = fn($x) => number_format((int)$x);
?>
<div class="titulo-fila">
  <h1>Sin movimiento <span class="sutil"><?= count($rows) ?> productos · <?= (int)$dias ?> días sin venderse</span></h1>
  <div class="acciones">
    <a class="btn" href="?p=reportes">‹ Reportes</a>
    <a class="btn" href="<?= e(url_pagina(['csv' => '1'])) ?>">Exportar CSV</a>
  </div>
</div>
<div class="chips">
  <?php foreach ([30, 60, 90, 180] as $d): ?>
    <a class="chip <?= $d === $dias ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['dias' => $d])) ?>"><?= $d ?> días</a>
  <?php endforeach; ?>
</div>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Producto</th><th class="num">Existencia</th><th>Última venta</th><?php if ($dinero): ?><th class="num">Costo</th><th class="num">Precio</th><th class="num">Valor a costo</th><?php endif; ?></tr></thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Todo se está moviendo.', 'texto' => 'Ningún producto con existencia lleva ' . (int)$dias . ' días sin venderse.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $x): ?>
    <tr>
      <td class="celda-principal"><a href="?p=producto&amp;id=<?= (int)$x['id'] ?>"><strong><?= e($x['nombre']) ?></strong></a><div class="mov-sub mono"><?= e((string)$x['sku']) ?></div></td>
      <td data-etiqueta="Existencia" class="num fuerte"><?= $n($x['stock']) ?></td>
      <td data-etiqueta="Última venta"><?= $x['ultima_venta'] ? e(hace_tiempo($x['ultima_venta'])) : '<span class="sutil">Nunca</span>' ?></td>
      <?php if ($dinero): ?>
        <td data-etiqueta="Costo" class="num"><?= e(texto_dinero($x['costo'])) ?></td>
        <td data-etiqueta="Precio" class="num"><?= e(texto_dinero($x['precio'])) ?></td>
        <td data-etiqueta="Valor a costo" class="num fuerte"><?= e(texto_dinero($x['valor'])) ?></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
