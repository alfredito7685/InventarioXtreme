<?php
/**
 * Escáner rápido (Salida, Ajuste y Chequeo). La barra de arriba elige el movimiento; esta pantalla trae uno solo
 * ($modo) para que no haya dos formas de cambiarlo. Izquierda: escanear; derecha: escaneos de esta sesión.
 */
$info = [
    'entrada' => ['Entrada', 'Llega mercancía: suma al stock.'],
    'salida' => ['Salida', 'Sale por venta: resta del stock. Un kit descuenta cada pieza. Los pedidos se surten desde Pedidos.'],
    'devolucion' => ['Devolución', 'Regresa un cliente: suma al stock.'],
    'ajuste' => ['Ajuste', 'Corrige el stock: escanea el producto y escribe cuántas hay de verdad; la app ajusta la diferencia. Para un anaquel completo usa Contar anaquel.'],
    'chequeo' => ['Chequeo', 'Solo verificar que el producto es el correcto. No cambia el stock.'],
];
?>
<?php parcial('modos_escanear'); ?>
<div id="escaner" class="escanear-rejilla" data-puede-crear="<?= puede('editar_producto') ? '1' : '0' ?>" data-puede-deshacer="<?= puede('deshacer') ? '1' : '0' ?>">
  <div class="escanear-captura">
    <div class="modos" hidden>
      <button type="button" class="modo modo-<?= e($modo) ?> activo" data-modo="<?= e($modo) ?>"><?= e($info[$modo][0]) ?></button>
    </div>
    <h1 class="titulo-modo"><?= e($info[$modo][0]) ?></h1>
    <p class="sutil" id="modo-ayuda"><?= e($info[$modo][1]) ?></p>
    <script type="application/json" id="modos-info"><?= json_encode($info, JSON_UNESCAPED_UNICODE) ?></script>

    <div class="escaner-panel">
      <label for="codigo" class="etiqueta-grande">Escanea el producto</label>
      <div class="escaner-entrada">
        <input id="codigo" class="codigo-grande" placeholder="Escanea aquí o escribe el código y Enter" autocomplete="off" autocapitalize="none" spellcheck="false" autofocus>
        <button type="button" class="btn btn-camara" id="btn-camara">📷 Cámara</button>
      </div>
      <div class="escaner-opciones">
        <label id="lbl-cantidad">Cantidad <input id="cantidad" type="number" min="1" value="1" inputmode="numeric"></label>
        <label class="check" id="lbl-mantener"><input type="checkbox" id="mantener"> Mantener cantidad</label>
        <label class="crece">Número de venta <span class="sutil">(recomendado)</span> <input id="referencia" placeholder="Folio o número de venta, guía o factura" autocomplete="off"></label>
        <label class="check" id="lbl-esperado" hidden><input type="checkbox" id="usar-esperado"> Comparar contra un producto esperado</label>
      </div>
      <div id="esperado-box" class="esperado" hidden>
        <span>Producto esperado:</span> <strong id="esperado-txt">escanea primero el producto que debe ir</strong>
        <button type="button" class="link" id="esperado-limpiar">Cambiar</button>
      </div>
    </div>
    <div id="resultado" class="resultado" hidden></div>
  </div>

  <section class="tarjeta escanear-sesion">
    <h2>Escaneos de esta sesión</h2>
    <div class="tabla-scroll"><table class="tabla" id="recientes">
      <thead><tr><th>Hora</th><th>Tipo</th><th>Producto</th><th class="num">Cant.</th><th class="num">Stock</th><th></th></tr></thead>
      <tbody></tbody>
    </table></div>
    <p class="sutil nota-pie">Todo lo que se escanea queda en <a href="?p=historial">Historial</a>.</p>
  </section>

  <div id="elegir" class="modal" hidden>
    <div class="modal-caja">
      <h2>Este código es de varios productos</h2>
      <p class="sutil">Elige cuál es:</p>
      <div id="elegir-lista"></div>
      <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
    </div>
  </div>
</div>
<?php /* ZXing se precarga aquí para que la cámara abra rápido en iPhone; en otras pantallas se carga al abrir la cámara. */ ?>
<script src="assets/vendor/zxing.min.js" defer></script>
<script src="assets/escanear.js?v=4" defer></script>
