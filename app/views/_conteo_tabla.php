<?php
/**
 * Tabla de un conteo: producto, sistema, contado y diferencia.
 *   $c          el conteo
 *   $renglones  de renglones_conteo()
 *   $aprobar    true = el admin está revisando: casilla para rechazar renglones y existencia final
 */
$abierto = $c['estado'] === 'abierto';
$con_dif = count(array_filter($renglones, fn($r) => $r['diferencia'] !== 0));
$hay_despues = (bool)array_filter($renglones, fn($r) => $r['despues'] !== 0);
?>
<p class="sutil" id="conteo-resumen"><?= count($renglones) ?> producto<?= count($renglones) === 1 ? '' : 's' ?> ·
  <?= $con_dif ? '<span class="rojo fuerte">' . $con_dif . ' con diferencia</span>' : 'sin diferencias' ?>
  <?php if ($abierto): ?> · Los que se esperaban aquí y no has escaneado salen con contado 0.<?php endif; ?></p>
<?php if ($hay_despues && $c['estado'] === 'enviado'): ?>
  <div class="aviso aviso-aviso">Hubo movimientos de algunos productos después de enviar el conteo. La corrección los toma en cuenta:
    la existencia final será lo contado más lo que entró o salió desde entonces (columna "Final").</div>
<?php endif; ?>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva tabla-conteo">
  <thead><tr>
    <th>Producto</th><th class="num">Sistema</th><th class="num">Contado</th><th class="num">Diferencia</th>
    <?php if (!$abierto): ?><th class="num">Final</th><th>Estado</th><?php endif; ?>
    <?php if ($aprobar): ?><th>Rechazar</th><?php endif; ?>
  </tr></thead>
  <tbody>
  <?php if (!$renglones): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Nada contado todavía.', 'texto' => 'Escanea el primer producto del anaquel.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($renglones as $r): $d = $r['diferencia']; $pid = (int)$r['producto_id']; ?>
    <tr class="<?= $d !== 0 ? 'fila-aviso' : '' ?>" data-producto="<?= $pid ?>">
      <td class="celda-principal"><strong><?= e($r['nombre']) ?></strong>
        <div class="mov-sub"><?= e(implode(' · ', array_filter([descripcion_producto($r), $r['codigo'] ?: $r['sku']]))) ?></div>
        <?php if (!$r['esperado']): ?><span class="chip chip-mini chip-aviso">Su ubicación es otra</span><?php endif; ?>
        <?php if (!$r['escaneado'] && $abierto): ?><span class="chip chip-mini">Sin escanear</span><?php endif; ?></td>
      <td data-etiqueta="Sistema" class="num"><?= $r['sistema'] ?></td>
      <td data-etiqueta="Contado" class="num fuerte">
        <?php if ($abierto): ?>
          <button type="button" class="btn btn-chico" data-fijar="<?= $pid ?>" data-nombre="<?= e($r['nombre']) ?>" data-contado="<?= $r['contado'] ?>"
                  aria-label="Cambiar lo contado de <?= e($r['nombre']) ?>"><?= $r['contado'] ?> ✎</button>
        <?php else: ?><?= $r['contado'] ?><?php endif; ?>
      </td>
      <td data-etiqueta="Diferencia" class="num <?= $d < 0 ? 'rojo fuerte' : ($d > 0 ? 'fuerte' : 'sutil') ?>"><?= $d > 0 ? '+' . $d : ($d < 0 ? '−' . abs($d) : '0') ?></td>
      <?php if (!$abierto): ?>
        <td data-etiqueta="Final" class="num"><?= $r['estado'] === 'pendiente' ? $r['final'] . ($r['despues'] ? ' <span class="sutil">(' . ($r['despues'] > 0 ? '+' : '−') . abs($r['despues']) . ' después)</span>' : '') : '—' ?></td>
        <td data-etiqueta="Estado"><?= e(['pendiente' => 'Pendiente', 'aplicada' => 'Corregido', 'sin_diferencia' => 'Sin diferencia', 'rechazada' => 'Rechazado'][$r['estado']] ?? '') ?></td>
      <?php endif; ?>
      <?php if ($aprobar): ?>
        <td data-etiqueta="Rechazar"><?php if ($r['estado'] === 'pendiente'): ?>
          <label class="check"><input type="checkbox" name="rechazar[]" value="<?= $pid ?>" form="form-aprobar"> No aplicar</label>
        <?php endif; ?></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
