<?php
/** Ficha de un producto: datos, códigos, piezas de kit, ritmo de venta y kardex. */
$editar = puede('editar_producto');
$dis = $editar ? '' : 'disabled';
$desc = descripcion_producto($p);
$ubic = texto_ubicacion($p['piso'], $p['seccion']);
$min = (int)$p['stock_min'];
$pisos_form = array_values(array_unique(array_column($opciones['ubicaciones'], 'piso')));
$tiene_interno = (bool)array_filter($codigos, fn($c) => $c['tipo'] === 'interno');
$nombres_tipo_codigo = ['upc' => 'Código de barras', 'interno' => 'Interno', 'otro' => 'Otro'];
?>
<p><a href="?p=inventario">← Productos</a></p>

<div class="titulo-fila">
  <div>
    <h1><?= e($p['nombre']) ?><?= $p['activo'] ? '' : ' <span class="chip">Desactivado</span>' ?><?= $p['es_kit'] ? ' <span class="chip">Kit</span>' : '' ?></h1>
    <p class="sutil sin-margen"><?= e(implode(' · ', array_filter([$desc, $ubic !== '' ? 'Ubicación: ' . $ubic : '', $p['sku'] ? 'SKU ' . $p['sku'] : '']))) ?></p>
  </div>
  <div class="acciones">
    <?php if ($codigos || $p['sku']): ?><a class="btn" href="?p=etiquetas&amp;id=<?= (int)$p['id'] ?>" target="_blank">Imprimir etiqueta</a><?php endif; ?>
  </div>
</div>

<?php foreach ($alertas as $a): ?>
  <div class="aviso aviso-aviso"><strong><?= e($a['regla']) ?>:</strong> <?= e($a['mensaje']) ?></div>
<?php endforeach; ?>

<?php if (!$p['es_kit']): ?>
<div class="cifras cifras-chicas">
  <div class="cifra <?= $p['stock'] <= 0 ? 'cifra-rojo' : ($min > 0 && $p['stock'] <= $min ? 'cifra-aviso' : '') ?>"><span class="num"><?= (int)$p['stock'] ?></span><span>existencia</span></div>
  <div class="cifra"><span class="num"><?= $min > 0 ? $min : '—' ?></span><span><?= $min > 0 ? 'aviso de mínimo' : 'sin aviso de mínimo' ?></span></div>
