<?php
/** Nota de venta imprimible. Sin precios. Página suelta (sin menú) con su propio CSS de impresión. */
$total = array_sum(array_map(fn($p) => (int)$p['cantidad'], $partidas));
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nota <?= e($v['folio']) ?> · <?= e($empresa) ?></title>
<style>
  body { font: 14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #111; margin: 0; padding: 1.5rem; }
  .nota { max-width: 720px; margin: 0 auto; }
  header { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; border-bottom: 2px solid #111; padding-bottom: .8rem; }
  header img { max-height: 60px; max-width: 200px; }
  h1 { margin: 0; font-size: 1.3rem; }
  .folio { font: 700 1.3rem ui-monospace, Menlo, Consolas, monospace; text-align: right; }
  dl { display: grid; grid-template-columns: max-content 1fr; gap: .2rem 1rem; margin: 1rem 0; }
  dt { font-weight: 600; }
  dd { margin: 0; }
  table { width: 100%; border-collapse: collapse; margin-top: .5rem; }
  th, td { border-bottom: 1px solid #ccc; padding: .45rem .3rem; text-align: left; }
  td.num, th.num { text-align: right; }
  tfoot td { font-weight: 700; border-bottom: 0; }
  .acciones { text-align: center; margin: 1.5rem 0; }
  .acciones button { font: inherit; padding: .6rem 1.2rem; }
  @media print { body { padding: 0; } .acciones { display: none; } }
</style>
</head>
<body>
<div class="nota">
  <header>
    <div>
      <?php if ($logo !== '' && preg_match('#^[a-zA-Z0-9_/.-]+$#', $logo)): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
      <h1><?= e($empresa) ?></h1>
      <div>Nota de venta</div>
    </div>
    <div class="folio"><?= e($v['folio']) ?><div style="font-size:.85rem;font-weight:400"><?= e(date('d/m/Y', strtotime($v['fecha_venta']))) ?></div></div>
  </header>
  <dl>
    <dt>Canal</dt><dd><?= e($v['canal']) ?><?= $v['cuenta_ml'] ? ' · ' . e($v['cuenta_ml']) : '' ?></dd>
    <?php if ($v['numero_venta']): ?><dt>Número de venta</dt><dd><?= e($v['numero_venta']) ?></dd><?php endif; ?>
    <?php if ($v['telefono']): ?><dt>Teléfono</dt><dd><?= e($v['telefono']) ?></dd><?php endif; ?>
    <?php if ($v['estado'] === 'cancelada'): ?><dt>Estado</dt><dd><strong>CANCELADA</strong></dd><?php endif; ?>
  </dl>
  <table>
    <thead><tr><th>Producto</th><th>SKU</th><th class="num">Cantidad</th></tr></thead>
    <tbody>
    <?php foreach ($partidas as $p): ?>
      <tr>
        <td><?= e($p['nombre'] ?? ('SKU ' . $p['sku_externo'])) ?><?php $d = descripcion_producto($p); if ($d !== ''): ?><br><small><?= e($d) ?></small><?php endif; ?></td>
        <td><?= e($p['sku'] ?? '') ?></td>
        <td class="num"><?= (int)$p['cantidad'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="2">Total de piezas</td><td class="num"><?= $total ?></td></tr></tfoot>
  </table>
  <?php if ($v['nota']): ?><p><strong>Nota:</strong> <?= e($v['nota']) ?></p><?php endif; ?>
  <div class="acciones"><button type="button" onclick="window.print()">Imprimir</button></div>
</div>
</body>
</html>
