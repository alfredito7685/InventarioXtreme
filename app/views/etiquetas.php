<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Etiqueta <?= e($codigo) ?></title>
<style>
  @page { size: 50mm 25mm; margin: 0; }
  body { margin: 0; font-family: Arial, Helvetica, sans-serif; }
  .controles { padding: 12px; font-size: 14px; background: #f4f4f2; border-bottom: 1px solid #ddd; }
  .controles input { width: 5em; }
  .etiqueta { width: 50mm; height: 25mm; box-sizing: border-box; padding: 1.5mm 2mm; display: flex; flex-direction: column;
              align-items: center; justify-content: center; page-break-after: always; overflow: hidden; }
  .etiqueta .txt { font-size: 7pt; line-height: 1.1; text-align: center; max-height: 2.3em; overflow: hidden; }
  .etiqueta svg { width: 100%; height: 14mm; }
  @media print { .controles { display: none; } }
</style>
</head>
<body>
<form class="controles" method="get">
  <input type="hidden" name="p" value="etiquetas">
  <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
  <input type="hidden" name="codigo" value="<?= e($codigo) ?>">
  Etiquetas de 50 × 25 mm · Cantidad: <input type="number" name="n" min="1" max="200" value="<?= (int)$cantidad ?>">
  <button>Actualizar</button>
  <button type="button" onclick="window.print()">Imprimir</button>
</form>
<?php for ($i = 0; $i < $cantidad; $i++): ?>
  <div class="etiqueta">
    <div class="txt"><?= e(mb_substr(trim(($p['marca'] ?? '') . ' ' . $p['nombre']), 0, 60)) ?></div>
    <svg class="barcode" data-codigo="<?= e($codigo) ?>"></svg>
  </div>
<?php endfor; ?>
<script src="assets/vendor/JsBarcode.all.min.js"></script>
<script>
  document.querySelectorAll('svg.barcode').forEach(function (el) {
    var c = el.getAttribute('data-codigo');
    var fmt = /^\d{12}$/.test(c) ? 'UPC' : (/^\d{13}$/.test(c) ? 'EAN13' : 'CODE128');
    try { JsBarcode(el, c, { format: fmt, height: 40, fontSize: 12, margin: 0, width: 1.6 }); }
    catch (e) { JsBarcode(el, c, { format: 'CODE128', height: 40, fontSize: 12, margin: 0, width: 1.6 }); }
  });
</script>
</body>
</html>
