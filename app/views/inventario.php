<?php
$f = $_GET['f'] ?? '';
$orden = function (string $col, string $txt): string {
    $act = ($_GET['o'] ?? 'marca') === $col;
    $d = $act && ($_GET['d'] ?? 'a') === 'a' ? 'd' : 'a';
    $flecha = $act ? (($_GET['d'] ?? 'a') === 'a' ? ' ▲' : ' ▼') : '';
    return '<a href="' . e(url_pagina(['o' => $col, 'd' => $d, 'pag' => null])) . '">' . e($txt) . $flecha . '</a>';
};
$paginas = max(1, (int)ceil($total / $por_pagina));
?>
<div class="titulo-fila">
  <h1>Inventario <span class="sutil">· <?= number_format($total) ?> producto(s)</span></h1>
  <div class="acciones">
    <a class="btn" href="<?= e(url_pagina(['p' => 'exportar', 'pag' => null])) ?>">Descargar CSV</a>
    <?php if (puede('editar_producto')): ?><a class="btn btn-primario" href="?p=producto">+ Nuevo producto</a><?php endif; ?>
  </div>
</div>

<form class="filtros" method="get">
  <input type="hidden" name="p" value="inventario">
  <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Buscar por SKU, UPC, modelo o marca" class="buscar" autofocus>
  <select name="marca" onchange="this.form.submit()">
    <option value="">Todas las marcas</option>
    <?php foreach ($marcas as $m): ?>
      <option value="<?= e($m['marca']) ?>" <?= ($_GET['marca'] ?? '') === $m['marca'] ? 'selected' : '' ?>><?= e($m['marca']) ?> (<?= (int)$m['n'] ?>)</option>
    <?php endforeach; ?>
  </select>
  <button class="btn">Buscar</button>
</form>
<div class="chips">
  <?php foreach (['' => 'Todos', 'minimo' => 'En stock mínimo', 'agotado' => 'Agotados', 'sin_upc' => 'Sin código', 'kits' => 'Kits'] as $k => $t): ?>
    <a class="chip <?= $f === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['f' => $k, 'pag' => null])) ?>"><?= e($t) ?></a>
  <?php endforeach; ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-inventario">
  <thead><tr>
    <th><?= $orden('marca', 'Marca') ?></th>
    <th><?= $orden('modelo', 'Modelo') ?></th>
    <th><?= $orden('sku', 'SKU') ?></th>
    <th>UPC</th>
    <th class="num"><?= $orden('stock', 'Stock') ?></th>
    <th class="num"><?= $orden('min', 'Stock mínimo') ?></th>
  </tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="6" class="sutil">No hay productos con ese filtro.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r):
      $clase = $r['es_kit'] ? '' : ((int)$r['stock'] <= 0 ? 'fila-rojo' : (((int)$r['stock_min'] > 0 && (int)$r['stock'] <= (int)$r['stock_min']) ? 'fila-aviso' : '')); ?>
    <tr class="<?= $clase ?>" onclick="location='?p=producto&id=<?= (int)$r['id'] ?>'">
      <td><?= e($r['marca']) ?></td>
      <td><a href="?p=producto&id=<?= (int)$r['id'] ?>"><?= e($r['modelo']) ?></a><?= $r['es_kit'] ? ' <span class="chip chip-mini">Kit</span>' : '' ?></td>
      <td class="mono"><?= e($r['sku']) ?></td>
      <td class="mono"><?= e($r['upc']) ?></td>
      <td class="num fuerte"><?= $r['es_kit'] ? '—' : (int)$r['stock'] ?></td>
      <td class="num"><?= $r['es_kit'] ? '—' : (int)$r['stock_min'] ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<?php if ($paginas > 1): ?>
<nav class="paginas">
  <?php if ($pag > 1): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag - 1])) ?>">← Anterior</a><?php endif; ?>
  <span>Página <?= $pag ?> de <?= $paginas ?></span>
  <?php if ($pag < $paginas): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag + 1])) ?>">Siguiente →</a><?php endif; ?>
</nav>
<?php endif; ?>
