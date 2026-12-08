<?php
$info = [
    'entrada' => ['Entrada', 'Llega mercancía: cada escaneo suma al stock.'],
    'salida' => ['Salida', 'Se vende o se surte: cada escaneo resta del stock. Un kit descuenta cada pieza.'],
    'devolucion' => ['Devolución', 'Un cliente regresa un producto: suma al stock.'],
    'ajuste' => ['Conteo', 'Escanea y escribe cuántas hay físicamente. La app corrige la diferencia.'],
    'chequeo' => ['Verificar', 'Revisa que el producto sea el correcto antes de empacar. No cambia el stock.'],
];
$iconos = [];
foreach (['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'ok', 'x', 'aviso', 'deshacer', 'kit', 'buscar'] as $n) $iconos[$n] = icono($n);
?>
<div class="escaner" id="escaner" data-modo="<?= e($modos[0]) ?>" data-puede-crear="<?= puede('editar_producto') ? '1' : '0' ?>" data-puede-deshacer="<?= puede('deshacer') ? '1' : '0' ?>">
  <div class="escaner-cab">
    <h1>Escanear</h1>
  </div>

  <div class="modos" role="tablist" aria-label="Qué vas a registrar">
    <span class="modos-pista" aria-hidden="true"></span>
    <?php foreach ($modos as $i => $m): ?>
      <button type="button" role="tab" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" class="modo<?= $i === 0 ? ' activo' : '' ?>" data-modo="<?= $m ?>"><?= icono($m) ?><span><?= e($info[$m][0]) ?></span></button>
    <?php endforeach; ?>
  </div>
  <p class="modo-ayuda" id="modo-ayuda" aria-live="polite"><?= e($info[$modos[0]][1]) ?></p>
  <script type="application/json" id="modos-info"><?= json_encode($info, JSON_UNESCAPED_UNICODE) ?></script>
  <script type="application/json" id="iconos"><?= json_encode($iconos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>

  <div class="escaner-panel">
    <div class="campo-codigo">
      <?= icono('codigo') ?>
      <input id="codigo" class="codigo-grande" placeholder="Escanea, o escribe para buscar" aria-label="Escanea un código o escribe para buscar un producto" aria-autocomplete="list" aria-controls="sugerencias" autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="go" autofocus>
      <ul class="sugerencias" id="sugerencias" role="listbox" hidden></ul>
      <button type="button" class="btn btn-camara" id="btn-camara" aria-label="Escanear con la cámara"><?= icono('camara') ?><span>Cámara</span></button>
    </div>
    <div class="estado-lector" id="estado-lector" role="status">
      <span class="punto"></span><span id="estado-txt">Listo para escanear</span><span class="cola" id="cola" hidden></span>
    </div>
    <div class="escaner-opciones">
      <div id="lbl-cantidad">
        <label for="cantidad" style="margin-bottom:.4rem">Piezas por escaneo</label>
        <div class="paso-cantidad">
          <button type="button" id="cant-menos" aria-label="Una pieza menos"><?= icono('menos') ?></button>
          <input id="cantidad" type="number" min="1" max="9999" value="1" inputmode="numeric">
          <button type="button" id="cant-mas" aria-label="Una pieza más"><?= icono('mas') ?></button>
        </div>
      </div>
      <label class="check" id="lbl-mantener"><input type="checkbox" id="mantener"> Mantener piezas</label>
      <label class="campo-ref" id="lbl-referencia">Referencia de venta, guía o factura <input id="referencia" placeholder="Opcional" autocomplete="off" enterkeyhint="done"></label>
      <label class="check" id="lbl-esperado" hidden><input type="checkbox" id="usar-esperado"> Comparar contra el producto del pedido</label>
    </div>
    <div id="ref-activa-box" hidden style="margin-top:.9rem">
      <span class="ref-activa">Todo lo que escanees se guarda con la referencia <strong id="ref-activa-txt"></strong>
        <button type="button" id="ref-quitar" aria-label="Quitar referencia"><?= icono('x') ?></button></span>
    </div>
    <div id="esperado-box" class="esperado" hidden>
      <span>Producto del pedido:</span> <strong id="esperado-txt">escanea primero el producto que debe ir</strong>
      <button type="button" class="link" id="esperado-limpiar">Cambiar</button>
    </div>
  </div>

  <div id="resultado" class="resultado" hidden aria-live="assertive"></div>

  <div id="camara" class="camara" hidden>
    <video id="video" playsinline muted></video>
    <div class="camara-guia"></div>
    <button type="button" class="btn btn-grande" id="cerrar-camara">Cerrar cámara</button>
  </div>

  <div id="elegir" class="modal" hidden>
    <div class="modal-caja" role="dialog" aria-modal="true" aria-labelledby="elegir-titulo">
      <h2 id="elegir-titulo">Este código es de varios productos</h2>
      <p class="sutil">Elige cuál tienes en la mano:</p>
      <div id="elegir-lista"></div>
      <button type="button" class="btn btn-bloque" id="elegir-cancelar">Cancelar</button>
    </div>
  </div>

  <section class="tarjeta">
    <div class="tarjeta-cab"><h2>Escaneos de esta sesión</h2><span class="sutil" id="cuenta-recientes"></span></div>
    <ul class="recientes" id="recientes"></ul>
    <p class="vacio-recientes" id="vacio-recientes">Aquí aparece cada escaneo, con opción de deshacer.</p>
  </section>
</div>
<script src="assets/vendor/zxing.min.js" defer></script>
<script src="assets/escaner.js?v=3" defer></script>
