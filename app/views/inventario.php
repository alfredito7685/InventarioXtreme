<?php
$f = $_GET['f'] ?? '';
$orden = function (string $col, string $txt): string {
    $act = ($_GET['o'] ?? 'marca') === $col;
    $d = $act && ($_GET['d'] ?? 'a') === 'a' ? 'd' : 'a';
    $flecha = $act ? (($_GET['d'] ?? 'a') === 'a' ? ' ↑' : ' ↓') : '';
    return '<a href="' . e(url_pagina(['o' => $col, 'd' => $d, 'pag' => null])) . '">' . e($txt) . $flecha . '</a>';
};
$paginas = max(1, (int)ceil($total / $por_pagina));
?>
<div class="encabezado">
  <div>
    <h1>Inventario <span class="cuenta"><?= number_format($total) ?></span></h1>
  </div>
  <div class="acciones">
    <a class="btn" href="<?= e(url_pagina(['p' => 'exportar', 'pag' => null])) ?>"><?= icono('descargar') ?> CSV</a>
    <?php if (puede('editar_producto')): ?><a class="btn btn-primario" href="?p=producto"><?= icono('mas') ?> Nuevo producto</a><?php endif; ?>
  </div>
</div>

<form class="filtros" method="get" role="search">
  <input type="hidden" name="p" value="inventario">
  <?php if ($f !== ''): ?><input type="hidden" name="f" value="<?= e($f) ?>"><?php endif; ?>
  <div class="buscador"><?= icono('buscar') ?><input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Buscar por SKU, UPC, modelo o marca" aria-label="Buscar"></div>
  <select name="marca" onchange="this.form.submit()" aria-label="Marca">
    <option value="">Todas las marcas</option>
    <?php foreach ($marcas as $m): ?>
      <option value="<?= e($m['marca']) ?>" <?= ($_GET['marca'] ?? '') === $m['marca'] ? 'selected' : '' ?>><?= e($m['marca']) ?> (<?= (int)$m['n'] ?>)</option>
    <?php endforeach; ?>
  </select>
</form>
<div class="chips">
  <?php foreach (['' => 'Todos', 'minimo' => 'En stock mínimo', 'agotado' => 'Agotados', 'sin_upc' => 'Sin código de barras', 'kits' => 'Kits'] as $k => $t): ?>
    <a class="chip <?= $f === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['f' => $k, 'pag' => null])) ?>"><?= e($t) ?></a>
  <?php endforeach; ?>
</div>
<div class="leyenda" aria-label="Colores del stock">
  <span><span class="punto punto-rojo"></span>Agotado o negativo</span>
  <span><span class="punto punto-ambar"></span>En su stock mínimo o abajo</span>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-clic tabla-lista">
  <thead><tr>
    <th><?= $orden('modelo', 'Producto') ?></th>
    <th><?= $orden('sku', 'SKU') ?></th>
    <th>Código de barras</th>
    <th class="num"><?= $orden('min', 'Mínimo') ?></th>
    <th class="num"><?= $orden('stock', 'Stock') ?></th>
  </tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="5" class="vacio">No hay productos con ese filtro.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r):
      $st = (int)$r['stock'];
      $clase = $r['es_kit'] ? '' : ($st <= 0 ? 'stock-rojo' : (((int)$r['stock_min'] > 0 && $st <= (int)$r['stock_min']) ? 'stock-ambar' : '')); ?>
    <tr data-href="?p=producto&id=<?= (int)$r['id'] ?>">
      <td data-col="producto"><span class="producto-celda"><a href="?p=producto&id=<?= (int)$r['id'] ?>"><strong><?= e($r['modelo']) ?></strong></a><span class="sutil"><?= e($r['marca']) ?><?= $r['es_kit'] ? ' · Kit' : '' ?></span></span></td>
      <td data-col="sku" class="mono"><?= e($r['sku']) ?></td>
      <td data-col="extra" class="mono sutil"><?= e($r['upc']) ?></td>
      <td data-col="extra" class="num sutil"><?= $r['es_kit'] ? '—' : (int)$r['stock_min'] ?></td>
      <td data-col="stock" class="num"><?php if ($r['es_kit']): ?><span class="chip chip-mini">Kit</span><?php else: ?><span class="stock <?= $clase ?>" aria-label="Stock <?= $st ?>"><?= number_format($st) ?></span><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<?php if ($paginas > 1): ?>
<nav class="paginas" aria-label="Páginas">
  <?php if ($pag > 1): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag - 1])) ?>"><?= icono('atras') ?> Anterior</a><?php endif; ?>
  <span>Página <?= $pag ?> de <?= $paginas ?></span>
  <?php if ($pag < $paginas): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag + 1])) ?>">Siguiente <?= icono('flecha') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
