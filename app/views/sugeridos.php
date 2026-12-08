<div class="encabezado"><div><h1>Mínimos sugeridos</h1>
<p class="bajada">Venta diaria real (hasta <?= (int)$dias ?> días) × <?= (int)$reab ?> días de reabasto + 20% de seguridad. Marca los que te convenzan y aplícalos.</p></div></div>

<form method="post">
  <?= campo_csrf() ?>
  <div class="tabla-scroll">
  <table class="tabla">
    <thead><tr>
      <th><input type="checkbox" id="todos-sug" aria-label="Seleccionar todos"></th>
      <th>Marca</th><th>Modelo</th><th>SKU</th><th class="num">Vendidas</th><th class="num">Al día</th>
      <th class="num">Stock</th><th class="num">Alcanza (días)</th><th class="num">Mínimo actual</th><th class="num">Sugerido</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="10" class="vacio">Todavía no hay sugerencias. Aparecen conforme se registran salidas.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><input type="checkbox" class="sel-sug" data-id="<?= (int)$r['id'] ?>" aria-label="Seleccionar"></td>
        <td><?= e($r['marca']) ?></td>
        <td><a href="?p=producto&id=<?= (int)$r['id'] ?>"><?= e($r['modelo']) ?></a></td>
        <td class="mono"><?= e($r['sku']) ?></td>
        <td class="num"><?= (int)$r['vendidas'] ?></td>
        <td class="num"><?= number_format($r['prom'], 2) ?></td>
        <td class="num"><?= (int)$r['stock'] ?></td>
        <td class="num"><?php if ($r['dias_alcanza'] === null): ?>—<?php else: ?><span class="stock <?= $r['dias_alcanza'] < $reab ? ($r['dias_alcanza'] <= 0 ? 'stock-rojo' : 'stock-ambar') : '' ?>"><?= (int)floor($r['dias_alcanza']) ?></span><?php endif; ?></td>
        <td class="num"><?= (int)$r['stock_min'] ?></td>
        <td class="num"><input type="number" min="0" value="<?= (int)$r['sugerido'] ?>" class="val-sug" data-id="<?= (int)$r['id'] ?>" style="width:6em;text-align:right" aria-label="Mínimo sugerido"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div id="campos-sug"></div>
  <?php if ($rows): ?><p style="margin-top:1rem"><button class="btn btn-primario" id="aplicar-sug">Aplicar a los seleccionados</button></p><?php endif; ?>
</form>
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
    if (!n) { ev.preventDefault(); window.avisar('Selecciona al menos un producto', 'Marca la casilla de los mínimos que quieres aplicar.'); }
  });
})();
</script>
