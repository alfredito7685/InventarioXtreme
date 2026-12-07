<?php parcial('pestanas_grupo', ['grupo' => 'resurtir', 'actual' => 'sugeridos']); ?>
<h1>Stock mínimo sugerido</h1>
<p class="sutil">Calculado con la venta real de los últimos <?= (int)$dias ?> días × <?= (int)$reab ?> días de reabasto + 20% de seguridad.
Solo aparecen productos con ventas cuyo mínimo actual es distinto del sugerido. Revisa y aplica los que te convenzan.</p>

<form method="post">
  <?= campo_csrf() ?>
  <div class="tabla-scroll">
  <table class="tabla">
    <thead><tr>
      <th><input type="checkbox" id="todos-sug" aria-label="Seleccionar todos"></th>
      <th>Marca</th><th>Producto</th><th>SKU</th><th class="num">Vendidas</th><th class="num">Al día</th>
      <th class="num">Stock</th><th class="num">Alcanza (días)</th><th class="num">Mínimo actual</th><th class="num">Sugerido</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="10" class="sutil">No hay sugerencias. Se llenan conforme se registran salidas.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr class="<?= $r['dias_alcanza'] !== null && $r['dias_alcanza'] < $reab ? 'fila-aviso' : '' ?>">
        <td><input type="checkbox" class="sel-sug" data-id="<?= (int)$r['id'] ?>"></td>
        <td><?= e($r['marca']) ?></td>
        <td><a href="?p=producto&id=<?= (int)$r['id'] ?>"><?= e($r['nombre']) ?></a></td>
        <td class="mono"><?= e($r['sku']) ?></td>
        <td class="num"><?= (int)$r['vendidas'] ?></td>
        <td class="num"><?= number_format($r['prom'], 2) ?></td>
        <td class="num"><?= (int)$r['stock'] ?></td>
        <td class="num"><?= $r['dias_alcanza'] === null ? '—' : (int)floor($r['dias_alcanza']) ?></td>
        <td class="num"><?= (int)$r['stock_min'] ?: '—' ?></td>
        <td class="num"><input type="number" min="0" value="<?= (int)$r['sugerido'] ?>" class="val-sug" data-id="<?= (int)$r['id'] ?>" style="width:6em"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div id="campos-sug"></div>
  <?php if ($rows): ?><p><button class="btn btn-primario" id="aplicar-sug">Aplicar a los seleccionados</button></p><?php endif; ?>
</form>
<p class="sutil">Próximo paso: cruzar estos números con la demanda en Mercado Libre (visitas y ventas de la competencia) cuando la app se conecte a la API.</p>
<script>
(function () {
  var todos = document.getElementById('todos-sug');
  if (todos) todos.addEventListener('change', function () { document.querySelectorAll('.sel-sug').forEach(function (c) { c.checked = todos.checked; }); });
  var b = document.getElementById('aplicar-sug');
  if (b) b.addEventListener('click', function (ev) {
    var cont = document.getElementById('campos-sug'); cont.innerHTML = '';
    var n = 0;
    document.querySelectorAll('.sel-sug:checked').forEach(function (c) {
      var v = document.querySelector('.val-sug[data-id="' + c.dataset.id + '"]').value;
      var i = document.createElement('input'); i.type = 'hidden'; i.name = 'aplicar[' + c.dataset.id + ']'; i.value = v; cont.appendChild(i); n++;
    });
    if (!n) { ev.preventDefault(); alert('Selecciona al menos un producto.'); }
  });
})();
</script>
