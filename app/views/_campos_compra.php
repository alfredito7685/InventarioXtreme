<?php
/**
 * Costo, precio y colchón del producto (alta y edición).
 *   $valores     ['costo', 'precio', 'colchon_global']
 *   $dis         'disabled' o ''
 * Costo y precio solo los ven y editan admin y compras (permiso 'costos').
 */
$dis = $dis ?? '';
?>
<?php if (puede('costos')): ?>
  <label>Costo <span class="sutil">(opcional)</span>
    <input name="costo" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" value="<?= e((string)($valores['costo'] ?? '')) ?>" <?= $dis ?>>
    <small class="ayuda">Lo que te cuesta cada pieza. Solo lo ven administración y compras.</small>
  </label>
  <label>Precio de venta <span class="sutil">(opcional)</span>
    <input name="precio" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" value="<?= e((string)($valores['precio'] ?? '')) ?>" <?= $dis ?>>
    <small class="ayuda">Se usa para las ventas en dinero y la utilidad del panel.</small>
  </label>
<?php endif; ?>
<label>Colchón para publicaciones <span class="sutil">(opcional)</span>
  <input name="colchon_global" type="number" min="0" max="100000" inputmode="numeric" placeholder="0" value="<?= (int)($valores['colchon_global'] ?? 0) ?: '' ?>" <?= $dis ?>>
  <small class="ayuda">Piezas que no se publican en Mercado Libre ni en la página. Con 1, la última pieza no se ofrece: protege contra vender dos veces la misma.</small>
</label>
