<?php $editar = puede('editar_producto'); ?>
<p><a href="?p=inventario">← Inventario</a></p>

<?php if (!$p): ?>
  <h1>Nuevo producto</h1>
  <?php if (!$editar): ?><div class="aviso aviso-error">Tu rol no puede crear productos.</div><?php return; endif; ?>
  <form method="post" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <input type="hidden" name="accion" value="guardar">
    <label>Marca <input name="marca" required></label>
    <label>Modelo <input name="modelo" required></label>
    <label>SKU <input name="sku" required class="mono"></label>
    <label>UPC (si tiene) <input name="upc" class="mono" value="<?= e($nuevo_codigo) ?>" inputmode="numeric"></label>
    <label>Stock inicial <input name="stock_inicial" type="number" min="0" value="0"></label>
    <label>Stock mínimo <input name="stock_min" type="number" min="0" value="0"></label>
    <label class="check"><input type="checkbox" name="es_kit"> Es un kit (se vende junto, se descuenta cada pieza)</label>
    <div><button class="btn btn-primario">Crear producto</button></div>
  </form>
  <?php return; ?>
<?php endif; ?>

<div class="titulo-fila">
  <h1><?= e($p['marca'] . ' ' . $p['modelo']) ?><?= $p['activo'] ? '' : ' <span class="chip">Inactivo</span>' ?></h1>
  <div class="acciones">
    <a class="btn" href="?p=etiquetas&id=<?= (int)$p['id'] ?>" target="_blank">Imprimir etiqueta</a>
  </div>
</div>

<?php foreach ($alertas as $a): ?>
  <div class="aviso aviso-aviso"><strong><?= e($a['regla']) ?>:</strong> <?= e($a['mensaje']) ?></div>
<?php endforeach; ?>

<div class="dos-col">
  <section class="tarjeta">
    <?php if (!$p['es_kit']): ?>
      <div class="cifras cifras-chicas">
        <div class="cifra <?= $p['stock'] <= 0 ? 'cifra-rojo' : ($p['stock_min'] > 0 && $p['stock'] <= $p['stock_min'] ? 'cifra-aviso' : '') ?>"><span class="num"><?= (int)$p['stock'] ?></span><span>en stock</span></div>
        <div class="cifra"><span class="num"><?= (int)$p['stock_min'] ?></span><span>stock mínimo</span></div>
      </div>
    <?php endif; ?>
    <form method="post" class="form-grid">
      <?= campo_csrf() ?>
      <input type="hidden" name="accion" value="guardar">
      <label>Marca <input name="marca" value="<?= e($p['marca']) ?>" <?= $editar ? '' : 'disabled' ?>></label>
      <label>Modelo <input name="modelo" value="<?= e($p['modelo']) ?>" <?= $editar ? '' : 'disabled' ?>></label>
      <label>SKU <input name="sku" value="<?= e($p['sku']) ?>" class="mono" <?= $editar ? '' : 'disabled' ?>></label>
      <label>Stock mínimo <input name="stock_min" type="number" min="0" value="<?= (int)$p['stock_min'] ?>" <?= $editar ? '' : 'disabled' ?>></label>
      <label class="check"><input type="checkbox" name="es_kit" <?= $p['es_kit'] ? 'checked' : '' ?> <?= $editar ? '' : 'disabled' ?>> Es un kit</label>
      <label class="check"><input type="checkbox" name="activo" <?= $p['activo'] ? 'checked' : '' ?> <?= $editar ? '' : 'disabled' ?>> Activo</label>
      <?php if ($editar): ?><div><button class="btn btn-primario">Guardar</button></div><?php endif; ?>
    </form>
    <p class="sutil">El stock no se edita aquí: cambia solo con entradas, salidas, devoluciones o ajustes desde Escanear, para que todo quede registrado.</p>
  </section>

  <section class="tarjeta">
    <h2>Códigos que se pueden escanear</h2>
    <table class="tabla">
      <tr><td class="mono"><?= e($p['sku']) ?></td><td><span class="chip chip-mini">SKU</span></td><td></td></tr>
      <?php foreach ($codigos as $c): ?>
        <tr>
          <td class="mono"><?= e($c['codigo']) ?></td>
          <td><span class="chip chip-mini"><?= e(strtoupper($c['tipo'])) ?></span></td>
          <td class="der">
            <a href="?p=etiquetas&id=<?= (int)$p['id'] ?>&codigo=<?= urlencode($c['codigo']) ?>" target="_blank">Etiqueta</a>
            <?php if ($editar): ?>
            <form method="post" class="en-linea" onsubmit="return confirm('¿Quitar este código?')">
              <?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_codigo"><input type="hidden" name="codigo_id" value="<?= (int)$c['id'] ?>">
              <button class="link-rojo">Quitar</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php if ($editar): ?>
      <form method="post" class="fila-form">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_codigo">
        <input name="codigo" placeholder="Escanea o escribe un código" class="mono" required>
        <select name="tipo"><option value="upc">UPC</option><option value="otro">Otro</option></select>
        <button class="btn">Agregar</button>
      </form>
      <?php if (!array_filter($codigos, fn($c) => $c['tipo'] === 'interno')): ?>
        <form method="post">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="codigo_interno">
          <button class="btn">Generar código interno</button>
          <span class="sutil">Para complementos sin UPC: crea un código XC y lo imprimes en etiqueta.</span>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<?php if ($p['es_kit']): ?>
