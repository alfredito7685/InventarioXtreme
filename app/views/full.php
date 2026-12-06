<?php
/** Envíos a Full: lista de envíos, cobertura en Full y retorno de Full. */
$dias_txt = fn($d) => $d === null ? 'sin ventas' : ($d < 1 ? 'menos de 1 día' : (int)floor($d) . ' días');
?>
<h1>Envíos a Full</h1>
<p class="sutil">Mercancía que mandamos a los centros de Mercado Libre. Bodega, en tránsito y en Full se llevan por separado:
  al confirmar la salida las piezas salen de bodega y quedan en tránsito hasta que ML las recibe.</p>

<nav class="pestanas" aria-label="Envíos a Full">
  <?php foreach (PESTANAS_FULL as $k => $t): if ($k === 'retorno' && !puede('full_preparar')) continue; ?>
    <a href="?p=full&amp;tab=<?= $k ?>" class="pestana <?= $tab === $k ? 'activa' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'envios'): ?>

  <?php if (puede('full_planear')): ?>
  <section class="tarjeta">
    <h2>Nuevo envío</h2>
    <?php if (!$cuentas): ?>
      <p class="sutil">Ninguna cuenta tiene publicaciones Full ligadas. Importa las publicaciones en Integraciones y liga las de Full.</p>
    <?php else: ?>
    <form method="post" class="fila-form">
      <?= campo_csrf() ?>
      <label class="campo-crece">Cuenta de Mercado Libre
        <select name="cuenta_ml_id" required>
          <option value="">Elige la cuenta…</option>
          <?php foreach ($cuentas as $id => $alias): ?><option value="<?= (int)$id ?>"><?= e($alias) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button class="btn btn-primario" name="sugerido" value="1">Armar sugerido</button>
      <button class="btn">Envío vacío</button>
    </form>
    <p class="sutil">"Armar sugerido" propone lo que le falta a cada publicación Full con alerta para cubrir los días objetivo, sin pasar de lo disponible en bodega.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <div class="barra-herramientas"><h2 class="sin-margen">Envíos</h2><?php parcial('filtros', ['filtros' => $filtros]); ?></div>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Envío</th><th>Cuenta</th><th>Estado</th><th class="num">Piezas</th><th>Envío ML</th><th>Creado</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Sin envíos a Full.', 'texto' => 'Crea uno arriba eligiendo la cuenta.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $x): $id = (int)$x['id']; ?>
      <tr data-href="?p=full&amp;id=<?= $id ?>" class="<?= $x['estado'] === 'cancelado' ? 'fila-inactiva' : ($x['estado'] === 'con_diferencias' && !$x['cerrado'] ? 'fila-alerta' : '') ?>">
        <td class="celda-principal"><a href="?p=full&amp;id=<?= $id ?>" class="mono fuerte"><?= e($x['folio']) ?></a></td>
        <td data-etiqueta="Cuenta"><?= e($x['cuenta']) ?></td>
        <td data-etiqueta="Estado"><span class="chip chip-mini chip-full-<?= e($x['estado']) ?>"><?= e(ESTADOS_ENVIO_FULL[$x['estado']]) ?></span><?= $x['cerrado'] && $x['estado'] === 'con_diferencias' ? ' <span class="mov-sub">cerrado</span>' : '' ?></td>
        <td data-etiqueta="Piezas" class="num"><?php if (in_array($x['estado'], ['enviado', 'recibido_parcial', 'recibido', 'con_diferencias'], true)): ?><?= (int)$x['recibidas'] ?> de <?php endif; ?><?= (int)$x['piezas'] ?></td>
        <td data-etiqueta="Envío ML" class="mono"><?= e((string)($x['inbound_ml'] ?? '—')) ?><?= $x['fecha_cita'] ? '<div class="mov-sub">Cita ' . e(fecha_corta($x['fecha_cita'])) . '</div>' : '' ?></td>
        <td data-etiqueta="Creado"><?= e(fecha_corta($x['creado'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'cobertura'): ?>

  <p class="sutil">Cuántos días de venta le quedan a cada publicación Full. Un envío tarda <?= (int)$reabasto ?> días; los envíos se arman para <?= (int)$objetivo ?> días
    (se cambia en Configuración).</p>
  <form method="get" class="fila-form">
    <input type="hidden" name="p" value="full"><input type="hidden" name="tab" value="cobertura">
    <label>Cuenta
      <select name="cuenta" onchange="this.form.submit()">
        <option value="">Todas</option>
        <?php foreach ($cuentas as $id => $alias): ?><option value="<?= (int)$id ?>" <?= $cuenta === (int)$id ? 'selected' : '' ?>><?= e($alias) ?></option><?php endforeach; ?>
      </select>
    </label>
    <input type="hidden" name="solo" value="0">
    <label class="check"><input type="checkbox" name="solo" value="1" <?= ($_GET['solo'] ?? '1') === '1' ? 'checked' : '' ?> onchange="this.form.submit()"> Solo con alerta</label>
  </form>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Producto</th><th>Cuenta</th><th class="num">En Full</th><th class="num">En tránsito</th><th class="num">Venta diaria</th><th class="num">Le alcanza</th><th class="num">Falta</th><th class="num">Bodega</th></tr></thead>
    <tbody>
    <?php if (!$filas): ?>
      <tr class="fila-vacia"><td colspan="8"><?php parcial('vacio', ['titulo' => 'Nada por resurtir en Full.', 'texto' => 'Aquí aparecen las publicaciones Full que se están quedando sin piezas.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($filas as $r): ?>
      <tr class="<?= in_array('agotado', $r['alertas'], true) ? 'fila-alerta' : '' ?>">
        <td class="celda-principal"><a href="?p=producto&amp;id=<?= (int)$r['producto_id'] ?>" class="fuerte"><?= e($r['nombre']) ?></a><div class="mov-sub mono"><?= e((string)$r['sku']) ?> · <?= e($r['externo_id']) ?></div></td>
        <td data-etiqueta="Cuenta"><?= e($r['cuenta']) ?></td>
        <td data-etiqueta="En Full" class="num fuerte"><?= (int)$r['disponible'] ?><?= (int)$r['no_disponible'] ? '<div class="mov-sub rojo">+' . (int)$r['no_disponible'] . ' no disp.</div>' : '' ?></td>
        <td data-etiqueta="En tránsito" class="num"><?= (int)$r['transito'] ?></td>
        <td data-etiqueta="Venta diaria" class="num"><?= number_format((float)$r['ritmo'], 1) ?></td>
        <td data-etiqueta="Le alcanza" class="num <?= $r['dias'] !== null && $r['dias'] < $reabasto + 3 ? 'rojo fuerte' : '' ?>"><?= e($dias_txt($r['dias'])) ?></td>
        <td data-etiqueta="Falta" class="num"><?= (int)$r['falta'] ?></td>
        <td data-etiqueta="Bodega" class="num <?= $r['falta'] > (int)$r['disponible_bodega'] ? 'rojo' : '' ?>"><?= max(0, (int)$r['disponible_bodega']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($filas && puede('full_planear')): ?>
    <p class="sutil">Para armar un envío, ve a la pestaña Envíos, elige la cuenta y da clic en "Armar sugerido".</p>
  <?php endif; ?>

<?php elseif ($tab === 'retorno'): ?>

  <div class="dos-col">
    <section class="tarjeta">
      <h2>Escanear lo que regresó</h2>
      <form method="post" class="fila-form" id="escanear">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="escanear">
        <label class="campo-crece">Código <input name="codigo" required autofocus autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="go" placeholder="Escanea o escribe el código"></label>
        <label>Piezas <input name="cantidad" type="number" min="1" max="10000" value="1" inputmode="numeric"></label>
        <button class="btn btn-primario">Agregar</button>
      </form>
      <p class="sutil">¿Sin código? Búscalo por nombre:</p>
      <?php parcial('buscador_escaneo', ['conservar' => ['tab'], 'placeholder' => 'Nombre o SKU']); ?>
      <ul class="resultados-liga">
        <?php foreach ($resultados as $r): ?>
          <li><span class="fuerte"><?= e($r['nombre']) ?> <span class="mov-sub mono"><?= e((string)$r['sku']) ?></span></span>
            <form method="post"><?= campo_csrf() ?><input type="hidden" name="accion" value="agregar"><input type="hidden" name="producto_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-chico">Agregar 1</button></form></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <section class="tarjeta">
      <h2>Retorno</h2>
      <?php if (!$productos): ?>
        <p class="sutil">Todavía no escaneas nada.</p>
      <?php else: ?>
        <ul class="resultados-liga">
          <?php foreach ($productos as $p): ?>
            <li><span><span class="fuerte"><?= (int)$p['cantidad'] ?> ×</span> <?= e($p['nombre']) ?> <span class="mov-sub mono"><?= e((string)$p['sku']) ?></span></span>
              <form method="post"><?= campo_csrf() ?><input type="hidden" name="accion" value="quitar"><input type="hidden" name="producto_id" value="<?= (int)$p['id'] ?>"><button class="link-rojo">Quitar</button></form></li>
          <?php endforeach; ?>
        </ul>
        <form method="post" class="form-apilado">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="registrar"><input type="hidden" name="id_cliente" value="<?= e(uuid_v4()) ?>">
          <label>Cuenta de Mercado Libre
            <select name="cuenta_ml_id" required><option value="">Elige la cuenta…</option>
              <?php foreach ($cuentas as $id => $alias): ?><option value="<?= (int)$id ?>"><?= e($alias) ?></option><?php endforeach; ?></select></label>
          <label>Motivo
            <select name="motivo" required><option value="">Elige el motivo…</option>
              <?php foreach (MOTIVOS_RETORNO_FULL as $m): ?><option><?= e($m) ?></option><?php endforeach; ?></select></label>
          <div class="fila-form">
            <button class="btn btn-primario">Registrar retorno (<?= array_sum(array_column($productos, 'cantidad')) ?> pz)</button>
          </div>
        </form>
        <form method="post"><?= campo_csrf() ?><input type="hidden" name="accion" value="limpiar"><button class="link-rojo">Vaciar la lista</button></form>
      <?php endif; ?>
    </section>
  </div>

<?php endif; ?>
