<?php
/**
 * Por resurtir (idea 3): productos en su mínimo o agotados, con el mínimo sugerido al lado (antes era otra pantalla)
 * y la cantidad a comprar. Se palomean y "Armar orden de compra (n)" crea la orden en borrador.
 */
$puede_editar = puede('editar_producto');
$puede_comprar = puede('compras');
$volver = url_pagina();
$chips = ['todos' => 'Todos', 'agotados' => 'Agotados', 'rapidos' => 'Se acaban rápido', 'ajustar' => 'Mínimo por ajustar'];
if (puede('sugeridos')) $chips['sugeridos'] = 'Mínimos sugeridos · todos los productos';
?>
<div class="titulo-fila">
  <h1>Por resurtir <span class="sutil"><?= (int)$cuantos['todos'] ?> productos</span></h1>
  <div class="acciones">
    <a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null, 'editar' => null])) ?>">Exportar CSV</a>
    <?php if ($puede_comprar): ?><button class="btn btn-primario" form="form-armar" id="btn-armar" disabled>Armar orden de compra (<span id="n-armar">0</span>)</button><?php endif; ?>
  </div>
</div>
<p class="sutil">Llegaron a su mínimo: hay que comprar. El mínimo sugerido sale de lo que se vende de verdad (<?= (int)$reabasto ?> días de reabasto + 20%).</p>

<div class="chips chips-filtro">
  <?php foreach ($chips as $k => $t): ?>
    <a class="chip <?= $ver === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['ver' => $k === 'todos' ? null : $k, 'pag' => null])) ?>"><?= e($t) ?> <b><?= (int)$cuantos[$k] ?></b></a>
  <?php endforeach; ?>
  <?php if (puede_alguno('full_planear', 'full_preparar') && valor("SELECT 1 FROM publicaciones WHERE origen = 'ml' AND logistica = 'fulfillment' AND producto_id IS NOT NULL LIMIT 1")): ?>
    <a class="chip" href="?p=full&amp;tab=cobertura">Resurtir Full →</a>
  <?php endif; ?>
</div>

<?php if ($ver === 'sugeridos'): ?>
  <div class="aviso aviso-ok aviso-fila">
    <span>Todos los productos que se venden y cuyo mínimo no es el sugerido, aunque todavía no lleguen a su mínimo: ajústalos antes de que se acaben. Primero los que más cambian.</span>
    <?php if ($pg['filas'] && puede('sugeridos')): ?>
      <form method="post" action="?p=sugeridos" class="en-linea" onsubmit="return confirm('¿Aplicar el mínimo sugerido a los <?= count($pg['filas']) ?> productos de esta página?')">
        <?= campo_csrf() ?><input type="hidden" name="volver" value="<?= e($volver) ?>">
        <?php foreach ($pg['filas'] as $r): ?><input type="hidden" name="aplicar[<?= (int)$r['id'] ?>]" value="<?= (int)$r['sugerido'] ?>"><?php endforeach; ?>
        <button class="btn btn-chico">Aplicar los <?= count($pg['filas']) ?> de esta página</button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => ['piso', 'linea', 'marca', 'color', 'tipo', 'ver'], 'placeholder' => 'Busca por nombre, línea, marca o código']); ?>
  <?php parcial('filtros', ['conservar' => ['q', 'ver'], 'filtros' => $filtros]); ?>
</div>

<?php if ($puede_comprar): ?>
  <form method="post" action="?p=compras&amp;armar=1" id="form-armar"><?= campo_csrf() ?></form>
