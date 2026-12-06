<?php
/** Armar orden de compra: lo que está por resurtir, agrupado por proveedor principal. */
?>
<p><a href="?p=resurtir">← Volver a Por resurtir</a></p>
<h1>Armar orden de compra</h1>
<p class="sutil">Se propone pedir lo que falta para llegar al sugerido por la venta real o al doble del mínimo (lo que sea mayor), menos la existencia.
  Cambia las cantidades o desmarca lo que no quieras pedir. Se crea una orden en borrador por cada proveedor.</p>

<?php if (!$grupos): ?>
  <?php parcial('vacio', ['titulo' => 'Nada por resurtir.', 'texto' => 'Cuando un producto llegue a su mínimo aparecerá aquí.']); ?>
<?php else: ?>
<form method="post" class="form-armar">
  <?= campo_csrf() ?>
  <?php foreach ($grupos as $prov => $lista): ?>
    <section class="tarjeta grupo-orden">
      <h2><?= $prov !== '' ? e($prov) : 'Sin proveedor' ?> <span class="sutil"><?= count($lista) ?> producto<?= count($lista) === 1 ? '' : 's' ?></span></h2>
      <?php if ($prov === ''): ?><p class="sutil">Asígnales un proveedor principal en su ficha para que la próxima vez se agrupen solos.</p><?php endif; ?>
      <div class="tabla-scroll">
      <table class="tabla tabla-responsiva">
        <thead><tr><th><span class="sr">Pedir</span></th><th>Producto</th><th class="num">Existencia</th><th class="num">Mínimo</th><th class="num">Costo</th><th>Pedir</th></tr></thead>
        <tbody>
        <?php foreach ($lista as $r): $id = (int)$r['id']; ?>
          <tr>
            <td class="celda-accion"><input type="checkbox" name="incluir[]" value="<?= $id ?>" <?= $r['pedido_en'] ? '' : 'checked' ?> aria-label="Pedir <?= e($r['nombre']) ?>"></td>
            <td class="celda-principal"><strong><?= e($r['nombre']) ?></strong>
              <div class="mov-sub"><?= e(implode(' · ', array_filter([descripcion_producto($r), $r['codigo']]))) ?></div>
              <?php if ($r['pedido_en']): ?><span class="chip chip-mini chip-aviso">Ya pedido en <?= e($r['pedido_en']) ?></span><?php endif; ?></td>
            <td data-etiqueta="Existencia" class="num rojo fuerte"><?= (int)$r['stock'] ?></td>
            <td data-etiqueta="Mínimo" class="num"><?= (int)$r['stock_min'] ?></td>
            <td data-etiqueta="Costo" class="num"><?= e(texto_dinero($r['costo'])) ?></td>
            <td data-etiqueta="Pedir"><input type="number" name="cantidad[<?= $id ?>]" value="<?= (int)$r['propuesta'] ?>" min="1" max="100000" class="campo-cantidad" inputmode="numeric" aria-label="Cantidad de <?= e($r['nombre']) ?>"></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </section>
  <?php endforeach; ?>
  <div class="botones botones-fijos">
    <button class="btn btn-primario btn-grande">Crear órdenes en borrador</button>
    <a class="btn" href="?p=resurtir">Cancelar</a>
  </div>
</form>
<?php if ($total >= 500): ?><p class="sutil">Se muestran los primeros 500 productos por resurtir.</p><?php endif; ?>
<?php endif; ?>
