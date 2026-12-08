<?php $editar = puede('editar_producto'); ?>
<a class="volver" href="?p=inventario"><?= icono('atras') ?> Inventario</a>

<?php if (!$p):
    $v = $viejo ?? [];
    $val = fn($k, $d = '') => e($v[$k] ?? $d); ?>
  <div class="encabezado"><div><h1>Nuevo producto</h1><p class="bajada">El stock inicial queda registrado como una entrada.</p></div></div>
  <?php if (!$editar): ?><div class="aviso aviso-error"><?= icono('aviso') ?><span>Tu rol no puede crear productos. Pide a Compras o a un administrador que lo dé de alta.</span></div><?php return; endif; ?>
  <form method="post" class="tarjeta form-grid" style="max-width:760px">
    <?= campo_csrf() ?>
    <input type="hidden" name="accion" value="guardar">
    <div class="form-grid form-2">
      <label>Marca <input name="marca" required value="<?= $val('marca') ?>"></label>
      <label>Modelo <input name="modelo" required value="<?= $val('modelo') ?>"></label>
      <label>SKU <input name="sku" required class="mono" value="<?= $val('sku') ?>" autocapitalize="characters" spellcheck="false"></label>
      <label>Código de barras (UPC), si tiene <input name="upc" class="mono" value="<?= e($v['upc'] ?? $nuevo_codigo) ?>" inputmode="numeric" spellcheck="false"></label>
      <label>Stock inicial <input name="stock_inicial" type="number" min="0" max="9999" value="<?= $val('stock_inicial', '0') ?>"></label>
      <label>Stock mínimo <input name="stock_min" type="number" min="0" value="<?= $val('stock_min', '0') ?>"></label>
    </div>
    <label class="check"><input type="checkbox" name="es_kit" id="es-kit-nuevo" <?= isset($v['es_kit']) ? 'checked' : '' ?>> Es un kit: se vende junto y al sacarlo se descuenta cada pieza</label>
    <p class="ayuda" id="kit-ayuda" hidden>Un kit no tiene stock propio: el stock inicial no aplica. Después de crearlo agrega sus piezas.</p>
    <script>
    (function () {
      var k = document.getElementById('es-kit-nuevo'), s = document.querySelector('[name=stock_inicial]');
      function act() { s.disabled = k.checked; if (k.checked) s.value = 0; document.getElementById('kit-ayuda').hidden = !k.checked; }
      k.addEventListener('change', act); act();
    })();
    </script>
    <div><button class="btn btn-primario btn-grande"><?= icono('ok') ?> Crear producto</button></div>
  </form>
  <?php return; ?>
<?php endif; ?>
<?php
$st = (int)$p['stock'];
$tono = $st <= 0 ? 'rojo' : ((int)$p['stock_min'] > 0 && $st <= (int)$p['stock_min'] ? 'ambar' : '');
?>
<div class="prod-cab">
  <div>
    <p class="marca-prod"><?= e($p['marca']) ?><?= $p['es_kit'] ? ' · Kit' : '' ?></p>
    <h1><?= e($p['modelo']) ?></h1>
    <div class="sku"><span class="chip chip-mini mono">SKU <?= e($p['sku']) ?></span><?= $p['activo'] ? '' : '<span class="chip chip-mini chip-rojo">Dado de baja</span>' ?></div>
  </div>
  <div class="acciones">
    <a class="btn" href="?p=etiquetas&id=<?= (int)$p['id'] ?>" target="_blank" rel="noopener"><?= icono('imprimir') ?> Etiqueta</a>
    <a class="btn btn-oscuro" href="?p=escanear"><?= icono('escanear') ?> Escanear</a>
  </div>
</div>

<?php if (!$p['activo']): ?>
  <div class="aviso aviso-error"><?= icono('aviso') ?><span style="flex:1">Este producto está <strong>dado de baja</strong>: no aparece en el inventario ni se puede escanear.</span>
    <?php if ($editar): ?><form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="reactivar"><button class="btn btn-chico">Reactivar</button></form><?php endif; ?>
  </div>
<?php endif; ?>
<?php foreach ($alertas as $a): ?>
  <div class="aviso aviso-aviso"><?= icono('aviso') ?><span><strong><?= e($a['regla']) ?>:</strong> <?= e($a['mensaje']) ?></span></div>
<?php endforeach; ?>

