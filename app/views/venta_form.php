<?php
/**
 * Registrar o editar una venta. Los productos y las validaciones en vivo los maneja assets/venta_form.js.
 * Con $es_nota (?p=nota_nueva / nota_editar) también pide cliente, precio por producto, condiciones,
 * envío, descuento, IVA y anticipo, y muestra los totales.
 */
$es_nota = $es_nota ?? false;
$v_form = fn(string $k): string => is_scalar($form[$k] ?? null) ? (string)$form[$k] : '';
$canal_sel = (int)$v_form('canal_id');
$editando = $venta !== null;
if ($es_nota) {
    $accion = $editando ? '?p=nota_editar&amp;id=' . (int)$venta['id'] : '?p=nota_nueva';
    $volver = $editando ? '?p=venta&amp;id=' . (int)$venta['id'] : '?p=notas';
    $volver_txt = $editando ? 'la nota' : 'notas de venta';
} else {
    $accion = $editando ? '?p=venta_editar&amp;id=' . (int)$venta['id'] : '?p=venta_nueva';
    $volver = $editando ? '?p=venta&amp;id=' . (int)$venta['id'] : '?p=salidas';
    $volver_txt = $editando ? 'la venta' : 'salidas';
}
$cliente_sel = $v_form('cliente_id');
?>
<p><a href="<?= $volver ?>">← Volver a <?= $volver_txt ?></a></p>
<?php if ($es_nota): ?>
<h1><?= $editando ? 'Editar nota ' . e($venta['folio']) : 'Nueva nota de venta' ?></h1>
<p class="sutil">Para las ventas de WhatsApp. Al registrarla recibe su folio de nota (N-00001…), sus piezas quedan apartadas y se revisan en la puerta antes de salir. Todo se guarda en mayúsculas.</p>
<?php else: ?>
<h1><?= $editando ? 'Editar venta ' . e($venta['folio']) : 'Registrar venta' ?></h1>
<p class="sutil">La venta queda registrada y se revisa en la puerta antes de salir. Mientras tanto, sus piezas quedan apartadas.</p>
<?php endif; ?>

<?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
<?php if (!$opciones['trabajadores']): ?>
  <div class="aviso aviso-aviso">No hay trabajadores en Listas. <?= puede('listas') ? '<a href="?p=listas&amp;tab=trabajador">Agrégalos aquí</a>.' : 'Pide a un administrador que los agregue.' ?></div>
<?php endif; ?>

