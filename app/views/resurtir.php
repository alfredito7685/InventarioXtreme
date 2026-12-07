<?php
/** Por resurtir: productos en su mínimo o agotados. */
$puede_editar = puede('editar_producto');
?>
<?php parcial('pestanas_grupo', ['grupo' => 'resurtir', 'actual' => 'resurtir']); ?>
<div class="titulo-fila">
  <h1>Por resurtir</h1>
  <div class="acciones">
    <?php if (puede('compras')): ?><a class="btn btn-primario" href="?p=compras&amp;armar=1">Armar orden de compra</a><?php endif; ?>
    <a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null, 'editar' => null])) ?>">Exportar CSV</a>
  </div>
</div>
<p class="sutil">Productos que llegaron a su cantidad mínima: hay que comprar más. Primero los agotados. El sugerido sale de la venta real.</p>
<?php if (puede_alguno('full_planear', 'full_preparar') && valor("SELECT 1 FROM publicaciones WHERE origen = 'ml' AND logistica = 'fulfillment' AND producto_id IS NOT NULL LIMIT 1")): ?>
  <p><a class="chip" href="?p=full&amp;tab=cobertura">Resurtir Full: publicaciones que se quedan sin piezas en los centros de ML →</a></p>
<?php endif; ?>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => ['piso', 'marca', 'color', 'tipo'], 'placeholder' => 'Busca por nombre, marca o código']); ?>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => $filtros]); ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Producto</th><th>Código</th><th>Ubicación</th><th class="num">Existencia</th><th>Mínimo</th><th class="num">Sugerido</th><th></th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Nada por resurtir.', 'texto' => 'Aquí aparecen los productos que llegan a su mínimo. Ponles un mínimo en su ficha para que avisen.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r): $id = (int)$r['id']; ?>
    <tr data-href="?p=producto&amp;id=<?= $id ?>">
      <td class="celda-principal">
        <a href="?p=producto&amp;id=<?= $id ?>"><strong><?= e($r['nombre']) ?></strong></a>
        <?php if (descripcion_producto($r) !== ''): ?><div class="mov-sub"><?= e(descripcion_producto($r)) ?></div><?php endif; ?>
        <?php if (isset($pedidos[$id])): ?><span class="chip chip-mini chip-aviso">Pedido en <?= e($pedidos[$id]) ?></span><?php endif; ?>
      </td>
      <td data-etiqueta="Código" class="mono"><?= $r['codigo'] ? e($r['codigo']) : '<span class="sutil">Sin código</span>' ?></td>
      <td data-etiqueta="Ubicación"><?= e(texto_ubicacion($r['piso'], $r['seccion']) ?: '—') ?></td>
      <td data-etiqueta="Existencia" class="num fuerte rojo"><?= (int)$r['stock'] ?><?= (int)$r['stock'] <= 0 ? ' <span class="chip chip-mini chip-rojo">Agotado</span>' : '' ?></td>
      <td data-etiqueta="Mínimo">
        <?php if ($puede_editar && $editar === $id): ?>
          <form method="post" class="fila-form sin-margen">
            <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
            <input type="number" name="stock_min" min="0" value="<?= (int)$r['stock_min'] ?>" class="campo-cantidad" aria-label="Mínimo" autofocus>
            <button class="btn btn-primario btn-chico">Guardar</button>
            <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => null])) ?>">Cancelar</a>
          </form>
        <?php else: ?>
          <span class="chip chip-aviso">Mín. <?= (int)$r['stock_min'] ?></span>
        <?php endif; ?>
      </td>
      <td data-etiqueta="Sugerido" class="num"><?= (int)$r['sugerido'] > 0 ? (int)$r['sugerido'] : '<span class="sutil">—</span>' ?></td>
      <td class="der celda-accion"><?php if ($puede_editar && $editar !== $id): ?><a class="btn btn-chico" href="<?= e(url_pagina(['editar' => $id])) ?>">✎ Editar mínimo</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
