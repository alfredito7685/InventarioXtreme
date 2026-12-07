<?php
/** Conversión por publicación de ML (Fase E): visitas de 30 días contra piezas vendidas en 30 días. */
?>
<div class="titulo-fila">
  <h1>Conversión por publicación <span class="sutil">últimos 30 días</span></h1>
  <div class="acciones"><a class="btn" href="<?= e(url_pagina(['csv' => '1'])) ?>">Exportar CSV</a></div>
</div>
<p class="sutil">Conversión = piezas vendidas ÷ visitas. Las publicaciones con muchas visitas y pocas ventas son las primeras que conviene revisar (precio, fotos, título o envío).</p>
<form method="get" class="barra-herramientas">
  <input type="hidden" name="p" value="conversion">
  <label>Cuenta
    <select name="cuenta" onchange="this.form.submit()">
      <option value="0">Todas</option>
      <?php foreach ($cuentas as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $cuenta ? 'selected' : '' ?>><?= e($c['alias']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Ordenar
    <select name="orden" onchange="this.form.submit()"><option value="visitas">Más visitas primero</option><option value="conversion" <?= $orden === 'conversion' ? 'selected' : '' ?>>Peor conversión primero</option></select>
  </label>
</form>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Publicación</th><th>Cuenta</th><th class="num">Visitas</th><th class="num">Vendidas</th><th class="num">Conversión</th></tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr class="fila-vacia"><td colspan="5"><?php parcial('vacio', ['titulo' => 'Todavía no hay visitas.', 'texto' => 'Las visitas se leen una vez al día de las publicaciones activas de cada cuenta conectada.']); ?></td></tr><?php endif; ?>
  <?php foreach ($rows as $x): $bajo = $x['visitas'] >= 100 && ($x['conversion'] ?? 0) < 1; ?>
    <tr class="<?= $bajo ? 'fila-rojo' : '' ?>">
      <td class="celda-principal"><strong><?= e((string)$x['titulo']) ?></strong><div class="mov-sub mono"><?= e($x['externo_id']) ?><?= $x['sku'] ? ' · ' . e($x['sku']) : '' ?></div></td>
      <td data-etiqueta="Cuenta"><?= e($x['cuenta']) ?></td>
      <td data-etiqueta="Visitas" class="num"><?= number_format($x['visitas']) ?></td>
      <td data-etiqueta="Vendidas" class="num"><?= number_format($x['vendidas']) ?></td>
      <td data-etiqueta="Conversión" class="num fuerte"><?= $x['conversion'] === null ? '—' : number_format($x['conversion'], 2) . '%' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