<form method="post" action="<?= $accion ?>" class="tarjeta form-venta" id="form-venta" autocomplete="off" data-nota="<?= $es_nota ? 1 : 0 ?>">
  <?= campo_csrf() ?>
  <input type="hidden" name="id_cliente" id="venta-id-cliente" value="<?= e($v_form('id_cliente')) ?>">

  <?php if ($es_nota): ?>
  <section class="nota-cliente">
    <h2>Cliente</h2>
    <div class="form-venta-datos">
      <label>Cliente <span class="rojo">*</span>
        <select name="cliente_id" id="nota-cliente" required>
          <option value="">Elige…</option>
          <option value="nuevo" <?= $cliente_sel === 'nuevo' ? 'selected' : '' ?>>+ Cliente nuevo</option>
          <?php foreach ($clientes as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= $cliente_sel === (string)$c['id'] ? 'selected' : '' ?>
                    data-vendido="<?= e(texto_vendido_a($c)) ?>" data-enviar="<?= e(texto_enviar_a($c)) ?>" data-telefono="<?= e((string)$c['telefono']) ?>"><?= e($c['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="ayuda"><a href="?p=clientes" target="_blank">Ver o editar clientes</a> · el teléfono de la venta se toma del cliente si lo dejas vacío.</small>
      </label>
    </div>
    <div class="nota-cliente-nuevo form-venta-datos" id="nota-cliente-nuevo" hidden>
      <?php $cn = (array)($form['cliente'] ?? []); $vc = fn(string $k): string => is_scalar($cn[$k] ?? null) ? (string)$cn[$k] : ''; ?>
      <label>Nombre o razón social <span class="rojo">*</span><input name="cliente[nombre]" value="<?= e($vc('nombre')) ?>" maxlength="150" class="mayus"></label>
      <label>RFC <span class="sutil">(opcional)</span><input name="cliente[rfc]" value="<?= e($vc('rfc')) ?>" maxlength="13" class="mayus"></label>
      <label>Teléfono <span class="sutil">(opcional)</span><input name="cliente[telefono]" value="<?= e($vc('telefono')) ?>" maxlength="20" inputmode="tel"></label>
      <label>Correo <span class="sutil">(opcional)</span><input type="email" name="cliente[email]" value="<?= e($vc('email')) ?>" maxlength="150"></label>
      <label class="campo-ancho">Dirección <span class="sutil">(opcional)</span><input name="cliente[direccion]" value="<?= e($vc('direccion')) ?>" maxlength="255" class="mayus"></label>
      <label class="campo-ancho">Dirección de envío <span class="sutil">(si es otra)</span><input name="cliente[direccion_envio]" value="<?= e($vc('direccion_envio')) ?>" maxlength="255" class="mayus"></label>
      <p class="sutil campo-ancho">Se guarda en Clientes al registrar la nota.</p>
    </div>
    <div class="nota-direcciones" id="nota-direcciones" hidden>
      <div><strong>Vendido a</strong><pre id="nota-vendido"></pre></div>
      <div><strong>Enviar a</strong><pre id="nota-enviar"></pre></div>
    </div>
  </section>
  <?php endif; ?>

  <div class="form-venta-datos">
    <label>Quién hizo la venta <span class="rojo">*</span>
      <select name="vendedor_id" required>
        <option value="">Elige…</option>
        <?php foreach ($opciones['trabajadores'] as $id => $n): ?>
          <option value="<?= (int)$id ?>" <?= $v_form('vendedor_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Día de la venta <span class="rojo">*</span>
      <input type="date" name="fecha_venta" value="<?= e($v_form('fecha_venta') ?: date('Y-m-d')) ?>" max="<?= date('Y-m-d') ?>" required>
    </label>
    <label>Quién va a hacer el paquete
      <select name="surtidor_id">
        <option value="">Sin asignar</option>
        <?php foreach ($opciones['trabajadores'] as $id => $n): ?>
          <option value="<?= (int)$id ?>" <?= $v_form('surtidor_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
        <?php endforeach; ?>
      </select>
      <small class="ayuda">Es quien saca los productos de la bodega.</small>
    </label>
  </div>

  <?php if ($es_nota): ?>
  <section class="nota-venta-pago">
    <h2>Venta y pago</h2>
    <p class="sutil">Con esto se cuentan las ventas de cada vendedor, en cada teléfono, y los pagos que llegan a cada tarjeta (Notas de venta → Resumen).</p>
    <div class="form-venta-datos">
      <label>Teléfono donde se vendió <span class="rojo">*</span>
        <select name="linea_venta_id" required>
          <option value="">Elige…</option>
          <?php foreach ($opciones['lineas_venta'] as $id => $n): ?>
            <option value="<?= (int)$id ?>" <?= $v_form('linea_venta_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if (!$opciones['lineas_venta']): ?><small class="ayuda rojo">No hay teléfonos de venta. <?= puede('listas') ? '<a href="?p=listas&amp;tab=linea_venta">Agrégalos en Listas</a>.' : 'Pide a un administrador que los agregue en Listas.' ?></small><?php endif; ?>
      </label>
      <?php if ($editando): ?>
        <input type="hidden" name="cuenta_pago_id" value="<?= e($v_form('cuenta_pago_id')) ?>">
      <?php else: ?>
      <label>Tarjeta donde se recibió el pago <span class="sutil">(terminación)</span>
        <select name="cuenta_pago_id" id="nota-tarjeta">
          <option value="">Todavía no paga</option>
          <?php foreach ($opciones['cuentas_pago'] as $id => $n): ?>
            <option value="<?= (int)$id ?>" <?= $v_form('cuenta_pago_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="ayuda">Obligatoria si hay anticipo (lo que ya pagó). Las tarjetas y su terminación se dan de alta en Listas → Cuentas de pago.</small>
      </label>
      <?php endif; ?>
    </div>
    <label class="check nota-apartado">
      <input type="checkbox" name="es_apartado" value="1" id="nota-apartado" <?= $v_form('es_apartado') ? 'checked' : '' ?>>
      <span><strong>Es apartado</strong> — producto sobre pedido o que se paga en varias fechas: deja un anticipo, las piezas se le guardan y <strong>no se surte hasta que liquide</strong>.</span>
    </label>
  </section>
  <?php endif; ?>

  <fieldset class="canales">
    <legend>Canal de la venta <span class="rojo">*</span></legend>
    <?php foreach ($opciones['canales'] as $c): ?>
      <label class="canal-opcion">
        <input type="radio" name="canal_id" value="<?= (int)$c['id'] ?>" <?= $canal_sel === (int)$c['id'] ? 'checked' : '' ?> required
               data-pide-cuenta-ml="<?= (int)$c['pide_cuenta_ml'] ?>" data-pide-numero="<?= (int)$c['pide_numero_venta'] ?>" data-pide-telefono="<?= (int)$c['pide_telefono'] ?>">
        <span><?= e($c['nombre']) ?></span>
      </label>
    <?php endforeach; ?>
  </fieldset>

  <div class="form-venta-datos">
    <label data-segun="cuenta-ml" hidden>Cuenta de Mercado Libre <span class="rojo">*</span>
      <select name="cuenta_ml_id">
        <option value="">Elige…</option>
        <?php foreach ($opciones['cuentas_ml'] as $id => $n): ?>
          <option value="<?= (int)$id ?>" <?= $v_form('cuenta_ml_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label data-segun="numero" hidden>Número de venta <span class="rojo">*</span>
      <input name="numero_venta" value="<?= e($v_form('numero_venta')) ?>" maxlength="60" inputmode="numeric">
    </label>
    <label data-segun="telefono" hidden><?= $es_nota ? 'Teléfono del cliente' : 'Teléfono' ?> <span class="rojo">*</span>
      <input name="telefono" value="<?= e($v_form('telefono')) ?>" maxlength="20" inputmode="tel" placeholder="10 dígitos">
    </label>
    <?php if (!$es_nota): ?>
    <label>A qué cuenta fue el pago
      <select name="cuenta_pago_id">
        <option value="">Sin especificar</option>
        <?php foreach ($opciones['cuentas_pago'] as $id => $n): ?>
          <option value="<?= (int)$id ?>" <?= $v_form('cuenta_pago_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
  </div>

  <section class="venta-productos">
    <h2>Productos de la <?= $es_nota ? 'nota' : 'venta' ?></h2>
    <?php parcial('buscador_escaneo', ['id' => 'venta-buscar', 'nombre' => 'venta_buscar', 'sin_form' => true,
        'placeholder' => 'Escanea o busca por nombre, SKU o código']); ?>
    <div id="venta-resultados" class="cap-resultados" hidden></div>
    <div class="tabla-scroll">
    <table class="tabla tabla-responsiva" id="venta-partidas">
      <thead><tr><th>Producto</th><th class="num">Disponible</th><th class="num">Cantidad</th><?php if ($es_nota): ?><th class="num">Precio unitario</th><th class="num">Importe</th><?php endif; ?><th></th></tr></thead>
      <tbody></tbody>
    </table>
    </div>
    <p class="sutil" id="venta-vacia">Todavía no hay productos. Escanea o busca para agregarlos; escanear otra vez el mismo producto suma 1.</p>
    <script type="application/json" id="venta-productos-iniciales"><?= json_encode($productos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </section>

  <?php if ($es_nota): ?>
  <section class="nota-totales">
    <h2>Condiciones y totales</h2>
    <div class="nota-totales-grid">
      <div class="form-venta-datos">
        <label>Condiciones
          <input name="condiciones" value="<?= e($v_form('condiciones')) ?>" maxlength="40" list="lista-condiciones">
          <datalist id="lista-condiciones"><?php foreach (CONDICIONES_NOTA as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
        </label>
        <label>Envío vía
          <input name="envio_via" value="<?= e($v_form('envio_via')) ?>" maxlength="60" list="lista-envio" placeholder="Paquetería o recoge en tienda">
          <datalist id="lista-envio"><option value="RECOGE EN TIENDA"><?php foreach ($paqueterias as $n): ?><option value="<?= e($n) ?>"><?php endforeach; ?></datalist>
        </label>
        <label>Costo de envío
          <input name="costo_envio" value="<?= e($v_form('costo_envio') === '0.00' ? '' : $v_form('costo_envio')) ?>" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" data-total>
        </label>
        <label>Descuento <span class="sutil">(importe)</span>
          <input name="descuento" value="<?= e($v_form('descuento') === '0.00' ? '' : $v_form('descuento')) ?>" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" data-total>
        </label>
        <label>IVA
          <select name="iva_tasa" data-total>
            <?php $tasa_sel = (string)(int)$v_form('iva_tasa'); foreach (TASAS_IVA as $k => $t): ?>
              <option value="<?= e($k) ?>" <?= $tasa_sel === (string)$k ? 'selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
          </select>
          <small class="ayuda">Con IVA, los precios se capturan sin IVA y el IVA se suma.</small>
        </label>
        <?php if ($editando): ?>
          <input type="hidden" name="anticipo" value="<?= e(number_format((float)$venta['anticipo'], 2, '.', '')) ?>" data-total>
          <p class="ayuda">Pagado: <strong><?= e(texto_dinero($venta['anticipo'])) ?></strong>. Los abonos y la liquidación se registran en la ficha de la nota (sección Pagos).</p>
        <?php else: ?>
        <label>Anticipo <span class="sutil">(lo que ya pagó)</span>
          <input name="anticipo" value="<?= e($v_form('anticipo') === '0.00' ? '' : $v_form('anticipo')) ?>" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" data-total>
        </label>
        <?php endif; ?>
      </div>
      <dl class="nota-resumen" id="nota-resumen" aria-live="polite">
        <dt>Subtotal</dt><dd data-t="subtotal">$0.00</dd>
        <dt>Descuento</dt><dd data-t="descuento">$0.00</dd>
        <dt>IVA</dt><dd data-t="iva">$0.00</dd>
        <dt>Envío</dt><dd data-t="envio">$0.00</dd>
        <dt class="fuerte">Total</dt><dd class="fuerte" data-t="total">$0.00</dd>
        <dt>Anticipo</dt><dd data-t="anticipo">$0.00</dd>
        <dt class="fuerte">Saldo</dt><dd class="fuerte" data-t="saldo">$0.00</dd>
      </dl>
    </div>
  </section>
  <?php endif; ?>

  <label class="campo-ancho"><?= $es_nota ? 'Comentarios' : 'Nota' ?> <span class="sutil">(opcional<?= $es_nota ? ', salen impresos en la nota' : '' ?>)</span>
    <input name="nota" value="<?= e($v_form('nota')) ?>" maxlength="255">
  </label>

  <p class="aviso aviso-aviso sin-margen" id="venta-razon" hidden></p>
  <div class="botones">
    <button class="btn btn-primario" id="venta-registrar"><?= $editando ? 'Guardar cambios' : ($es_nota ? 'Registrar nota de venta' : 'Registrar venta') ?></button>
    <a class="btn" href="<?= $volver ?>">Cancelar</a>
  </div>
</form>

<div id="elegir" class="modal" hidden>
  <div class="modal-caja">
    <h2 id="elegir-titulo">Elige el producto</h2>
    <div id="elegir-lista"></div>
    <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
  </div>
</div>
<script src="assets/venta_form.js?v=5" defer></script>
