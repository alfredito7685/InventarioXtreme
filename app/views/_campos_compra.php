<?php
/**
 * Proveedor principal, costo y precio del producto (alta y edición).
 *   $proveedores [id => nombre]
 *   $valores     ['proveedor_id', 'costo', 'precio']
 *   $dis         'disabled' o ''
 * Costo y precio solo los ven y editan admin y compras (permiso 'costos').
 */
$dis = $dis ?? '';
?>
<label>Proveedor principal <span class="sutil">(opcional)</span>
  <select name="proveedor_id" <?= $dis ?>>
    <option value="">Sin proveedor</option>
    <?php foreach ($proveedores as $id => $nom): ?>
      <option value="<?= (int)$id ?>" <?= (int)($valores['proveedor_id'] ?? 0) === (int)$id ? 'selected' : '' ?>><?= e($nom) ?></option>
    <?php endforeach; ?>
  </select>
  <small class="ayuda">Al armar órdenes de compra, los productos se agrupan por proveedor.</small>
</label>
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