<?php endif; ?>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva tabla-resurtir">
  <thead><tr>
    <?php if ($puede_comprar): ?><th class="col-check"><input type="checkbox" id="marcar-todos" aria-label="Marcar todos"></th><?php endif; ?>
    <th>Producto / SKU</th><th class="num">Existencia</th><th class="num">Mínimo</th><th>Mínimo sugerido</th><?php if ($puede_comprar): ?><th class="num">Comprar</th><?php endif; ?>
  </tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', $ver === 'todos'
        ? ['titulo' => 'Nada por resurtir.', 'texto' => 'Aquí aparecen los productos que llegan a su mínimo. Ponles un mínimo en su ficha para que avisen.']
        : ($ver === 'sugeridos' ? ['titulo' => 'Todos los mínimos están como los sugeridos.', 'texto' => 'Aquí salen los productos que se venden y cuyo mínimo conviene cambiar.']
        : ['titulo' => 'Ninguno en este grupo.', 'texto' => 'Elige "Todos" para ver la lista completa.'])); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r): $id = (int)$r['id']; ?>
    <tr class="<?= $r['agotado'] ? 'fila-rojo' : '' ?>">
      <?php if ($puede_comprar): ?>
        <td class="col-check"><input type="checkbox" name="incluir[]" value="<?= $id ?>" form="form-armar" class="marcar-armar" aria-label="Incluir <?= e($r['nombre']) ?>"></td>
      <?php endif; ?>
      <td class="celda-principal">
        <a href="?p=producto&amp;id=<?= $id ?>"><strong><?= e($r['nombre']) ?></strong></a>
        <div class="mov-sub mono"><?= e((string)$r['sku']) ?><?= $r['codigo'] ? ' · ' . e($r['codigo']) : '' ?><?= texto_ubicacion($r['piso'], $r['seccion']) ? ' · ' . e(texto_ubicacion($r['piso'], $r['seccion'])) : '' ?></div>
        <?php if (isset($pedidos[$id])): ?><span class="chip chip-mini chip-aviso">Ya pedido en <?= e($pedidos[$id]) ?></span><?php endif; ?>
      </td>
      <td data-etiqueta="Existencia" class="num">
        <strong class="<?= $r['agotado'] ? 'rojo' : '' ?>"><?= (int)$r['stock'] ?></strong>
        <?php if ($r['agotado']): ?><span class="chip chip-mini chip-rojo">Agotado</span>
        <?php elseif ($r['rapido']): ?><span class="chip chip-mini chip-aviso" title="Le alcanza para <?= (int)floor($r['dias_alcanza']) ?> días">rápido</span><?php endif; ?>
      </td>
      <td data-etiqueta="Mínimo" class="num">
        <?php if ($puede_editar && $editar === $id): ?>
          <form method="post" class="fila-form sin-margen">
            <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="volver" value="<?= e(url_pagina(['editar' => null])) ?>">
            <input type="number" name="stock_min" min="0" value="<?= (int)$r['stock_min'] ?>" class="campo-cantidad" aria-label="Mínimo" autofocus>
            <button class="btn btn-primario btn-chico">Guardar</button>
            <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => null])) ?>">Cancelar</a>
          </form>
        <?php else: ?>
          <?= (int)$r['stock_min'] ?><?php if ($puede_editar): ?> <a class="link-editar" href="<?= e(url_pagina(['editar' => $id])) ?>" aria-label="Editar mínimo">✎</a><?php endif; ?>
        <?php endif; ?>
      </td>
      <td data-etiqueta="Mínimo sugerido">
        <?php if ($r['sugerido'] <= 0): ?>
          <span class="sutil">Sin ventas recientes</span>
        <?php elseif (!$r['ajustar']): ?>
          <span class="sutil">Igual, sin cambio</span>
        <?php else: ?>
          <span class="sugerido"><strong><?= (int)$r['sugerido'] ?></strong> <span class="sutil"><?= $r['sugerido'] > (int)$r['stock_min'] ? '▲' : '▼' ?></span></span>
          <?php if ($puede_editar): ?>
            <form method="post" class="en-linea">
              <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="stock_min" value="<?= (int)$r['sugerido'] ?>"><input type="hidden" name="volver" value="<?= e($volver) ?>">
              <button class="btn btn-chico">Aplicar</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </td>
      <?php if ($puede_comprar): ?>
        <td data-etiqueta="Comprar" class="num"><input type="number" name="cantidad[<?= $id ?>]" form="form-armar" min="1" value="<?= (int)$r['comprar'] ?>" class="campo-corto num" aria-label="Piezas a comprar de <?= e($r['nombre']) ?>"></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
<?php if ($puede_comprar): ?>
<script>
(function () {
  var cajas = document.querySelectorAll('.marcar-armar'), todos = document.getElementById('marcar-todos');
  var btn = document.getElementById('btn-armar'), n = document.getElementById('n-armar');
  function contar() {
    var c = Array.prototype.filter.call(cajas, function (x) { return x.checked; }).length;
    n.textContent = c; btn.disabled = c === 0;
    if (todos) todos.checked = c > 0 && c === cajas.length;
  }
  cajas.forEach(function (x) { x.addEventListener('change', contar); });
  if (todos) todos.addEventListener('change', function () { cajas.forEach(function (x) { x.checked = todos.checked; }); contar(); });
  contar();
})();
</script>
<?php endif; ?>