</div>
<?php endif; ?>
<?php if (!empty($bolsas) && ($bolsas['apartado'] || $bolsas['transito'] || $bolsas['full'])): ?>
<section class="tarjeta">
  <h2>Dónde están las piezas</h2>
  <div class="bolsas">
    <div><span class="num"><?= (int)$bolsas['bodega'] ?></span><small>Bodega</small></div>
    <div><span class="num"><?= (int)$bolsas['apartado'] ?></span><small>Apartado</small></div>
    <div><span class="num"><?= (int)$bolsas['disponible'] ?></span><small>Disponible</small></div>
    <div><span class="num"><?= (int)$bolsas['transito'] ?></span><small>En tránsito a Full</small></div>
    <div><span class="num"><?= (int)$bolsas['full'] ?></span><small>En Full</small></div>
    <div><span class="num"><?= (int)$bolsas['total'] ?></span><small>Total de la empresa</small></div>
  </div>
  <?php if ($bolsas['por_cuenta']): ?>
    <ul class="leyenda leyenda-vertical">
      <?php foreach ($bolsas['por_cuenta'] as $c): ?>
        <li><?= e($c['alias']) ?>: <?= (int)$c['full'] ?> en Full<?= $c['no_disponible'] ? ' (+' . (int)$c['no_disponible'] . ' no disponibles)' : '' ?><?= $c['transito'] ? ' · ' . (int)$c['transito'] . ' en tránsito' : '' ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Datos del producto</h2>
    <form method="post" class="form-producto" id="form-producto" data-ignorar="<?= (int)$p['id'] ?>" autocomplete="off">
      <?= campo_csrf() ?>
      <input type="hidden" name="accion" value="guardar">
      <label class="campo-ancho">Nombre <span class="rojo">*</span>
        <input name="nombre" value="<?= e($p['nombre']) ?>" required maxlength="255" <?= $dis ?>>
      </label>
      <?php foreach (['marca' => 'Marca', 'submarca' => 'Submarca', 'color' => 'Color', 'tipo' => 'Tipo'] as $g => $txt): ?>
        <label><?= e($txt) ?>
          <select name="<?= $g ?>_id" data-catalogo="<?= $g ?>" <?= $dis ?>>
            <option value="">Sin <?= e(mb_strtolower($txt)) ?></option>
            <?php foreach ($opciones[$g] as $id => $t): ?>
              <option value="<?= (int)$id ?>" <?= (int)$p[$g . '_id'] === (int)$id ? 'selected' : '' ?><?= $g === 'submarca' ? ' data-marca="' . (int)($opciones['marca_de_submarca'][$id] ?? 0) . '"' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
            <?php if ($editar && puede('listas')): ?><option value="__nueva">+ Agregar nueva…</option><?php endif; ?>
          </select>
        </label>
      <?php endforeach; ?>
      <label class="campo-ancho">SKU <span class="sutil">(opcional)</span>
        <input name="sku" id="sku" class="mono" value="<?= e($p['sku']) ?>" maxlength="80" spellcheck="false" data-revisar-codigo <?= $dis ?>>
        <small class="ayuda">El mismo SKU que en la publicación de Mercado Libre, para que las ventas se liguen solas.</small>
        <small class="aviso-codigo" data-aviso-de="sku" hidden></small>
      </label>
      <?php parcial('campos_ubicacion', ['ubicaciones' => $opciones['ubicaciones'], 'pisos' => $pisos_form, 'piso_sel' => (string)$p['piso'], 'ubic_sel' => (int)$p['ubicacion_id'], 'deshabilitado' => !$editar]); ?>
      <label>Aviso de mínimo
        <input name="stock_min" type="number" min="0" inputmode="numeric" value="<?= $min > 0 ? $min : '' ?>" placeholder="Sin aviso" <?= $dis ?>>
        <small class="ayuda">Avisa cuando queden estas piezas o menos.</small>
      </label>
      <?php parcial('campos_compra', ['valores' => $p, 'dis' => $dis]); ?>
      <div class="campo-ancho opciones-alta">
        <label class="check"><input type="checkbox" name="es_kit" value="1" <?= $p['es_kit'] ? 'checked' : '' ?> <?= $dis ?>> Es un kit</label>
        <label class="check"><input type="checkbox" name="activo" value="1" <?= $p['activo'] ? 'checked' : '' ?> <?= $dis ?>> Activo <span class="sutil">(desactivado deja de salir en búsquedas y ventas, pero conserva su historial)</span></label>
      </div>
      <?php if ($editar): ?><div class="campo-ancho botones-form"><button class="btn btn-primario">Guardar cambios</button></div><?php endif; ?>
    </form>
    <p class="sutil">La existencia no se edita aquí: cambia solo con movimientos (entradas, salidas, devoluciones o correcciones), para que todo quede registrado.</p>
  </section>

  <section class="tarjeta">
    <h2>Códigos que se pueden escanear</h2>
    <?php if (!$codigos && !$p['sku']): ?>
      <?php parcial('vacio', ['titulo' => 'Sin código.', 'texto' => 'Agrega el código de barras o genera un código interno para imprimir su etiqueta.']); ?>
    <?php else: ?>
    <ul class="lista-codigos">
      <?php if ($p['sku']): ?>
        <li><span class="mono"><?= e($p['sku']) ?></span> <span class="chip chip-mini">SKU</span></li>
      <?php endif; ?>
      <?php foreach ($codigos as $c): ?>
        <li>
          <span class="mono"><?= e($c['codigo']) ?></span>
          <span class="chip chip-mini"><?= e($nombres_tipo_codigo[$c['tipo']] ?? $c['tipo']) ?></span>
          <?php if ($c['compartido']): ?><span class="chip chip-mini chip-aviso" title="Otro producto tiene el mismo código: al escanearlo la app pregunta cuál es">Compartido</span><?php endif; ?>
          <span class="acciones-codigo">
            <a href="?p=etiquetas&amp;id=<?= (int)$p['id'] ?>&amp;codigo=<?= urlencode($c['codigo']) ?>" target="_blank">Etiqueta</a>
            <?php if ($editar): ?>
            <form method="post" class="en-linea" onsubmit="return confirm('¿Quitar el código <?= e($c['codigo']) ?>?')">
              <?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_codigo"><input type="hidden" name="codigo_id" value="<?= (int)$c['id'] ?>">
              <button class="link-rojo">Quitar</button>
            </form>
            <?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($editar): ?>
      <form method="post" class="form-codigo" id="form-codigo" data-ignorar="<?= (int)$p['id'] ?>">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_codigo">
        <div class="buscador-escaneo">
          <input name="codigo" id="nuevo-codigo" placeholder="Escanea o escribe otro código" class="mono" required autocapitalize="none" spellcheck="false" data-revisar-codigo>
          <button type="button" class="btn btn-camara" id="nuevo-codigo-camara" aria-label="Escanear con la cámara">📷</button>
        </div>
        <small class="aviso-codigo" data-aviso-de="nuevo-codigo" hidden></small>
        <div class="fila-form">
          <select name="tipo" aria-label="Tipo de código"><option value="upc">Código de barras</option><option value="otro">Otro código</option></select>
          <?php if ($es_admin): ?>
            <label class="check" title="Solo si otro producto es una variante del mismo artículo"><input type="checkbox" name="compartir" value="1"> Permitir si otra variante ya lo tiene</label>
          <?php endif; ?>
          <button class="btn">Agregar código</button>
        </div>
      </form>
      <?php if (!$tiene_interno): ?>
        <form method="post" class="fila-form">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="codigo_interno">
          <button class="btn">Generar código interno</button>
          <span class="sutil">Para productos sin código de fábrica: crea un código XC para imprimir en etiqueta.</span>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<?php if ($p['es_kit']): ?>