<div class="col-ancha">
  <section class="tarjeta">
    <?php if (!$p['es_kit']): ?>
      <div class="tarjeta-cab" style="align-items:flex-end">
        <div class="stock-hero <?= $tono ?>"><b><?= number_format($st) ?></b><span class="sutil">en stock</span></div>
        <span class="sutil">Mínimo: <strong><?= (int)$p['stock_min'] ?></strong></span>
      </div>
      <p class="ayuda" style="margin-bottom:1.2rem">El stock cambia solo con entradas, salidas, devoluciones o conteos desde Escanear, para que todo quede registrado.</p>
    <?php endif; ?>
    <form method="post" class="form-grid">
      <?= campo_csrf() ?>
      <input type="hidden" name="accion" value="guardar">
      <div class="form-grid form-2">
        <label>Marca <input name="marca" value="<?= e($p['marca']) ?>" <?= $editar ? '' : 'disabled' ?>></label>
        <label>Modelo <input name="modelo" value="<?= e($p['modelo']) ?>" <?= $editar ? '' : 'disabled' ?>></label>
        <label>SKU <input name="sku" value="<?= e($p['sku']) ?>" class="mono" <?= $editar ? '' : 'disabled' ?>></label>
        <label>Stock mínimo <input name="stock_min" type="number" min="0" value="<?= (int)$p['stock_min'] ?>" <?= $editar ? '' : 'disabled' ?>></label>
      </div>
      <label class="check"><input type="checkbox" name="es_kit" <?= $p['es_kit'] ? 'checked' : '' ?> <?= $editar ? '' : 'disabled' ?>> Es un kit</label>
      <?php if ($editar): ?><div><button class="btn btn-primario">Guardar cambios</button></div><?php endif; ?>
    </form>
  </section>

  <section class="tarjeta">
    <h2>Códigos que se pueden escanear</h2>
    <ul class="codigos">
      <li><span class="mono"><?= e($p['sku']) ?></span><span class="chip chip-mini">SKU</span></li>
      <?php foreach ($codigos as $c): ?>
        <li>
          <span class="mono"><?= e($c['codigo']) ?></span>
          <span class="chip chip-mini"><?= e(['upc' => 'UPC', 'interno' => 'Interno', 'otro' => 'Otro'][$c['tipo']] ?? strtoupper($c['tipo'])) ?></span>
          <span class="acc">
            <a href="?p=etiquetas&id=<?= (int)$p['id'] ?>&codigo=<?= urlencode($c['codigo']) ?>" target="_blank" rel="noopener">Etiqueta</a>
            <?php if ($editar): ?>
            <form method="post" class="en-linea" data-confirmar="¿Quitar el código <?= e($c['codigo']) ?>?" data-detalle="Ya no se podrá escanear para este producto." data-si="Quitar">
              <?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_codigo"><input type="hidden" name="codigo_id" value="<?= (int)$c['id'] ?>">
              <button class="link-rojo">Quitar</button>
            </form>
            <?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($editar): ?>
      <form method="post" class="fila-form">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_codigo">
        <input name="codigo" placeholder="Escanea o escribe un código" class="mono" required aria-label="Código nuevo">
        <select name="tipo" aria-label="Tipo de código"><option value="upc">UPC</option><option value="otro">Otro</option></select>
        <button class="btn">Agregar</button>
      </form>
      <?php if (!array_filter($codigos, fn($c) => $c['tipo'] === 'interno')): ?>
        <form method="post">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="codigo_interno">
          <button class="btn"><?= icono('codigo') ?> Generar código interno</button>
          <p class="ayuda" style="margin-top:.5rem">Para productos sin código de barras: crea un código XC que imprimes en etiqueta.</p>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<?php if ($p['es_kit']): ?>
