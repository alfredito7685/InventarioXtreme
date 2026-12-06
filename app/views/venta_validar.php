<?php
/** Validación en puerta: escanear cada pieza de la venta. Lo maneja assets/venta_validar.js. */
$vid = (int)$v['id'];
?>
<p><a href="?p=venta&amp;id=<?= $vid ?>">← Volver a la venta</a></p>
<h1>Validar <span class="mono"><?= e($v['folio']) ?></span></h1>
<p class="sutil"><?= e(texto_canal_venta($v)) ?><?= $v['surtidor'] ? ' · Saca: ' . e($v['surtidor']) : '' ?></p>

<section class="tarjeta captura" id="validar" data-venta="<?= $vid ?>">
  <?php parcial('buscador_escaneo', ['id' => 'val-codigo', 'nombre' => 'val', 'sin_form' => true, 'autofocus' => true,
      'placeholder' => 'Escanea cada pieza']); ?>
  <div id="val-estado" class="resultado res-espera" aria-live="assertive">Escanea las piezas de la venta, una por una.</div>
  <div class="val-total"><strong id="val-cuenta">0 de 0</strong> piezas
    <div class="barra-avance"><span id="val-barra" style="width:0"></span></div>
  </div>
</section>

<section class="tarjeta">
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva" id="val-tabla">
    <thead><tr><th>Producto</th><th>Ubicación</th><th>Código</th><th class="num">Escaneadas</th></tr></thead>
    <tbody>
    <?php foreach ($avance as $a): ?>
      <tr data-producto="<?= (int)$a['producto_id'] ?>" data-requeridas="<?= (int)$a['requeridas'] ?>" data-escaneadas="<?= (int)$a['escaneadas'] ?>">
        <td class="celda-principal"><strong><?= e($a['nombre']) ?></strong><?= $a['sku'] ? ' <span class="mono sutil">' . e($a['sku']) . '</span>' : '' ?></td>
        <td data-etiqueta="Ubicación"><?= e(texto_ubicacion($a['piso'], $a['seccion']) ?: '—') ?></td>
        <td data-etiqueta="Código" class="mono"><?= e($a['codigo'] ?? '—') ?></td>
        <td data-etiqueta="Escaneadas" class="num fuerte"><span class="val-n"><?= (int)$a['escaneadas'] ?></span> / <?= (int)$a['requeridas'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<form method="post" action="?p=venta&amp;id=<?= $vid ?>" id="val-confirmar" class="botones" hidden>
  <?= campo_csrf() ?><input type="hidden" name="accion" value="confirmar">
  <button class="btn btn-primario btn-grande">Confirmar salida</button>
</form>
<form method="post" action="?p=venta&amp;id=<?= $vid ?>" class="botones" onsubmit="return confirm('¿Volver a cero el escaneo de esta venta?')">
  <?= campo_csrf() ?><input type="hidden" name="accion" value="reiniciar">
  <button class="link">Reiniciar escaneo</button>
</form>

<div id="elegir" class="modal" hidden>
  <div class="modal-caja">
    <h2>Este código es de varias variantes de la venta: ¿cuál es?</h2>
    <div id="elegir-lista"></div>
    <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
  </div>
</div>
<script src="assets/venta_validar.js?v=1" defer></script>