<section class="tarjeta">
  <h2>Piezas del kit</h2>
  <p class="sutil">Al sacar este kit se descuenta cada pieza. El kit no tiene existencia propia.</p>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Pieza</th><th class="num">Por kit</th><th class="num">Existencia de la pieza</th><th></th></tr></thead>
    <tbody>
    <?php if (!$piezas): ?><tr class="fila-vacia"><td colspan="4"><?php parcial('vacio', ['titulo' => 'Sin piezas.', 'texto' => 'Agrega las piezas que forman el kit.']); ?></td></tr><?php endif; ?>
    <?php foreach ($piezas as $k): ?>
      <tr>
        <td data-etiqueta="Pieza" class="celda-principal"><a href="?p=producto&amp;id=<?= (int)$k['pieza_id'] ?>"><?= e($k['nombre']) ?></a><?php if ($k['marca'] || $k['sku']): ?><div class="mov-sub"><?= e(implode(' · ', array_filter([$k['marca'], $k['sku'] ? 'SKU ' . $k['sku'] : null]))) ?></div><?php endif; ?></td>
        <td data-etiqueta="Por kit" class="num"><?= (int)$k['cantidad'] ?></td>
        <td data-etiqueta="Existencia" class="num"><?= (int)$k['stock'] ?></td>
        <td class="der celda-accion"><?php if ($editar): ?>
          <form method="post" class="en-linea" onsubmit="return confirm('¿Quitar esta pieza del kit?')"><?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_pieza"><input type="hidden" name="pieza_id" value="<?= (int)$k['pieza_id'] ?>"><button class="link-rojo">Quitar</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($editar): ?>
    <form method="post" class="fila-form">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_pieza">
      <input name="pieza" placeholder="Código o SKU de la pieza" class="mono" required>
      <label class="check">Cantidad <input name="cantidad" type="number" min="1" value="1" inputmode="numeric" class="campo-corto"></label>
      <button class="btn">Agregar pieza</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($en_kits): ?>
  <p class="sutil">Es pieza de: <?php foreach ($en_kits as $i => $k): ?><?= $i ? ', ' : '' ?><a href="?p=producto&amp;id=<?= (int)$k['kit_id'] ?>"><?= e($k['nombre']) ?></a><?php endforeach; ?></p>
<?php endif; ?>

<?php if ($ritmo): ?>
<section class="tarjeta">
  <h2>Ritmo de venta</h2>
  <div class="cifras cifras-chicas">
    <div class="cifra"><span class="num"><?= $ritmo['venta_7'] ?></span><span>vendidas en 7 días</span></div>
    <div class="cifra"><span class="num"><?= number_format($ritmo['prom_diario'], 2) ?></span><span>promedio al día (<?= $ritmo['dias_hist'] ?> días)</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['dias_alcanza'] === null ? '—' : (int)floor($ritmo['dias_alcanza']) ?></span><span>días que alcanza la existencia</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['sugerido'] ?></span><span>mínimo sugerido</span></div>
  </div>
</section>
<?php endif; ?>

<section class="tarjeta" id="kardex">
  <h2>Movimientos de este producto</h2>
  <?php parcial('tabla_movimientos', ['movimientos' => $movs, 'sin_producto' => true, 'vacio_texto' => 'Este producto todavía no tiene movimientos.']); ?>
  <?php parcial('paginacion', ['pg' => $pg_movs]); ?>
</section>

<?php if ($editar): ?><script src="assets/producto.js?v=2" defer></script><?php endif; ?>
