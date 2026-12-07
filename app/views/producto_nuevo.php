<?php
/** Alta de producto (5.2). $form trae lo que se escribió si hubo error. */
$v = fn(string $k): string => is_scalar($form[$k] ?? null) ? (string)$form[$k] : '';
$puede_listas = puede('listas');
$otros = array_values(array_filter((array)($form['otros'] ?? []), fn($x) => is_scalar($x) && trim((string)$x) !== ''));
$ubic_sel = (int)($form['ubicacion_id'] ?? 0);
$piso_sel = '';
foreach ($opciones['ubicaciones'] as $u) if ((int)$u['id'] === $ubic_sel) $piso_sel = $u['piso'];
$pisos_form = array_values(array_unique(array_column($opciones['ubicaciones'], 'piso')));
?>
<p><a href="?p=inventario">← Productos</a></p>
<h1>Nuevo producto</h1>

<?php if (!puede('editar_producto')): ?>
  <div class="aviso aviso-error">Tu rol no puede dar de alta productos. Pide ayuda a Compras o a un administrador.</div>
  <?php return; ?>
<?php endif; ?>

<?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>

<form method="post" action="?p=producto" class="tarjeta form-producto" id="form-producto" data-ignorar="0" autocomplete="off">
  <?= campo_csrf() ?>
  <?php if ($volver): ?><input type="hidden" name="volver" value="<?= e($volver) ?>"><?php endif; ?>
  <?php if (!empty($publicacion)): ?><input type="hidden" name="publicacion" value="<?= (int)$publicacion ?>"><p class="aviso aviso-aviso">Al guardar, este producto queda ligado a la publicación. Revisa el nombre: viene del título de la publicación.</p><?php endif; ?>

  <label class="campo-ancho">Nombre <span class="rojo">*</span>
    <input name="nombre" value="<?= e($v('nombre')) ?>" required maxlength="255" placeholder="Ej. Audífonos inalámbricos" autofocus>
  </label>

  <?php foreach (['marca' => 'Marca', 'submarca' => 'Submarca', 'color' => 'Color', 'tipo' => 'Tipo'] as $g => $txt): ?>
    <label><?= e($txt) ?> <span class="sutil">(opcional)</span>
      <select name="<?= $g ?>_id" data-catalogo="<?= $g ?>">
        <option value="">Sin <?= e(mb_strtolower($txt)) ?></option>
        <?php foreach ($opciones[$g] as $id => $t): ?>
          <option value="<?= (int)$id ?>" <?= $v($g . '_id') === (string)$id ? 'selected' : '' ?><?= $g === 'submarca' ? ' data-marca="' . (int)($opciones['marca_de_submarca'][$id] ?? 0) . '"' : '' ?>><?= e($t) ?></option>
        <?php endforeach; ?>
        <?php if ($puede_listas): ?><option value="__nueva">+ Agregar nueva…</option><?php endif; ?>
      </select>
    </label>
  <?php endforeach; ?>

  <div class="campo-ancho">
    <label for="upc">Código de barras <span class="sutil">(opcional)</span></label>
    <div class="buscador-escaneo">
      <input id="upc" name="upc" class="mono" value="<?= e($v('upc') !== '' ? $v('upc') : ($form['nuevo_codigo'] ?? '')) ?>"
             inputmode="text" autocapitalize="none" spellcheck="false" enterkeyhint="next" data-revisar-codigo>
      <button type="button" class="btn btn-camara" id="upc-camara" aria-label="Escanear con la cámara" title="Escanear con la cámara">📷</button>
    </div>
    <small class="ayuda">El que trae de fábrica. Escanéalo con el lector o déjalo vacío si el producto no tiene.</small>
    <small class="aviso-codigo" data-aviso-de="upc" hidden></small>
  </div>

  <div class="campo-ancho">
    <label for="otro-codigo">Otros códigos del mismo producto <span class="sutil">(opcional)</span></label>
    <div class="buscador-escaneo">
      <input id="otro-codigo" class="mono" placeholder="Escanea o escribe y presiona Enter" autocapitalize="none" spellcheck="false" enterkeyhint="done">
      <button type="button" class="btn btn-camara" id="otro-camara" aria-label="Escanear con la cámara" title="Escanear con la cámara">📷</button>
    </div>
    <div class="chips chips-codigos" id="chips-otros">
      <?php foreach ($otros as $o): ?>
        <span class="chip chip-codigo"><span class="mono"><?= e($o) ?></span><input type="hidden" name="otros[]" value="<?= e($o) ?>"><button type="button" class="chip-quitar" aria-label="Quitar <?= e($o) ?>">×</button></span>
      <?php endforeach; ?>
    </div>
    <small class="ayuda">Para cuando el mismo producto llega con distintos códigos (otra presentación u otro lote). Cualquiera sirve al escanear.</small>
    <small class="aviso-codigo" data-aviso-de="otro-codigo" hidden></small>
  </div>

  <label class="campo-ancho">SKU <span class="sutil">(opcional)</span>
    <input name="sku" id="sku" class="mono" value="<?= e($v('sku')) ?>" maxlength="80" autocapitalize="characters" spellcheck="false" data-revisar-codigo>
    <small class="ayuda">Conviene usar el mismo SKU que en la publicación de Mercado Libre: así cada venta se liga sola con el producto. No se puede repetir.</small>
    <small class="aviso-codigo" data-aviso-de="sku" hidden></small>
  </label>

  <?php parcial('campos_ubicacion', ['ubicaciones' => $opciones['ubicaciones'], 'pisos' => $pisos_form, 'piso_sel' => $piso_sel, 'ubic_sel' => $ubic_sel]); ?>

  <label>Aviso de mínimo <span class="sutil">(opcional)</span>
    <input name="stock_min" type="number" min="0" inputmode="numeric" value="<?= e($v('stock_min')) ?>" placeholder="Sin aviso">
    <small class="ayuda">Avisa cuando queden estas piezas o menos.</small>
  </label>

  <?php parcial('campos_compra', ['valores' => ['costo' => $v('costo'), 'precio' => $v('precio'), 'colchon_global' => $v('colchon_global')]]); ?>

  <div class="campo-ancho opciones-alta">
    <label class="check"><input type="checkbox" name="es_kit" value="1" <?= $v('es_kit') ? 'checked' : '' ?>> Es un kit (se vende junto y se descuenta cada pieza; sus piezas se agregan después)</label>
    <label class="check" id="lbl-interno"><input type="checkbox" name="interno" value="1" <?= ($form === [] || isset($form['nuevo_codigo']) || $v('interno')) ? 'checked' : '' ?>> Si no tiene código ni SKU, generar un código interno para imprimir su etiqueta</label>
    <?php if ($es_admin): ?>
      <label class="check aviso-compartir" id="lbl-compartir" <?= $error ? '' : 'hidden' ?>>
        <input type="checkbox" name="compartir" value="1" <?= $v('compartir') ? 'checked' : '' ?>>
        Es un código compartido entre variantes (solo administrador). Al escanearlo, la app preguntará cuál variante es.
      </label>
    <?php endif; ?>
  </div>

  <p class="sutil campo-ancho">El producto nace con existencia 0. Las piezas entran con una Entrada, para que quede registro.</p>

  <div class="campo-ancho botones-form">
    <button class="btn btn-primario">Dar de alta</button>
    <a class="btn" href="?p=<?= e($volver ?: 'inventario') ?>">Cancelar</a>
  </div>
</form>
<script src="assets/producto.js?v=2" defer></script>
