<?php
/** Resumen de notas de venta: ventas y pagos por vendedor, por teléfono de venta y por tarjeta. */
$t = $res['todo'];
$url_csv = '?p=notas&amp;tab=resumen&amp;desde=' . e($desde) . '&amp;hasta=' . e($hasta) . '&amp;csv=1';
$tabla = function (string $titulo, string $columna, array $filas) { ?>
  <section class="tarjeta">
    <h2><?= e($titulo) ?></h2>
    <div class="tabla-scroll">
    <table class="tabla tabla-responsiva">
      <thead><tr><th><?= e($columna) ?></th><th class="num">Notas</th><th class="num">Piezas</th><th class="num">Vendido</th><th class="num">Pagado</th><th class="num">Por cobrar</th></tr></thead>
      <tbody>
      <?php if (!$filas): ?><tr class="fila-vacia"><td colspan="6"><span class="sutil">Sin notas en el periodo.</span></td></tr><?php endif; ?>
      <?php foreach ($filas as $nombre => $x): ?>
        <tr>
          <td class="celda-principal"><strong><?= e((string)$nombre) ?></strong></td>
          <td data-etiqueta="Notas" class="num"><?= (int)$x['notas'] ?></td>
          <td data-etiqueta="Piezas" class="num"><?= (int)$x['piezas'] ?></td>
          <td data-etiqueta="Vendido" class="num fuerte"><?= e(texto_dinero($x['total'])) ?></td>
          <td data-etiqueta="Pagado" class="num"><?= e(texto_dinero($x['pagado'])) ?></td>
          <td data-etiqueta="Por cobrar" class="num"><?= $x['saldo'] > 0 ? e(texto_dinero($x['saldo'])) : '<span class="verde">$0.00</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>
<?php };
?>
<div class="titulo-fila">
  <h1>Notas de venta</h1>
  <div class="acciones">
    <a class="btn" href="<?= $url_csv ?>">Exportar CSV</a>
    <a class="btn btn-primario" href="?p=nota_nueva">+ Nueva nota</a>
  </div>
</div>
<nav class="pestanas" aria-label="Notas de venta">
  <a href="?p=notas" class="pestana">Notas</a>
  <a href="?p=notas&amp;tab=resumen" class="pestana activa" aria-current="page">Resumen</a>
</nav>
<p class="sutil">Por día de la venta, sin las canceladas. "Pagado" es el anticipo registrado en cada nota, sumado por la tarjeta donde se recibió.</p>

<form method="get" class="barra-herramientas form-periodo">
  <input type="hidden" name="p" value="notas"><input type="hidden" name="tab" value="resumen">
  <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>" max="<?= date('Y-m-d') ?>"></label>
  <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>" max="<?= date('Y-m-d') ?>"></label>
  <button class="btn">Ver</button>
</form>

<div class="cifras cifras-chicas">
  <div class="cifra"><span class="num"><?= (int)$t['notas'] ?></span><span>Notas</span></div>
  <div class="cifra"><span class="num"><?= (int)$t['piezas'] ?></span><span>Piezas</span></div>
  <div class="cifra"><span class="num"><?= e(texto_dinero($t['total'])) ?></span><span>Vendido</span></div>
  <div class="cifra"><span class="num"><?= e(texto_dinero($t['pagado'])) ?></span><span>Pagado</span></div>
  <div class="cifra"><span class="num"><?= e(texto_dinero($t['saldo'])) ?></span><span>Por cobrar</span></div>
</div>

<?php
$tabla('Por vendedor', 'Vendedor', $res['vendedor']);
$tabla('Por teléfono de venta', 'Teléfono', $res['linea']);
$tabla('Pagos por tarjeta', 'Tarjeta', $res['tarjeta']);
