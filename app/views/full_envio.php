<?php
/** Un envío a Full: productos, sugerido, preparar (aparta), escaneo en puerta, confirmar salida, recepción y cierre. */
$editable = in_array($e['estado'], ['borrador', 'preparando'], true);
$plan = array_sum(array_column($partidas, 'cantidad'));
$esc = array_sum(array_column($partidas, 'escaneadas'));
$rec = array_sum(array_column($partidas, 'recibidas_ml'));
$nodisp = array_sum(array_column($partidas, 'no_disponibles_ml'));
$en_ml = in_array($e['estado'], ['enviado', 'recibido_parcial', 'recibido', 'con_diferencias'], true);
?>
<p><a href="?p=full">← Envíos a Full</a></p>
<div class="titulo-fila">
  <h1><span class="mono"><?= e($e['folio']) ?></span> · <?= e($e['cuenta']) ?></h1>
  <span class="chip chip-full-<?= e($e['estado']) ?>"><?= e(ESTADOS_ENVIO_FULL[$e['estado']]) ?></span>
</div>
<p class="sutil">Creado por <?= e($e['creado_por_nombre']) ?> el <?= e(fecha_corta($e['creado'])) ?>
  <?= $e['enviado'] ? ' · salió el ' . e(fecha_corta($e['enviado'])) . ' (' . e((string)$e['enviado_por_nombre']) . ')' : '' ?>
  <?= $e['motivo_cierre'] ? ' · cerrado: ' . e($e['motivo_cierre']) : '' ?></p>

<div class="cifras cifras-chicas">
  <div class="cifra"><span class="num"><?= $plan ?></span><span>piezas planeadas</span></div>
  <?php if ($e['estado'] === 'preparando'): ?><div class="cifra <?= $esc < $plan ? 'cifra-aviso' : '' ?>"><span class="num"><?= $esc ?> / <?= $plan ?></span><span>escaneadas</span></div><?php endif; ?>
  <?php if ($en_ml): ?>
    <div class="cifra"><span class="num"><?= $rec ?></span><span>recibidas por ML</span></div>
    <?php if ($nodisp): ?><div class="cifra cifra-aviso"><span class="num"><?= $nodisp ?></span><span>no disponibles en ML</span></div><?php endif; ?>
    <div class="cifra"><span class="num"><?= max(0, $plan - $rec - $nodisp) ?></span><span>en tránsito</span></div>
  <?php endif; ?>
</div>

<?php if ($e['estado'] === 'preparando' && puede('full_preparar')): ?>
<section class="tarjeta" id="escanear">
  <h2>Escanear al empacar</h2>
  <form method="post" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="escanear">
    <label class="campo-crece">Código <input name="codigo" required autofocus autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="go" placeholder="Escanea pieza por pieza"></label>
    <button class="btn btn-primario">Sumar</button>
  </form>
  <div class="fila-form">
    <form method="post" onsubmit="return confirm('¿Confirmar la salida a Full? Las piezas salen de bodega y quedan en tránsito.')">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="confirmar">
      <button class="btn btn-primario" <?= $esc < $plan ? 'disabled' : '' ?>>Confirmar salida a Full</button>
    </form>
    <form method="post" onsubmit="return confirm('¿Regresar el escaneo a cero?')"><?= campo_csrf() ?><input type="hidden" name="accion" value="reiniciar"><button class="btn btn-chico">Reiniciar escaneo</button></form>
  </div>
  <?php if ($esc < $plan): ?><p class="sutil">Faltan <?= $plan - $esc ?> piezas. Si van menos, baja la cantidad abajo.</p><?php endif; ?>
</section>
<?php endif; ?>

<form method="post" id="form-envio">
  <?= campo_csrf() ?><input type="hidden" name="accion" value="guardar">
