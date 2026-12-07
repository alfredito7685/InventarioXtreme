<?php
/**
 * Entradas, Devoluciones y Dañados (una sola vista; cambia según $clave).
 * Arriba la captura (escanear o buscar → producto → datos → registrar) y abajo la tabla del tipo.
 * La captura la maneja assets/movimientos.js.
 */
$es_entrada = $clave === 'entradas';
$es_devolucion = $clave === 'devoluciones';
$es_danado = $clave === 'danados';
$campos_motivo = function (string $nombre_grupo) { ?>
  <div class="campos-motivo" data-motivo-grupo="<?= e($nombre_grupo) ?>">
    <div class="campo-motivo"><span class="campo-titulo">Motivo <span class="rojo">*</span></span>
      <select name="motivo" data-cap="motivo" class="solo-lector" tabindex="-1">
        <option value="">Elige el motivo…</option>
        <?php foreach (MOTIVOS_DANADO as $mt): ?><option value="<?= e($mt) ?>"><?= e($mt) ?></option><?php endforeach; ?>
      </select>
      <span class="motivo-botones" role="group" aria-label="Motivo">
        <?php foreach (MOTIVOS_DANADO as $mt): ?><button type="button" class="opcion-btn" data-valor="<?= e($mt) ?>"><?= e(mb_strtoupper(mb_substr($mt, 0, 1)) . mb_strtolower(mb_substr($mt, 1))) ?></button><?php endforeach; ?>
      </span>
    </div>
    <label>Detalle <span class="sutil" data-cap="detalle-ayuda">(opcional)</span>
      <input name="detalle" data-cap="detalle" maxlength="200" autocomplete="off" placeholder="Qué le pasó a la pieza">
    </label>
  </div>
<?php };
?>
<?php parcial('modos_escanear'); ?>
<div class="escanear-rejilla">
<div class="escanear-captura">
<h1 class="titulo-modo"><?= e($cfg['titulo']) ?></h1>
<p class="sutil"><?= e($cfg['proposito']) ?></p>

<section class="tarjeta captura" id="captura"
         data-pantalla="<?= e($clave) ?>"
         data-puede-crear="<?= puede('editar_producto') ? '1' : '0' ?>"
         data-boton="<?= e($cfg['boton']) ?>">
  <?php if ($elegido): ?><script type="application/json" id="cap-elegido"><?= json_encode($elegido, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script><?php endif; ?>

  <?php if ($es_entrada): ?>
  <div class="modos modos-captura" role="tablist" aria-label="Forma de capturar">
    <button type="button" class="modo activo" data-modo-captura="cantidad">Por cantidad</button>
    <button type="button" class="modo" data-modo-captura="pieza">Pieza por pieza</button>
  </div>
  <p class="sutil" id="cap-modo-ayuda">Escanea o busca el producto, escribe cuántas piezas llegaron y registra.</p>
  <?php if ($ordenes): ?>
    <label class="cap-orden">Orden de compra <span class="sutil">(opcional: si lo que llegó es de una orden, elígela)</span>
      <select id="cap-orden">
        <option value="">Sin orden de compra</option>
        <?php foreach ($ordenes as $oid => $txt): ?><option value="<?= (int)$oid ?>" <?= $orden_elegida === (int)$oid ? 'selected' : '' ?>><?= e($txt) ?></option><?php endforeach; ?>
      </select>
    </label>
    <div id="cap-orden-info" class="cap-venta-info" hidden aria-live="polite"></div>
  <?php endif; ?>
  <?php endif; ?>

  <?php parcial('buscador_escaneo', ['id' => 'cap-codigo', 'nombre' => 'cap', 'sin_form' => true, 'autofocus' => !$elegido,
      'placeholder' => 'Escanea o busca por nombre, SKU o código']); ?>

  <div id="cap-resultados" class="cap-resultados" hidden></div>

  <form id="cap-form" class="cap-form" hidden autocomplete="off">
    <div class="cap-producto" id="cap-producto"></div>
    <div class="cap-campos">
      <label>Cantidad <span class="rojo">*</span>
        <input type="number" id="cap-cantidad" min="1" step="1" value="1" inputmode="numeric" required>
      </label>
      <?php if ($es_entrada): ?>
        <label class="check"><input type="checkbox" id="cap-mantener"> Mantener cantidad</label>
        <label>Referencia <span class="sutil">(factura o remisión, opcional)</span>
          <input id="cap-referencia" maxlength="120" placeholder="Ej. F-1234">
        </label>
        <?php if ($ver_costos): ?>
          <label id="cap-costo-campo">Costo por pieza <span class="sutil">(opcional)</span>
            <input id="cap-costo" inputmode="decimal" maxlength="12" placeholder="0.00" class="campo-dinero">
          </label>
        <?php endif; ?>
      <?php elseif ($es_devolucion): ?>
        <label>Número de venta <span class="sutil">(recomendado)</span>
          <input id="cap-referencia" maxlength="120" placeholder="Folio V-00012 o número de venta">
        </label>
        <div id="cap-venta-info" class="cap-venta-info" hidden aria-live="polite"></div>
        <fieldset class="cap-estado">
          <legend>¿Cómo llegó?</legend>
          <label class="opcion-tarjeta opcion-bueno"><input type="radio" name="estado" value="bueno" checked><strong>Bueno</strong><span>vuelve al stock</span></label>
          <label class="opcion-tarjeta opcion-danado"><input type="radio" name="estado" value="danado"><strong>Dañado</strong><span>se aparta</span></label>
        </fieldset>
        <div id="cap-motivo-devolucion" hidden><?php $campos_motivo('devolucion'); ?></div>
      <?php else: ?>
        <?php $campos_motivo('danado'); ?>
      <?php endif; ?>
    </div>
    <div class="botones">
      <button class="btn btn-primario btn-grande" id="cap-registrar"><?= e($cfg['boton']) ?></button>
      <button type="button" class="btn" id="cap-cancelar">Cambiar producto</button>
    </div>
  </form>

  <div id="cap-pieza" class="cap-pieza" hidden></div>
  <div id="cap-estado" class="resultado" hidden aria-live="polite"></div>
</section>

</div>

<div id="elegir" class="modal" hidden>
  <div class="modal-caja">
    <h2 id="elegir-titulo">Elige el producto</h2>
    <div id="elegir-lista"></div>
    <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
  </div>
</div>

<section class="seccion-tabla escanear-sesion">
  <div class="titulo-fila">
    <h2><?= e($cfg['tabla']) ?></h2>
  </div>
  <p class="sutil">Del <?= e(date('d/m/Y', strtotime($desde))) ?> al <?= e(date('d/m/Y', strtotime($hasta))) ?>.
    <?php if ($es_danado): ?>"Recuperar" registra una entrada cuando la pieza se repara o te la cambian.<?php endif; ?></p>
  <div class="barra-herramientas">
    <?php parcial('buscador_escaneo', ['conservar' => ['desde', 'hasta'], 'placeholder' => 'Nombre, SKU, referencia o motivo']); ?>
    <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => [
        ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => $desde],
        ['nombre' => 'hasta', 'etiqueta' => 'Hasta', 'tipo' => 'fecha', 'valor' => $hasta],
    ]]); ?>
  </div>
  <div id="tabla-movs">
    <?php parcial('tabla_movimientos', $tabla); ?>
    <?php parcial('paginacion', ['pg' => $pg]); ?>
  </div>
  <p class="sutil nota-pie">Todo lo que se registra queda en <a href="?p=historial">Historial</a>.</p>
</section>
</div>

<script src="assets/movimientos.js?v=5" defer></script>
