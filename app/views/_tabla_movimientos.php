<?php
/**
 * Tabla de movimientos (Entradas, Devoluciones, Dañados, Historial, kardex).
 * Columnas: Fecha, Movimiento, Producto, Cantidad, Quedaron, Venta, Quién.
 *   $movimientos   renglones de sql_movimientos()
 *   $sin_producto  bool: oculta la columna Producto (kardex de un producto)
 *   $deshacer      bool: muestra "Deshacer" donde la regla de 15 minutos lo permite
 *   $recuperar     bool: muestra "Recuperar" en los dañados con piezas por recuperar (marcar_recuperables())
 *   $vacio_titulo, $vacio_texto
 */
$sin_producto = !empty($sin_producto);
$deshacer = !empty($deshacer);
$recuperar = !empty($recuperar);
$acciones = $deshacer || $recuperar;
$columnas = 6 + ($sin_producto ? 0 : 1) + ($acciones ? 1 : 0);
?>
<div class="tabla-scroll">
<table class="tabla tabla-movimientos tabla-responsiva">
  <thead><tr>
    <th>Fecha</th><th>Movimiento</th><?php if (!$sin_producto): ?><th>Producto</th><?php endif; ?>
    <th class="num">Cantidad</th><th class="num">Quedaron</th><th>Venta</th><th>Quién</th><?php if ($acciones): ?><th></th><?php endif; ?>
  </tr></thead>
  <tbody>
  <?php if (!$movimientos): ?>
    <tr class="fila-vacia"><td colspan="<?= $columnas ?>"><?php parcial('vacio', ['titulo' => $vacio_titulo ?? 'Sin movimientos.', 'texto' => $vacio_texto ?? 'Todavía no hay registros.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($movimientos as $m):
      $cant = (int)$m['cantidad'];
      $detalle = array_filter([
          $m['nombre_kit'] ?? null ? 'Kit: ' . $m['nombre_kit'] : null,
          $m['referencia'] ?? null ? 'Ref. ' . $m['referencia'] : null,
          $m['motivo'] ?? null,
          $m['nota'] ?? null,
      ]);
      $desc = implode(' · ', array_filter([$m['marca'] ?? '', $m['color'] ?? '', $m['tipo_producto'] ?? ''], fn($x) => $x !== null && $x !== ''));
  ?>
    <tr class="<?= !empty($m['revertido']) ? 'tachado' : '' ?>">
      <td data-etiqueta="Fecha" class="sin-salto"><?= e(fecha_corta($m['creado'])) ?></td>
      <td data-etiqueta="Movimiento"><?= e(etiqueta_movimiento($m)) ?><?php if ($sin_producto && $detalle): ?><div class="mov-sub"><?= e(implode(' · ', $detalle)) ?></div><?php endif; ?></td>
      <?php if (!$sin_producto): ?>
      <td class="celda-principal">
        <a href="?p=producto&id=<?= (int)$m['producto_id'] ?>"><?= e($m['nombre']) ?></a>
        <?php if ($desc !== ''): ?><div class="mov-sub"><?= e($desc) ?></div><?php endif; ?>
        <?php if ($detalle): ?><div class="mov-sub"><?= e(implode(' · ', $detalle)) ?></div><?php endif; ?>
      </td>
      <?php endif; ?>
      <td data-etiqueta="Cantidad" class="num fuerte <?= $cant < 0 ? 'rojo' : ($cant > 0 ? 'verde' : '') ?>"><?= $cant > 0 ? '+' . $cant : ($cant < 0 ? '−' . abs($cant) : '0') ?></td>
      <td data-etiqueta="Quedaron" class="num"><?= (int)$m['stock_despues'] ?></td>
      <td data-etiqueta="Venta"><?php if (!empty($m['venta_id'])): ?><a class="mono" href="?p=venta&id=<?= (int)$m['venta_id'] ?>"><?= e($m['venta_folio'] ?? ('#' . $m['venta_id'])) ?></a><?php elseif (!empty($m['envio_full_id'])): ?><a class="mono" href="?p=full&amp;id=<?= (int)$m['envio_full_id'] ?>"><?= e($m['envio_full_folio'] ?? ('#' . $m['envio_full_id'])) ?></a><?php else: ?>—<?php endif; ?></td>
      <td data-etiqueta="Quién"><?= $m['usuario'] ? e(($m['tipo'] === 'salida' ? 'Sacó: ' : 'Registró: ') . $m['usuario']) : '—' ?></td>
      <?php if ($acciones): ?>
      <?php /* sin espacios dentro del td: en teléfono la celda vacía se oculta con :empty */ ?>
      <td class="der celda-accion"><?php if ($recuperar && ($m['por_recuperar'] ?? 0) > 0): ?><button type="button" class="link" data-recuperar="<?= (int)$m['id'] ?>" data-max="<?= (int)$m['por_recuperar'] ?>">Recuperar<?= (int)$m['por_recuperar'] < abs($cant) ? ' (quedan ' . (int)$m['por_recuperar'] . ')' : '' ?></button><?php endif; ?><?php if ($deshacer && puede_deshacer($m)): ?><button type="button" class="link" data-deshacer="<?= (int)$m['id'] ?>">Deshacer</button><?php endif; ?></td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