<section class="tarjeta" style="margin-top:1rem">
  <div class="tarjeta-cab"><h2>Piezas del kit</h2></div>
  <p class="ayuda" style="margin-bottom:1rem">Al sacar este kit en Salida se descuenta cada pieza. El kit no tiene stock propio.</p>
  <div class="tabla-scroll">
  <table class="tabla">
    <thead><tr><th>Pieza</th><th>SKU</th><th class="num">Por kit</th><th class="num">Stock</th><th></th></tr></thead>
    <tbody>
    <?php if (!$piezas): ?><tr><td colspan="5" class="vacio">Agrega las piezas que forman este kit.</td></tr><?php endif; ?>
    <?php foreach ($piezas as $k): ?>
      <tr>
        <td><a href="?p=producto&id=<?= (int)$k['pieza_id'] ?>"><?= e($k['marca'] . ' ' . $k['modelo']) ?></a></td>
        <td class="mono"><?= e($k['sku']) ?></td>
        <td class="num"><?= (int)$k['cantidad'] ?></td>
        <td class="num"><?= (int)$k['stock'] ?></td>
        <td class="der"><?php if ($editar): ?>
          <form method="post" class="en-linea" data-confirmar="¿Quitar <?= e($k['sku']) ?> del kit?" data-si="Quitar"><?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_pieza"><input type="hidden" name="pieza_id" value="<?= (int)$k['pieza_id'] ?>"><button class="link-rojo">Quitar</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($editar): ?>
    <form method="post" class="fila-form">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar_pieza">
      <input name="pieza" placeholder="SKU o código de la pieza" class="mono" required aria-label="Pieza">
      <input name="cantidad" type="number" min="1" value="1" style="max-width:6em;flex:none" aria-label="Cantidad por kit">
      <button class="btn">Agregar pieza</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($en_kits): ?>
  <p class="sutil" style="margin-top:1rem">Es pieza de: <?php foreach ($en_kits as $k): ?><a href="?p=producto&id=<?= (int)$k['kit_id'] ?>"><?= e($k['sku']) ?></a> <?php endforeach; ?></p>
<?php endif; ?>

<?php if ($ritmo): ?>
<section class="tarjeta" style="margin-top:1rem">
  <h2>Ritmo de venta</h2>
  <div class="cifras cifras-chicas">
    <div class="cifra"><span class="num"><?= $ritmo['venta_7'] ?></span><span>vendidas en 7 días</span></div>
    <div class="cifra"><span class="num"><?= number_format($ritmo['prom_diario'], 1) ?></span><span>al día en promedio</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['dias_alcanza'] === null ? '—' : (int)floor($ritmo['dias_alcanza']) ?></span><span>días que alcanza el stock</span></div>
    <div class="cifra"><span class="num"><?= $ritmo['sugerido'] ?></span><span>stock mínimo sugerido</span></div>
  </div>
</section>
<?php endif; ?>

<section class="tarjeta">
  <h2>Últimos movimientos</h2>
  <div class="tabla-scroll">
  <table class="tabla">
    <thead><tr><th>Fecha</th><th>Tipo</th><th class="num">Cantidad</th><th class="num">Stock</th><th>Referencia</th><th>Nota</th><th>Quién</th></tr></thead>
    <tbody>
    <?php if (!$movs): ?><tr><td colspan="7" class="vacio">Sin movimientos todavía.</td></tr><?php endif; ?>
    <?php foreach ($movs as $m): ?>
      <tr class="<?= $m['revierte_id'] ? 'tachado' : '' ?>">
        <td class="fecha"><?= e(fecha_corta($m['creado'])) ?></td>
        <td><?= e(TIPOS_MOVIMIENTO[$m['tipo']]) ?></td>
        <td class="num <?= $m['cantidad'] < 0 ? 'cant-neg' : 'cant-pos' ?>"><?= $m['cantidad'] > 0 ? '+' : '' ?><?= (int)$m['cantidad'] ?></td>
        <td class="num sutil"><?= (int)$m['stock_antes'] ?> → <strong style="color:var(--tinta)"><?= (int)$m['stock_despues'] ?></strong></td>
        <td class="mono"><?= e($m['referencia']) ?></td>
        <td class="sutil"><?= e($m['nota']) ?></td>
        <td><?= e($m['usuario']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<?php if ($editar && $p['activo']): ?>
<section class="tarjeta zona-baja">
  <div>
    <h2>Dar de baja del catálogo</h2>
    <p class="ayuda">Deja de aparecer en el inventario y ya no se puede escanear. Su historial se conserva y puedes reactivarlo cuando quieras.</p>
  </div>
  <form method="post" data-confirmar="¿Dar de baja «<?= e($p['modelo']) ?>»?" data-detalle="No se borra nada: deja de aparecer y de poder escanearse. Lo puedes reactivar desde el filtro «Dados de baja»." data-si="Dar de baja">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="baja">
    <button class="btn btn-peligro">Dar de baja</button>
  </form>
</section>
<?php endif; ?>
