<div class="encabezado">
  <div><h1>Historial</h1><p class="bajada">Cada entrada, salida, devolución y conteo, con quién lo hizo.</p></div>
  <div class="acciones"><a class="btn" href="<?= e(url_pagina(['csv' => '1'])) ?>"><?= icono('descargar') ?> CSV</a></div>
</div>
<form class="filtros" method="get" data-vivo="resultados-historial">
  <input type="hidden" name="p" value="historial">
  <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>"></label>
  <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
  <select name="tipo" aria-label="Tipo">
    <option value="">Todos los tipos</option>
    <?php foreach (TIPOS_MOVIMIENTO as $k => $t): ?><option value="<?= $k ?>" <?= ($_GET['tipo'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
  </select>
  <select name="usuario" aria-label="Persona">
    <option value="">Todas las personas</option>
    <?php foreach ($usuarios as $u): ?><option value="<?= (int)$u['id'] ?>" <?= ($_GET['usuario'] ?? '') == $u['id'] ? 'selected' : '' ?>><?= e($u['nombre']) ?></option><?php endforeach; ?>
  </select>
  <div class="buscador"><?= icono('buscar') ?><input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="SKU, modelo o referencia" aria-label="Buscar"></div>
  <button class="btn btn-oscuro">Filtrar</button>
</form>
<?php if ($chequeos): ?>
  <div class="chips"><span class="sutil" style="align-self:center">Verificaciones en el periodo:</span>
  <?php foreach ($chequeos as $c): ?>
    <span class="chip <?= $c['resultado'] === 'ok' ? 'chip-ok' : 'chip-rojo' ?>"><?= e(['ok' => 'Correctas', 'no_coincide' => 'No coincidieron', 'no_encontrado' => 'Códigos no registrados'][$c['resultado']]) ?>: <?= (int)$c['n'] ?></span>
  <?php endforeach; ?></div>
<?php endif; ?>
<div id="resultados-historial" aria-live="polite">
<div class="tabla-scroll">
<table class="tabla">
  <thead><tr><th>Fecha</th><th>Tipo</th><th>Producto</th><th>SKU</th><th class="num">Cantidad</th><th class="num">Stock</th><th>Referencia</th><th>Nota</th><th>Quién</th></tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="9" class="vacio">Sin movimientos en ese periodo.</td></tr><?php endif; ?>
  <?php foreach ($rows as $m): ?>
    <tr class="<?= $m['revierte_id'] ? 'tachado' : '' ?>">
      <td class="fecha"><?= e(fecha_corta($m['creado'])) ?></td>
      <td><?= e(TIPOS_MOVIMIENTO[$m['tipo']]) ?></td>
      <td><a href="?p=producto&id=<?= (int)$m['producto_id'] ?>"><?= e($m['marca'] . ' ' . $m['modelo']) ?></a><?= $m['kit_sku'] ? ' <span class="sutil">(kit ' . e($m['kit_sku']) . ')</span>' : '' ?></td>
      <td class="mono"><?= e($m['sku']) ?></td>
      <td class="num <?= $m['cantidad'] < 0 ? 'cant-neg' : 'cant-pos' ?>"><?= $m['cantidad'] > 0 ? '+' : '' ?><?= (int)$m['cantidad'] ?></td>
      <td class="num"><?= (int)$m['stock_antes'] ?> → <?= (int)$m['stock_despues'] ?></td>
      <td class="mono"><?= e($m['referencia']) ?></td>
      <td class="sutil"><?= e($m['nota']) ?></td>
      <td><?= e($m['usuario']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (count($rows) === 500): ?><p class="sutil">Se muestran los 500 más recientes. Descarga el CSV para ver todos.</p><?php endif; ?>
</div>
