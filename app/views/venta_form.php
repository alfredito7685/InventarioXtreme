<?php
/** Registrar o editar una venta. Los productos y las validaciones en vivo los maneja assets/venta_form.js. */
$v_form = fn(string $k): string => is_scalar($form[$k] ?? null) ? (string)$form[$k] : '';
$canal_sel = (int)$v_form('canal_id');
$editando = $venta !== null;
$accion = $editando ? '?p=venta_editar&amp;id=' . (int)$venta['id'] : '?p=venta_nueva';
?>
<p><a href="<?= $editando ? '?p=venta&amp;id=' . (int)$venta['id'] : '?p=salidas' ?>">← Volver a <?= $editando ? 'la venta' : 'salidas' ?></a></p>
<h1><?= $editando ? 'Editar venta ' . e($venta['folio']) : 'Registrar venta' ?></h1>
<p class="sutil">La venta queda registrada y se revisa en la puerta antes de salir. Mientras tanto, sus piezas quedan apartadas.</p>

<?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
<?php if (!$opciones['trabajadores']): ?>
  <div class="aviso aviso-aviso">No hay trabajadores en Listas. <?= puede('listas') ? '<a href="?p=listas&amp;tab=trabajador">Agrégalos aquí</a>.' : 'Pide a un administrador que los agregue.' ?></div>
<?php endif; ?>

<form method="post" action="<?= $accion ?>" class="tarjeta form-venta" id="form-venta" autocomplete="off">
  <?= campo_csrf() ?>
  <input type="hidden" name="id_cliente" id="venta-id-cliente" value="<?= e($v_form('id_cliente')) ?>">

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
    <label data-segun="telefono" hidden>Teléfono <span class="rojo">*</span>
      <input name="telefono" value="<?= e($v_form('telefono')) ?>" maxlength="20" inputmode="tel" placeholder="10 dígitos">
    </label>
    <label>A qué cuenta fue el pago
      <select name="cuenta_pago_id">
        <option value="">Sin especificar</option>
        <?php foreach ($opciones['cuentas_pago'] as $id => $n): ?>
          <option value="<?= (int)$id ?>" <?= $v_form('cuenta_pago_id') === (string)$id ? 'selected' : '' ?>><?= e($n) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>

  <section class="venta-productos">
    <h2>Productos de la venta</h2>
    <?php parcial('buscador_escaneo', ['id' => 'venta-buscar', 'nombre' => 'venta_buscar', 'sin_form' => true,
        'placeholder' => 'Escanea o busca por nombre, SKU o código']); ?>
    <div id="venta-resultados" class="cap-resultados" hidden></div>
    <div class="tabla-scroll">
    <table class="tabla tabla-responsiva" id="venta-partidas">
      <thead><tr><th>Producto</th><th class="num">Disponible</th><th class="num">Cantidad</th><th></th></tr></thead>
      <tbody></tbody>
    </table>
    </div>
    <p class="sutil" id="venta-vacia">Todavía no hay productos. Escanea o busca para agregarlos; escanear otra vez el mismo producto suma 1.</p>
    <script type="application/json" id="venta-productos-iniciales"><?= json_encode($productos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </section>

  <label class="campo-ancho">Nota <span class="sutil">(opcional)</span>
    <input name="nota" value="<?= e($v_form('nota')) ?>" maxlength="255">
  </label>

  <p class="aviso aviso-aviso sin-margen" id="venta-razon" hidden></p>
  <div class="botones">
    <button class="btn btn-primario" id="venta-registrar"><?= $editando ? 'Guardar cambios' : 'Registrar venta' ?></button>
    <a class="btn" href="<?= $editando ? '?p=venta&amp;id=' . (int)$venta['id'] : '?p=salidas' ?>">Cancelar</a>
  </div>
</form>

<div id="elegir" class="modal" hidden>
  <div class="modal-caja">
    <h2 id="elegir-titulo">Elige el producto</h2>
    <div id="elegir-lista"></div>
    <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
  </div>
</div>
<script src="assets/venta_form.js?v=1" defer></script>
