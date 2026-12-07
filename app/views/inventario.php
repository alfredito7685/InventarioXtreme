<?php
$f = is_scalar($_GET['f'] ?? null) ? (string)$_GET['f'] : '';
$orden = function (string $col, string $txt): string {
    $act = ($_GET['o'] ?? 'nombre') === $col;
    $d = $act && ($_GET['d'] ?? 'a') === 'a' ? 'd' : 'a';
    $flecha = $act ? (($_GET['d'] ?? 'a') === 'a' ? ' ▲' : ' ▼') : '';
    return '<a href="' . e(url_pagina(['o' => $col, 'd' => $d, 'pag' => null])) . '">' . e($txt) . $flecha . '</a>';
};
$puede_editar = puede('editar_producto');
$claves_filtro = ['piso', 'ubicacion', 'marca', 'submarca', 'color', 'tipo'];
?>
<div class="titulo-fila">
  <h1>Productos <span class="sutil">· <?= number_format($total_catalogo) ?> en el catálogo</span></h1>
  <div class="acciones">
    <a class="btn" href="<?= e(url_pagina(['p' => 'exportar', 'pag' => null, 'por' => null])) ?>">Descargar CSV</a>
    <?php if ($puede_editar): ?><a class="btn btn-primario" href="?p=producto">+ Nuevo producto</a><?php endif; ?>
  </div>
</div>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => array_merge($claves_filtro, ['f', 'o', 'd']), 'placeholder' => 'Busca por nombre, marca, submarca o código', 'autofocus' => true]); ?>
  <?php parcial('filtros', ['conservar' => ['q', 'f', 'o', 'd'], 'filtros' => [
      ['nombre' => 'piso', 'etiqueta' => 'Piso', 'opciones' => $opciones['piso']],
      ['nombre' => 'ubicacion', 'etiqueta' => 'Anaquel o sección', 'opciones' => $opciones['ubicacion']],
      ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => $opciones['marca']],
      ['nombre' => 'submarca', 'etiqueta' => 'Submarca', 'opciones' => $opciones['submarca'], 'depende' => 'marca', 'padres' => $marcas_submarcas],
      ['nombre' => 'color', 'etiqueta' => 'Color', 'opciones' => $opciones['color']],
      ['nombre' => 'tipo', 'etiqueta' => 'Tipo', 'opciones' => $opciones['tipo']],
  ]]); ?>
</div>
<div class="chips">
  <?php foreach (FILTROS_RAPIDOS_PRODUCTOS as $k => $t): ?>
    <a class="chip <?= $f === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['f' => $k, 'pag' => null])) ?>"><?= e($t) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($f === 'compartidos' && $rows): ?>
  <div class="aviso aviso-aviso">Estos productos tienen un código que también tiene otro producto. Si son variantes del mismo artículo está bien: al escanear, la app pregunta cuál es. Si no, abre el producto y quita el código equivocado.</div>
<?php endif; ?>

<?php if ($codigo_nuevo !== ''): ?>
  <div class="tarjeta vacio">
    <strong>No hay ningún producto con el código <span class="mono"><?= e($codigo_nuevo) ?></span>.</strong>
    <?php if ($puede_editar): ?>
      <a class="btn btn-primario" href="?p=producto&amp;codigo=<?= urlencode($codigo_nuevo) ?>">Dar de alta con este código</a>
    <?php else: ?>
      <span>Avisa a Compras o a un administrador para darlo de alta.</span>
    <?php endif; ?>
  </div>
<?php else: ?>
<div class="tabla-scroll">
<table class="tabla tabla-inventario tabla-responsiva">
  <thead><tr>
    <th><?= $orden('nombre', 'Producto') ?></th>
    <th><?= $orden('marca', 'Marca · Submarca') ?></th>
    <th>Código</th>
    <th><?= $orden('ubicacion', 'Ubicación') ?></th>
    <th class="num"><?= $orden('stock', 'Existencia') ?></th>
    <th class="num"><?= $orden('min', 'Mínimo') ?></th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'No hay productos con ese filtro.', 'texto' => 'Prueba con otra búsqueda o quita los filtros.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $r):
      $min = (int)$r['stock_min'];
      $en_min = !$r['es_kit'] && $min > 0 && (int)$r['stock'] <= $min;
      $agotado = !$r['es_kit'] && (int)$r['stock'] <= 0;
      $desc = implode(' · ', array_filter([$r['color'], $r['tipo_producto']], fn($x) => $x !== null && $x !== ''));
      $ubic = texto_ubicacion($r['piso'], $r['seccion']); ?>
    <tr class="<?= $agotado ? 'fila-rojo' : ($en_min ? 'fila-aviso' : '') ?>" data-href="?p=producto&amp;id=<?= (int)$r['id'] ?>">
      <td data-etiqueta="Producto" class="celda-principal">
        <a href="?p=producto&amp;id=<?= (int)$r['id'] ?>"><strong><?= e($r['nombre']) ?></strong></a>
        <?= $r['es_kit'] ? ' <span class="chip chip-mini">Kit</span>' : '' ?><?= $r['activo'] ? '' : ' <span class="chip chip-mini">Desactivado</span>' ?>
        <?php if ($desc !== ''): ?><div class="mov-sub"><?= e($desc) ?></div><?php endif; ?>
      </td>
      <td data-etiqueta="Marca · Submarca"><?= ($ms = texto_marca($r['marca'], $r['submarca'])) !== '' ? e($ms) : '<span class="sutil">—</span>' ?></td>
      <td data-etiqueta="Código" class="mono"><?= $r['codigo_principal'] !== null ? e($r['codigo_principal']) : ($r['sku'] ? e($r['sku']) . ' <span class="sutil">(SKU)</span>' : '<span class="sutil">Sin código</span>') ?></td>
      <td data-etiqueta="Ubicación"><?= $ubic !== '' ? e($ubic) : '<span class="sutil">—</span>' ?></td>
      <td data-etiqueta="Existencia" class="num fuerte"><?= $r['es_kit'] ? '—' : (int)$r['stock'] ?></td>
      <td data-etiqueta="Mínimo" class="num <?= $en_min ? 'rojo fuerte' : '' ?>"><?= $r['es_kit'] || $min <= 0 ? '<span class="sutil">Sin aviso</span>' : $min ?></td>
      <td class="der celda-accion"><a class="btn btn-chico" href="?p=producto&amp;id=<?= (int)$r['id'] ?>"><?= $puede_editar ? 'Editar' : 'Ver' ?></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
<?php endif; ?>