<section class="tarjeta">
  <h2>Piezas del kit</h2>
  <p class="sutil">Al escanear este kit en Salida, se descuenta cada pieza. El kit no tiene stock propio.</p>
  <table class="tabla">
    <tr><th>SKU</th><th>Pieza</th><th class="num">Cantidad por kit</th><th class="num">Stock de la pieza</th><th></th></tr>
    <?php foreach ($piezas as $k): ?>
      <tr>
        <td class="mono"><a href="?p=producto&id=<?= (int)$k['pieza_id'] ?>"><?= e($k['sku']) ?></a></td>
        <td><?= e($k['marca'] . ' ' . $k['modelo']) ?></td>
        <td class="num"><?= (int)$k['cantidad'] ?></td>
        <td class="num"><?= (int)$k['stock'] ?></td>
        <td class="der"><?php if ($editar): ?>
          <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_pieza"><input type="hidden" name="pieza_id" value="<?= (int)$k['pieza_id'] ?>"><button class="link-rojo">Quitar</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <?php if ($editar): ?>
    <form method="post" class="fila-form">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_pieza">
      <input name="pieza" placeholder="SKU o UPC de la pieza" class="mono" required>
      <input name="cantidad" type="number" min="1" value="1" style="width:6em">
      <button class="btn">Agregar pieza</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($en_kits): ?>
  <p class="sutil">Es pieza de: <?php foreach ($en_kits as $k): ?><a href="?p=producto&id=<?= (int)$k['kit_id'] ?>"><?= e($k['sku']) ?></a> <?php endforeach; ?></p>
<?php endif; ?>

<?php if ($ritmo): ?>
<section class="tarjeta">
  <h2>Ritmo de venta</h2>
  <div class="cifras cifras-chicas">
    <div class="cifra"><span class="num"><?= $ritmo['venta_7'] ?></span><span>vendidas en 7 días</span></div>
    <div class="cifra"><span class="num"><?= number_format($ritmo['prom_diario'], 2) ?></span><span>promedio al día (<?= $ritmo['dias_hist'] ?> días)</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['dias_alcanza'] === null ? '—' : (int)floor($ritmo['dias_alcanza']) ?></span><span>días que alcanza el stock</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['sugerido'] ?></span><span>stock mínimo sugerido</span></div>
  </div>
</section>
<?php endif; ?>

<section class="tarjeta">
  <h2>Últimos movimientos</h2>
  <div class="tabla-scroll">
  <table class="tabla">
    <tr><th>Fecha</th><th>Tipo</th><th class="num">Cantidad</th><th class="num">Stock</th><th>Referencia</th><th>Nota</th><th>Quién</th></tr>
    <?php if (!$movs): ?><tr><td colspan="7" class="sutil">Sin movimientos.</td></tr><?php endif; ?>
    <?php foreach ($movs as $m): ?>
      <tr>
        <td><?= e(fecha_corta($m['creado'])) ?></td>
        <td><?= e(TIPOS_MOVIMIENTO[$m['tipo']]) ?></td>
        <td class="num <?= $m['cantidad'] < 0 ? 'rojo' : 'verde' ?>"><?= $m['cantidad'] > 0 ? '+' : '' ?><?= (int)$m['cantidad'] ?></td>
        <td class="num"><?= (int)$m['stock_antes'] ?> → <?= (int)$m['stock_despues'] ?></td>
        <td class="mono"><?= e($m['referencia']) ?></td>
        <td><?= e($m['nota']) ?></td>
        <td><?= e($m['usuario']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
</section>
