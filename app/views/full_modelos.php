<?php
/** Full · Por modelo: escanea o busca un SKU; abajo, los modelos con publicaciones en ML (los más vendidos primero). */
$n = fn($x) => number_format((int)$x);
?>
<div class="titulo-fila">
  <h1>Por modelo <span class="sutil">SKU por cuenta de Mercado Libre</span></h1>
  <div class="acciones"><a class="btn" href="?p=full_sku&amp;csv=1">Exportar estimaciones (CSV)</a></div>
</div>
<p class="sutil">Escanea el código o escribe el SKU, el número de publicación (MLM…) o el nombre. Verás, cuenta por cuenta, cuánto hay en Full, cuánto va en camino, cuánto se vende, el mínimo sugerido y cuánto enviar.</p>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => ['ver'], 'autofocus' => true, 'placeholder' => 'Escanea o escribe SKU, MLM… o nombre']); ?>
</div>
<div class="chips chips-filtro">
  <a class="chip <?= $solo_full ? '' : 'chip-activo' ?>" href="<?= e(url_pagina(['ver' => null, 'pag' => null])) ?>">Con publicación en ML</a>
  <a class="chip <?= $solo_full ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['ver' => 'full', 'pag' => null])) ?>">Solo los que están en Full</a>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Modelo</th><th class="num">Disponible en bodega</th><th class="num">En Full</th><th class="num">En camino</th><th class="num">Vendidas ML (30 d)</th><th>Cuentas</th><th class="num">Enviar</th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', $q !== ''
        ? ['titulo' => 'No se encontró ese modelo.', 'texto' => 'Revisa el código o que su publicación esté ligada al producto (Ajustes → Integraciones).']
        : ['titulo' => 'Todavía no hay publicaciones de Mercado Libre ligadas.', 'texto' => 'Conecta las cuentas en Ajustes → Integraciones y liga sus publicaciones a los productos.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r): $a = $r['a']; $b = $a['bolsas']; ?>
    <tr data-href="?p=full_sku&amp;id=<?= (int)$r['id'] ?>" class="<?= array_filter(array_column($a['cuentas'], 'alerta')) ? 'fila-aviso' : '' ?>">
      <td class="celda-principal"><a href="?p=full_sku&amp;id=<?= (int)$r['id'] ?>"><strong><?= e($r['nombre']) ?></strong></a><div class="mov-sub mono"><?= e((string)$r['sku']) ?></div></td>
      <td data-etiqueta="Disponible en bodega" class="num fuerte"><?= $n($b['disponible']) ?></td>
      <td data-etiqueta="En Full" class="num"><?= $b['full'] ? $n($b['full']) : '<span class="sutil">—</span>' ?></td>
      <td data-etiqueta="En camino" class="num"><?= $b['transito'] ? $n($b['transito']) : '<span class="sutil">—</span>' ?></td>
      <td data-etiqueta="Vendidas ML (30 d)" class="num"><?= $n($a['v30_ml']) ?></td>
      <td data-etiqueta="Cuentas"><?php foreach ($a['cuentas'] as $c): ?><span class="chip chip-mini <?= $c['alerta'] ? 'chip-aviso' : '' ?>" title="<?= $c['es_full'] ? (int)$c['full'] . ' en Full' : 'Sin Full' ?> · <?= (int)$c['v30'] ?> vendidas en 30 días"><?= e($c['alias']) ?><?= $c['es_full'] ? ' · Full' : '' ?></span> <?php endforeach; ?></td>
      <td data-etiqueta="Enviar" class="num <?= $a['no_alcanza'] ? 'rojo' : '' ?>"><?= $a['enviar'] ? $n($a['enviar']) : '<span class="sutil">—</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