</form>
<section class="tarjeta">
  <h2>Productos</h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Producto</th><th class="num">Cantidad</th><?php if ($e['estado'] === 'preparando'): ?><th class="num">Escaneadas</th><?php endif; ?>
      <?php if ($en_ml): ?><th class="num">Recibidas ML</th><th class="num">No disp.</th><?php endif; ?><th class="num">En Full</th><th class="num">Le alcanza</th></tr></thead>
    <tbody>
    <?php if (!$partidas): ?>
      <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Sin productos.', 'texto' => 'Agrégalos con el buscador o con "Armar sugerido".']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($partidas as $p): $c = $cobertura[(int)$p['producto_id']] ?? null; $pid = (int)$p['producto_id']; ?>
      <tr class="<?= $e['estado'] === 'preparando' && (int)$p['escaneadas'] >= (int)$p['cantidad'] ? 'fila-completa' : '' ?>">
        <td class="celda-principal"><a href="?p=producto&amp;id=<?= $pid ?>" class="fuerte"><?= e($p['nombre']) ?></a>
          <div class="mov-sub mono"><?= e((string)$p['sku']) ?> · <?= e((string)$p['codigo']) ?> · <?= e($p['externo_id']) ?></div></td>
        <td data-etiqueta="Cantidad" class="num">
          <?php if ($editable && puede('full_planear')): ?>
            <input form="form-envio" name="cantidad[<?= $pid ?>]" type="number" min="0" max="100000" value="<?= (int)$p['cantidad'] ?>" class="campo-cantidad" inputmode="numeric" aria-label="Cantidad de <?= e($p['nombre']) ?>">
          <?php else: ?><?= (int)$p['cantidad'] ?><?php endif; ?></td>
        <?php if ($e['estado'] === 'preparando'): ?><td data-etiqueta="Escaneadas" class="num fuerte"><?= (int)$p['escaneadas'] ?></td><?php endif; ?>
        <?php if ($en_ml): ?>
          <td data-etiqueta="Recibidas ML" class="num"><?= (int)$p['recibidas_ml'] ?></td>
          <td data-etiqueta="No disp." class="num <?= (int)$p['no_disponibles_ml'] ? 'rojo' : '' ?>"><?= (int)$p['no_disponibles_ml'] ?></td>
        <?php endif; ?>
        <td data-etiqueta="En Full" class="num"><?= $c ? (int)$c['disponible'] : '—' ?></td>
        <td data-etiqueta="Le alcanza" class="num"><?= $c && $c['dias'] !== null ? (int)floor((float)$c['dias']) . ' días' : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <?php if ($editable && puede('full_planear')): ?>
    <div class="campos-ubicacion">
      <label>Número de envío en ML <input form="form-envio" name="inbound_ml" maxlength="40" value="<?= e((string)$e['inbound_ml']) ?>" placeholder="Del Seller Center"></label>
      <label>Cita de entrega <input form="form-envio" name="fecha_cita" type="datetime-local" value="<?= $e['fecha_cita'] ? e(date('Y-m-d\TH:i', strtotime($e['fecha_cita']))) : '' ?>"></label>
      <label>Nota <input form="form-envio" name="nota" maxlength="255" value="<?= e((string)$e['nota']) ?>"></label>
    </div>
    <div class="fila-form">
      <button class="btn btn-primario" form="form-envio">Guardar</button>
      <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="sugerido"><button class="btn">Agregar lo sugerido</button></form>
    </div>
    <p class="sutil">Cantidad 0 quita el producto.<?= $e['estado'] === 'preparando' ? ' Lo apartado se ajusta solo.' : '' ?> El envío se crea en el Seller Center de ML; aquí anota su número.</p>
  <?php else: ?>
    <p class="sutil">Envío ML: <span class="mono"><?= e((string)($e['inbound_ml'] ?? '—')) ?></span><?= $e['fecha_cita'] ? ' · cita ' . e(fecha_corta($e['fecha_cita'])) : '' ?><?= $e['nota'] ? ' · ' . e($e['nota']) : '' ?></p>
  <?php endif; ?>
</section>

<?php if ($editable && puede('full_planear')): ?>
<section class="tarjeta">
  <h2>Agregar producto</h2>
  <?php parcial('buscador_escaneo', ['conservar' => ['id'], 'placeholder' => 'Nombre, SKU o código']); ?>
  <?php if ($buscado !== '' && !$resultados): ?><p class="sutil">Nada coincide con "<?= e($buscado) ?>".</p><?php endif; ?>
  <ul class="resultados-liga">
    <?php foreach ($resultados as $r): ?>
      <li><span><span class="fuerte"><?= e($r['nombre']) ?></span> <span class="mov-sub mono"><?= e((string)$r['sku']) ?></span>
          <span class="mov-sub">· disponible <?= disponible_producto($r) ?></span></span>
        <?php if ($r['tiene_full']): ?>
          <form method="post" class="fila-form"><?= campo_csrf() ?><input type="hidden" name="accion" value="agregar"><input type="hidden" name="producto_id" value="<?= (int)$r['id'] ?>">
            <input name="cantidad" type="number" min="1" max="100000" value="1" class="campo-cantidad" inputmode="numeric" aria-label="Cantidad"><button class="btn btn-chico btn-primario">Agregar</button></form>
        <?php else: ?><span class="mov-sub">Sin publicación Full en esta cuenta</span><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<div class="fila-form">
  <?php if ($e['estado'] === 'borrador' && puede('full_preparar')): ?>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="preparar"><button class="btn btn-primario" <?= $partidas ? '' : 'disabled' ?>>Preparar (apartar piezas)</button></form>
  <?php endif; ?>
  <?php if ($editable): ?>
    <form method="post" class="en-linea" onsubmit="return confirm('¿Cancelar este envío?<?= $e['estado'] === 'preparando' ? ' Se libera lo apartado.' : '' ?>')"><?= campo_csrf() ?><input type="hidden" name="accion" value="cancelar"><button class="link-rojo">Cancelar envío</button></form>
  <?php endif; ?>
</div>

<?php if (in_array($e['estado'], ['enviado', 'recibido_parcial', 'con_diferencias'], true) && !$e['cerrado'] && usuario()['rol'] === 'admin'): ?>
<section class="tarjeta zona-peligro">
  <h2>Cerrar con diferencias</h2>
  <p class="sutil">Si ML ya no va a recibir lo que falta, ciérralo. Las piezas faltantes quedan en la bitácora como pérdida en tránsito.</p>
  <form method="post" class="fila-form" onsubmit="return confirm('¿Cerrar el envío? Lo que falta se da por perdido en tránsito.')">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="cerrar">
    <label class="campo-crece">Motivo <input name="motivo" required maxlength="255" placeholder="Ej. ML confirmó faltante; se reclamó el caso 123"></label>
    <button class="btn">Cerrar envío</button>
  </form>
</section>
<?php endif; ?>
