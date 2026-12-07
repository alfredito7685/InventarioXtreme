<?php
$info = [
    'entrada' => ['Entrada', 'Llega mercancía: suma al stock.'],
    'salida' => ['Salida', 'Se vende o se surte: resta del stock. Un kit descuenta cada pieza.'],
    'devolucion' => ['Devolución', 'Regresa un producto vendido: suma al stock.'],
    'ajuste' => ['Corregir existencia', 'Solo administrador: escanea un producto y escribe cuántas hay; la app corrige la diferencia al momento. Para revisar un pasillo o sección completa usa Conteo físico.'],
    'chequeo' => ['Chequeo', 'Solo revisa si el producto es el correcto. No cambia el stock.'],
];
?>
<?php parcial('pestanas_grupo', ['grupo' => 'escanear', 'actual' => 'escanear']); ?>
<div id="escaner" data-puede-crear="<?= puede('editar_producto') ? '1' : '0' ?>" data-puede-deshacer="<?= puede('deshacer') ? '1' : '0' ?>">
  <div class="modos" role="tablist">
    <?php foreach ($modos as $i => $m): ?>
      <button type="button" class="modo modo-<?= $m ?> <?= $i === 0 ? 'activo' : '' ?>" data-modo="<?= $m ?>"><?= e($info[$m][0]) ?></button>
    <?php endforeach; ?>
  </div>
  <p class="sutil" id="modo-ayuda"><?= e($info[$modos[0]][1]) ?></p>
  <script type="application/json" id="modos-info"><?= json_encode($info, JSON_UNESCAPED_UNICODE) ?></script>

  <div class="escaner-panel">
    <div class="escaner-entrada">
      <input id="codigo" class="codigo-grande" placeholder="Escanea aquí o escribe el código y Enter" autocomplete="off" autocapitalize="none" spellcheck="false" autofocus>
      <button type="button" class="btn btn-camara" id="btn-camara">📷 Cámara</button>
    </div>
    <div class="escaner-opciones">
      <label id="lbl-cantidad">Cantidad por escaneo <input id="cantidad" type="number" min="1" value="1"></label>
      <label class="check" id="lbl-mantener"><input type="checkbox" id="mantener"> Mantener cantidad</label>
      <label>Referencia (venta, guía o factura) <input id="referencia" placeholder="Opcional" autocomplete="off"></label>
      <label class="check" id="lbl-esperado" hidden><input type="checkbox" id="usar-esperado"> Comparar contra un producto esperado</label>
    </div>
    <div id="esperado-box" class="esperado" hidden>
      <span>Producto esperado:</span> <strong id="esperado-txt">escanea primero el producto que debe ir</strong>
      <button type="button" class="link" id="esperado-limpiar">Cambiar</button>
    </div>
  </div>

  <div id="resultado" class="resultado" hidden></div>

  <div id="elegir" class="modal" hidden>
    <div class="modal-caja">
      <h2>Este código es de varios productos</h2>
      <p class="sutil">Elige cuál es:</p>
      <div id="elegir-lista"></div>
      <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
    </div>
  </div>

  <section class="tarjeta">
    <h2>Escaneos de esta sesión</h2>
    <div class="tabla-scroll"><table class="tabla" id="recientes">
      <thead><tr><th>Hora</th><th>Tipo</th><th>Producto</th><th class="num">Cant.</th><th class="num">Stock</th><th></th></tr></thead>
      <tbody></tbody>
    </table></div>
  </section>
</div>
<?php /* ZXing se precarga aquí para que la cámara abra rápido en iPhone; en otras pantallas se carga al abrir la cámara. */ ?>
<script src="assets/vendor/zxing.min.js" defer></script>
<script src="assets/escanear.js?v=3" defer></script>
