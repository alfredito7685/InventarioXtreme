<?php
/**
 * Nota de venta imprimible con formato de factura (página suelta, sin menú, con su propio CSS de impresión).
 * $con_precios: en una nota de venta (es_nota) salen precios, importes y totales; en las demás ventas,
 * solo productos y cantidades. Los códigos de barras los dibuja JsBarcode (assets/vendor).
 */
$piezas = array_sum(array_map(fn($p) => (int)$p['cantidad'], $partidas));
$t = $totales;
$fecha_nota = date('d/m/Y', strtotime((string)$v['creado']));
// Datos del cliente tal como están hoy en Clientes (si se corrigen, la nota sale corregida).
$cli = $v['es_nota'] && $v['cliente_id'] ? cliente((int)$v['cliente_id']) : null;
$vendido_a = $cli ? texto_vendido_a($cli)
    : implode("\n", array_filter([mb_strtoupper((string)$v['canal']) . ($v['cuenta_ml'] ? ' · ' . $v['cuenta_ml'] : ''), $v['telefono'] ? 'TEL. ' . $v['telefono'] : null]));
$enviar_a = $cli ? texto_enviar_a($cli) : $vendido_a;
$dinero = fn($n) => number_format((float)$n, 2, '.', ',');
$cols = $con_precios ? 8 : 6;
$apartado_abierto = !empty($v['es_apartado']) && $t['saldo'] > 0.004;
$titulo_nota = $apartado_abierto ? 'NOTA DE APARTADO' : 'NOTA DE VENTA';
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nota <?= e($v['folio']) ?> · <?= e($empresa) ?></title>
<style>
  @page { size: letter; margin: 10mm; }
  * { box-sizing: border-box; }
  body { font: 12px/1.35 Arial, Helvetica, sans-serif; color: #111; margin: 0; padding: 1rem; background: #fff; text-transform: uppercase; }
  .hoja { max-width: 1000px; margin: 0 auto; }
  .enc { display: grid; grid-template-columns: 1.3fr 1fr 1fr 1.2fr; gap: .8rem; align-items: start; }
  .enc img { max-height: 70px; max-width: 180px; display: block; margin-bottom: .3rem; }
  .empresa { font-weight: 700; font-size: 1.15rem; }
  .titulo { grid-column: 2 / 4; text-align: center; font-size: 1.35rem; font-weight: 700; letter-spacing: .05em; }
  .bloque h3 { margin: 0 0 .15rem; font-size: .72rem; }
  .bloque pre { margin: 0; font: inherit; white-space: pre-wrap; }
  .der { text-align: right; }
  .barras svg { max-width: 100%; height: 42px; }
  .barra { display: grid; grid-template-columns: repeat(8, auto); border-top: 1.5px solid #111; border-bottom: 1.5px solid #111; margin-top: .7rem; }
  .barra div { padding: .25rem .4rem; border-left: 1px solid #111; }
  .barra div:first-child { border-left: 0; }
  .barra span { display: block; font-size: .68rem; color: #333; }
  table { width: 100%; border-collapse: collapse; margin-top: .4rem; }
  thead th { background: #111; color: #fff; font-size: .7rem; text-align: left; padding: .3rem .4rem; }
  td { padding: .35rem .4rem; vertical-align: middle; border-bottom: 1px solid #ddd; }
  .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  td svg { height: 34px; width: 130px; display: block; }
  .desc small { display: block; color: #444; font-size: .7rem; }
  .pie { display: grid; grid-template-columns: 1fr 280px; gap: 0; margin-top: .6rem; border-top: 1.5px solid #111; }
  .comentarios { padding: .4rem .5rem; }
  .comentarios .piezas { float: right; font-weight: 700; }
  .totales { display: grid; grid-template-columns: 1fr auto; border-left: 1.5px solid #111; }
  .totales div { padding: .25rem .5rem; border-bottom: 1px solid #ccc; }
  .totales .etq { background: #111; color: #fff; font-size: .72rem; }
  .totales .grande { font-weight: 700; font-size: .95rem; }
  .pagos { margin-top: .6rem; font-size: .68rem; line-height: 1.45; }
  .leyenda { display: grid; grid-template-columns: 1fr 240px; gap: .8rem; margin-top: .8rem; font-size: .66rem; }
  .esta-es { border: 1.5px solid #111; text-align: center; padding: .4rem; font-weight: 700; }
  .esta-es small { display: block; font-weight: 400; }
  .cancelada { border: 3px solid #c92a2a; color: #c92a2a; font-weight: 700; text-align: center; padding: .3rem; margin-top: .5rem; font-size: 1.1rem; }
  .acciones { text-align: center; margin: 1.2rem 0; text-transform: none; }
  .acciones button { font: inherit; font-size: 1rem; padding: .6rem 1.4rem; }
  @media (max-width: 760px) {
    .enc { grid-template-columns: 1fr 1fr; }
    .titulo { grid-column: 1 / -1; order: -1; }
    .barra { grid-template-columns: repeat(2, 1fr); }
    .barra div { border-left: 0; border-bottom: 1px solid #ddd; }
    .pie, .leyenda { grid-template-columns: 1fr; }
    .totales { border-left: 0; }
    td svg { width: 100px; }
  }
  @media print {
    body { padding: 0; }
    .acciones { display: none; }
    thead th, .totales .etq { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  }
</style>
</head>
<body>
<div class="hoja">
  <div class="enc">
    <div>
      <?php if ($logo !== '' && preg_match('#^[a-zA-Z0-9_/.-]+$#', $logo)): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?>
      <div class="empresa"><?= e($empresa) ?></div>
      <?php if ($datos_empresa['direccion'] !== ''): ?><div><?= e($datos_empresa['direccion']) ?></div><?php endif; ?>
      <?php if ($datos_empresa['telefono'] !== ''): ?><div>TEL. <?= e($datos_empresa['telefono']) ?></div><?php endif; ?>
      <?php if ($datos_empresa['rfc'] !== ''): ?><div>RFC: <?= e($datos_empresa['rfc']) ?></div><?php endif; ?>
    </div>
    <div class="titulo"><?= $titulo_nota ?></div>
    <div class="der barras">
      <svg class="barcode" data-codigo="<?= e($v['folio']) ?>" data-formato="CODE128" aria-label="Folio <?= e($v['folio']) ?>"></svg>
    </div>

    <div class="bloque"><h3>VENDIDO A:</h3><pre><?= e($vendido_a) ?></pre></div>
    <div class="bloque"><h3>ENVIAR A:</h3><pre><?= e($enviar_a) ?></pre></div>
    <div class="bloque">
      <?php if ($v['numero_venta']): ?><h3>NÚMERO DE VENTA:</h3><pre><?= e($v['numero_venta']) ?></pre><?php endif; ?>
      <?php if ($v['guia']): ?><h3>GUÍA:</h3><pre><?= e(trim(($v['paqueteria'] ?? '') . ' ' . $v['guia'])) ?></pre><?php endif; ?>
    </div>
    <div class="bloque der"><h3>FOLIO:</h3><pre style="font-size:1.2rem;font-weight:700"><?= e($v['folio']) ?></pre></div>
  </div>

  <?php if ($v['estado'] === 'cancelada'): ?><div class="cancelada">CANCELADA</div><?php endif; ?>

  <div class="barra">
    <div><span>CLIENTE # - FOLIO</span><?= $v['cliente_id'] ? (int)$v['cliente_id'] . ' - ' : '' ?><?= e($v['folio']) ?></div>
    <div><span>VENDEDOR</span><?= e($v['vendedor'] ?? '—') ?></div>
    <div><span>FECHA DE PEDIDO</span><?= e(date('d/m/Y', strtotime($v['fecha_venta']))) ?></div>
    <div><span>CONDICIONES</span><?= e($v['condiciones'] ?? '—') ?></div>
    <div><span>ENVÍO VÍA</span><?= e($v['envio_via'] ?? ($v['paqueteria'] ?? '—')) ?></div>
    <div><span>TEL. DE VENTA</span><?= e($v['linea_numero'] ?: ($v['linea_venta'] ?? $v['canal'])) ?></div>
    <div><span>FECHA DE NOTA</span><?= e($fecha_nota) ?></div>
    <div><span>PAGO A TARJETA</span><?= $v['cuenta_pago_terminacion'] ? '·· ' . e($v['cuenta_pago_terminacion']) : e($v['cuenta_pago'] ?? '—') ?></div>
  </div>

  <table>
    <thead><tr>
      <th>SKU</th><th>CÓDIGO DE BARRAS</th><th>CÓDIGO UPC</th><th>DESCRIPCIÓN</th><th>UM</th><th class="num">CANT.</th>
      <?php if ($con_precios): ?><th class="num">PRECIO UNIT.</th><th class="num">IMPORTE</th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($partidas as $p): $codigo = (string)($p['codigo'] ?? ''); ?>
      <tr>
        <td><?= e($p['sku'] ?? ($p['sku_externo'] ?? '')) ?></td>
        <td><?php if ($codigo !== ''): ?><svg class="barcode" data-codigo="<?= e($codigo) ?>" data-formato="<?= e(formato_barras($codigo)) ?>" data-sin-texto="1"></svg><?php endif; ?></td>
        <td class="mono"><?= e($codigo) ?></td>
        <td class="desc"><?= e($p['nombre'] ?? ('SKU ' . $p['sku_externo'])) ?><?php $d = descripcion_producto($p); if ($d !== ''): ?><small><?= e($d) ?></small><?php endif; ?></td>
        <td><?= !empty($p['es_kit']) ? 'KIT' : 'PZA' ?></td>
        <td class="num"><?= (int)$p['cantidad'] ?></td>
        <?php if ($con_precios): ?>
          <td class="num"><?= e($dinero($p['precio_unitario'] ?? 0)) ?></td>
          <td class="num"><?= e($dinero((float)($p['precio_unitario'] ?? 0) * (int)$p['cantidad'])) ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$partidas): ?><tr><td colspan="<?= $cols ?>">SIN PRODUCTOS</td></tr><?php endif; ?>
    </tbody>
  </table>

  <div class="pie">
    <div class="comentarios">
      <span class="piezas">TOTAL DE PIEZAS: <?= $piezas ?></span>
      <strong>COMENTARIOS:</strong>
      <div><?= $v['nota'] ? e($v['nota']) : '' ?></div>
      <?php if ($pagos): ?>
        <div class="pagos"><strong>PAGOS:</strong>
          <?php foreach ($pagos as $p): ?><div><?= e(date('d/m/Y', strtotime($p['fecha']))) ?> · <?= e((string)$p['nota']) ?> · $<?= e($dinero($p['importe'])) ?> · <?= e(texto_cuenta_pago($p['cuenta'], $p['terminacion'])) ?></div><?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($apartado_abierto): ?><p style="margin-top:.6rem"><strong>APARTADO: LA MERCANCÍA SE ENVÍA AL LIQUIDAR EL SALDO.</strong></p><?php endif; ?>
      <?php if ($v['es_nota']): ?><p style="margin-top:1.2rem">GRACIAS POR SU COMPRA.</p><?php endif; ?>
    </div>
    <?php if ($con_precios): ?>
    <div class="totales">
      <div class="etq">SUBTOTAL</div><div class="num"><?= e($dinero($t['subtotal'])) ?></div>
      <?php if ($t['descuento'] > 0): ?><div class="etq">DESCUENTO</div><div class="num">-<?= e($dinero($t['descuento'])) ?></div><?php endif; ?>
      <div class="etq">ENVÍO</div><div class="num"><?= $t['envio'] > 0 ? e($dinero($t['envio'])) : '' ?></div>
      <div class="etq">IVA<?= $t['tasa'] > 0 ? ' ' . (int)$t['tasa'] . ' %' : '' ?></div><div class="num"><?= $t['iva'] > 0 ? e($dinero($t['iva'])) : '' ?></div>
      <div class="etq grande">TOTAL</div><div class="num grande"><?= e($dinero($t['total'])) ?></div>
      <div class="etq"><?= count($pagos) > 1 ? 'PAGADO' : 'ANTICIPO' ?></div><div class="num"><?= $t['anticipo'] > 0 ? '-' . e($dinero($t['anticipo'])) : '' ?></div>
      <div class="etq grande">SALDO</div><div class="num grande"><?= e($dinero($t['saldo'])) ?></div>
    </div>
    <?php endif; ?>
  </div>

  <div class="leyenda">
    <div><?= $datos_empresa['leyenda'] !== '' ? nl2br(e($datos_empresa['leyenda'])) : 'REVISE SU MERCANCÍA AL RECIBIRLA. CUALQUIER DIFERENCIA DEBE REPORTARSE DE INMEDIATO.' ?></div>
    <div class="esta-es">ESTA ES SU <?= $titulo_nota ?><small>CONSÉRVELA PARA CUALQUIER ACLARACIÓN.</small></div>
  </div>

  <div class="acciones"><button type="button" onclick="window.print()">Imprimir</button></div>
</div>
<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script>
  document.querySelectorAll('svg.barcode').forEach(function (el) {
    var c = el.dataset.codigo, f = el.dataset.formato || 'CODE128';
    var op = { format: f, height: 36, fontSize: 11, margin: 0, width: 1.3, displayValue: el.dataset.sinTexto !== '1' };
    try { JsBarcode(el, c, op); } catch (e) { op.format = 'CODE128'; try { JsBarcode(el, c, op); } catch (e2) { el.remove(); } }
  });
</script>
</body>
</html>
