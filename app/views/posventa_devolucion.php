<?php
/** Revisión de una devolución de Mercado Libre que llegó a la bodega (Fase C). */
$puede_mover = $d['estado_venta'] === 'despachada';
?>
<div class="titulo-fila">
  <h1>Devolución <span class="mono"><?= e((string)$d['return_id']) ?></span></h1>
  <div class="acciones"><a class="btn" href="?p=posventa&amp;tab=devoluciones">‹ Devoluciones</a></div>
</div>
<section class="tarjeta">
  <dl class="datos-integracion">
    <dt>Cuenta</dt><dd><?= e($d['cuenta']) ?></dd>
    <dt>Pedido</dt><dd><?= $d['venta_id'] ? '<a class="mono" href="?p=venta&amp;id=' . (int)$d['venta_id'] . '">' . e($d['folio']) . '</a> · ' . e(etiqueta_estado_venta((string)$d['estado_venta'])) : 'No se encontró el pedido' ?></dd>
    <dt>Reclamo</dt><dd class="mono"><?= e((string)$d['claim_id']) ?></dd>
    <dt>Envío de regreso</dt><dd><?= e((string)($d['estado_envio'] ?? '—')) ?><?= $d['guia'] ? ' · guía <span class="mono">' . e($d['guia']) . '</span>' : '' ?></dd>
    <?php if ($d['costo'] !== null && puede('costos')): ?><dt>Costo del regreso</dt><dd><?= e(texto_dinero($d['costo'])) ?></dd><?php endif; ?>
  </dl>
</section>

<?php if ($d['revision'] !== 'pendiente'): ?>
  <section class="tarjeta">
    <h2><?= $d['revision'] === 'ok' ? 'Llegó bien' : 'Llegó con falla' ?></h2>
    <p><?= $d['decision'] === 'reingreso' ? 'Las piezas volvieron al stock.' : ($d['decision'] === 'merma' ? 'Las piezas quedaron como dañadas (merma).' : 'No se movió el inventario.') ?>
      <?= $d['motivo_falla'] ? ' Falla: ' . e(MOTIVOS_FALLA_DEVOLUCION[$d['motivo_falla']] ?? $d['motivo_falla']) . '.' : '' ?></p>
    <?php if ($d['nota']): ?><p><?= e($d['nota']) ?></p><?php endif; ?>
    <p class="sutil">Revisó <?= e((string)$d['revisor']) ?> · <?= e(fecha_corta((string)$d['revisado'])) ?></p>
    <?php if ($d['error_ml']): ?><div class="aviso aviso-error">Mercado Libre no aceptó la revisión: <?= e($d['error_ml']) ?>. Hazla también desde la cuenta en ML.</div><?php endif; ?>
    <?php if ($fotos): ?>
      <div class="fotos-evidencia"><?php foreach ($fotos as $i => $f): ?><a href="?p=evidencia&amp;d=<?= (int)$d['id'] ?>&amp;n=<?= $i ?>" target="_blank" rel="noopener"><img src="?p=evidencia&amp;d=<?= (int)$d['id'] ?>&amp;n=<?= $i ?>" alt="Evidencia <?= $i + 1 ?>" loading="lazy"></a><?php endforeach; ?></div>
    <?php endif; ?>
  </section>
<?php else: ?>
  <form method="post" enctype="multipart/form-data" class="tarjeta">
    <?= campo_csrf() ?>
    <h2>Revisar lo que llegó</h2>
    <?php if (!$puede_mover): ?>
      <div class="aviso aviso-ok">El pedido no está como entregado en la app, así que la revisión no mueve el inventario: solo queda anotada y se avisa a Mercado Libre.</div>
    <?php elseif ($partidas): ?>
      <p class="sutil">¿Cuántas piezas regresaron de cada producto?</p>
      <?php foreach ($partidas as $p): ?>
        <label class="fila-form"><?= e($p['nombre']) ?> <span class="mov-sub mono"><?= e((string)$p['sku']) ?></span>
          <input type="number" name="cantidad[<?= (int)$p['producto_id'] ?>]" min="0" max="<?= (int)$p['cantidad'] ?>" value="<?= (int)$p['cantidad'] ?>" class="campo-corto num"> de <?= (int)$p['cantidad'] ?></label>
      <?php endforeach; ?>
    <?php endif; ?>
    <div class="opciones-tarjeta">
      <label class="opcion-tarjeta opcion-bueno"><input type="radio" name="resultado" value="ok" required> <strong>Llegó bien</strong> <span class="sutil">Vuelve al stock.</span></label>
      <label class="opcion-tarjeta opcion-danado"><input type="radio" name="resultado" value="falla"> <strong>Llegó con falla</strong> <span class="sutil">Se registra como dañada (merma).</span></label>
    </div>
    <label>Falla (si llegó con falla)
      <select name="motivo_falla"><option value="">—</option><?php foreach (MOTIVOS_FALLA_DEVOLUCION as $k => $t): ?><option value="<?= e($k) ?>"><?= e($t) ?></option><?php endforeach; ?></select>
    </label>
    <label>Nota <input name="nota" maxlength="255" placeholder="Qué se vio al abrir el paquete"></label>
    <label>Fotos de evidencia (hasta <?= EVIDENCIAS_MAX ?>) <input type="file" name="fotos[]" accept="image/*" multiple capture="environment"></label>
    <p class="sutil">Las fotos sirven como prueba ante Mercado Libre si la devolución llegó con falla.</p>
    <button class="btn btn-primario">Guardar revisión</button>
  </form>
<?php endif; ?>
