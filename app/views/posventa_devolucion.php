<?php
/**
 * Ficha de una devolución de Mercado Libre (Fase C, 011). Dos decisiones separadas:
 *   1. La revisión ante ML (OK o con falla + motivo de ML + fotos): decide el dinero y la reputación.
 *   2. Lo que hace la bodega: reingreso al stock o merma.
 */
$puede_mover = $d['estado_venta'] === 'despachada';
$falta_ml = !$d['revisado_ml'];
$falta_bodega = !$d['revisado'];
$guardada_ml = $falta_ml && $d['revision'] !== 'pendiente';   // elegida pero ML no la ha aceptado
$ml_cerrado = $permitidas === [];                            // ML no deja revisar todavía
$TXT_SUBTIPO = ['return_total' => 'Devolución total', 'return_partial' => 'Devolución parcial', 'low_cost' => 'Bajo costo (no regresa)'];
$fotos_tg = $evidencias ?? [];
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
    <dt>Devolución en ML</dt><dd><?= e((string)($d['estado'] ?? '—')) ?><?= $d['subtipo'] ? ' · ' . e($TXT_SUBTIPO[$d['subtipo']] ?? $d['subtipo']) : '' ?><?= $d['estado_dinero'] ? ' · dinero: ' . e($d['estado_dinero']) : '' ?></dd>
    <dt>Envío de regreso</dt><dd><?= e((string)($d['estado_envio'] ?? '—')) ?><?= $d['guia'] ? ' · guía <span class="mono">' . e($d['guia']) . '</span>' : '' ?></dd>
    <?php if ($d['costo'] !== null && puede('costos')): ?><dt>Costo del regreso</dt><dd><?= e(texto_dinero($d['costo'])) ?></dd><?php endif; ?>
    <?php foreach ($triage as $k => $v): ?><dt><?= e(TEXTOS_TRIAGE[$k] ?? $k) ?></dt><dd><?= e((string)$v) ?></dd><?php endforeach; ?>
  </dl>
  <?php if (telegram_activo() && telegram_chat_de((int)usuario()['id'])): ?>
    <form method="post" action="?p=evidencia_enlace" target="_blank" class="en-linea"><?= campo_csrf() ?>
      <input type="hidden" name="devolucion" value="<?= (int)$d['id'] ?>"><input type="hidden" name="etapa" value="devolucion">
      <button class="btn btn-chico">Enviar evidencia (devolución) por Telegram</button></form>
  <?php endif; ?>
</section>

<?php if ($fotos): ?>
<section class="tarjeta">
  <h2>Fotos subidas</h2>
  <div class="fotos-evidencia"><?php foreach ($fotos as $i => $f): ?><a href="?p=evidencia&amp;d=<?= (int)$d['id'] ?>&amp;n=<?= $i ?>" target="_blank" rel="noopener"><img src="?p=evidencia&amp;d=<?= (int)$d['id'] ?>&amp;n=<?= $i ?>" alt="Foto <?= $i + 1 ?>" loading="lazy"></a><?php endforeach; ?></div>
</section>
<?php endif; ?>

<?php /* ---------- Lo que ya quedó hecho ---------- */ ?>
<?php if (!$falta_ml || $guardada_ml): ?>
  <section class="tarjeta">
    <h2>Revisión ante Mercado Libre: <?= $d['revision'] === 'ok' ? 'llegó bien' : 'llegó con falla' ?></h2>
    <?php if ($d['motivo_ml_id']): ?><p>Motivo: <strong><?= e((string)$d['motivo_ml_detalle']) ?></strong> <span class="mono sutil"><?= e((string)$d['motivo_ml_nombre']) ?></span></p><?php endif; ?>
    <?php if ($d['motivo_falla'] && !$d['motivo_ml_id']): ?><p>Falla anotada: <?= e($d['motivo_falla']) ?></p><?php endif; ?>
    <?php if ($d['mensaje_ml']): ?><p><?= e($d['mensaje_ml']) ?></p><?php endif; ?>
    <?php $n_adj = count(json_decode((string)$d['adjuntos'], true) ?: []); if ($n_adj): ?><p class="sutil"><?= $n_adj ?> foto(s) para Mercado Libre.</p><?php endif; ?>
    <?php if (!$falta_ml): ?>
      <p class="sutil">Mercado Libre la recibió el <?= e(fecha_corta((string)$d['revisado_ml'])) ?>.</p>
    <?php else: ?>
      <div class="aviso aviso-error"><?= $d['error_ml'] ? 'Mercado Libre no aceptó la revisión: ' . e($d['error_ml']) : 'Falta mandarla a Mercado Libre.' ?></div>
      <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="reintentar"><button class="btn btn-primario">Reintentar envío a ML</button></form>
      <p class="sutil">Reintentar no vuelve a mover el inventario.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php if (!$falta_bodega): ?>
  <section class="tarjeta">
    <h2>Bodega</h2>
    <p><?= $d['decision'] === 'reingreso' ? 'Las piezas volvieron al stock.' : ($d['decision'] === 'merma' ? 'Las piezas quedaron como dañadas (merma).' : 'No se movió el inventario.') ?></p>
    <?php if ($d['nota']): ?><p><?= e($d['nota']) ?></p><?php endif; ?>
    <p class="sutil">Registró <?= e((string)$d['revisor']) ?> · <?= e(fecha_corta((string)$d['revisado'])) ?></p>
  </section>
<?php endif; ?>

<?php /* ---------- Lo que falta ---------- */ ?>
<?php if (($falta_ml && !$guardada_ml) || $falta_bodega): ?>
  <form method="post" enctype="multipart/form-data" class="tarjeta" id="form-devolucion">
    <?= campo_csrf() ?>
    <?php if ($falta_ml && !$guardada_ml): ?>
      <h2>1 · Revisión ante Mercado Libre</h2>
      <p class="sutil">Esto decide a quién le devuelven el dinero y cuenta para la reputación.</p>
      <?php if ($ml_cerrado): ?>
        <div class="aviso aviso-ok">Mercado Libre no permite revisar esta devolución todavía (casi siempre porque aún no llega a la bodega). Puedes hacer el registro de la bodega y volver después.</div>
      <?php elseif ($permitidas === null): ?>
        <p class="sutil">No se pudo consultar a Mercado Libre en este momento; se intentará al guardar.</p>
      <?php endif; ?>
      <fieldset <?= $ml_cerrado ? 'disabled' : '' ?> class="sin-borde">
        <div class="opciones-tarjeta">
          <label class="opcion-tarjeta opcion-bueno"><input type="radio" name="resultado" value="ok" <?= $permitidas !== null && !in_array('ok', $permitidas, true) ? 'disabled' : '' ?>> <strong>Llegó bien</strong> <span class="sutil">Se le avisa a ML que todo está en orden.</span></label>
          <label class="opcion-tarjeta opcion-danado"><input type="radio" name="resultado" value="falla" <?= $permitidas !== null && !in_array('falla', $permitidas, true) ? 'disabled' : '' ?>> <strong>Llegó con falla</strong> <span class="sutil">Con el motivo de ML y fotos.</span></label>
        </div>
        <label>Motivo de la falla (lista de Mercado Libre)
          <select name="motivo_ml" id="motivo-ml">
            <option value="">—</option>
            <?php foreach ($motivos as $m): ?>
              <option value="<?= e($m['id']) ?>" data-fotos="<?= motivo_pide_fotos($m) ? '1' : '0' ?>"><?= e($m['detail']) ?><?= $m['name'] ? ' (' . e($m['name']) . ')' : '' ?><?= motivo_pide_fotos($m) ? ' · pide fotos' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php if (!$motivos && !$ml_cerrado): ?><p class="sutil">Mercado Libre no ha dado motivos para este reclamo. <button class="btn btn-chico" name="accion" value="motivos" formnovalidate>Volver a pedirlos</button></p><?php endif; ?>
        <p class="sutil" id="aviso-fotos" hidden>Este motivo pide fotos: sube al menos una o elige las de Telegram.</p>
        <label>Mensaje para Mercado Libre <textarea name="mensaje" rows="3" maxlength="<?= ML_MENSAJE_REVISION_MAX ?>" placeholder="Qué se vio al abrir el paquete"></textarea></label>
        <label>Fotos (hasta <?= EVIDENCIAS_MAX ?>) <input type="file" name="fotos[]" accept="image/*" multiple capture="environment"></label>
        <?php if ($fotos_tg): ?>
          <p>Fotos de Telegram para mandar a ML</p>
          <div class="fotos-evidencia">
            <?php foreach ($fotos_tg as $ev): ?>
              <label class="foto-elegible"><input type="checkbox" name="evidencias[]" value="<?= (int)$ev['id'] ?>" <?= $ev['etapa'] === 'devolucion' ? 'checked' : '' ?>>
                <img src="?p=evidencia_tg&amp;id=<?= (int)$ev['id'] ?>" alt="<?= e(texto_evidencia($ev)) ?>" loading="lazy"><span class="mov-sub"><?= e(texto_evidencia($ev)) ?></span></label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </fieldset>
    <?php endif; ?>

    <?php if ($falta_bodega): ?>
      <h2>2 · Bodega</h2>
      <?php if (!$puede_mover): ?>
        <div class="aviso aviso-ok">El pedido no está como entregado en la app, así que el registro no mueve el inventario: solo queda anotado.</div>
      <?php elseif ($partidas): ?>
        <p class="sutil">¿Cuántas piezas regresaron de cada producto?</p>
        <?php foreach ($partidas as $p): ?>
          <label class="fila-form"><?= e($p['nombre']) ?> <span class="mov-sub mono"><?= e((string)$p['sku']) ?></span>
            <input type="number" name="cantidad[<?= (int)$p['producto_id'] ?>]" min="0" max="<?= (int)$p['cantidad'] ?>" value="<?= (int)$p['cantidad'] ?>" class="campo-corto num"> de <?= (int)$p['cantidad'] ?></label>
        <?php endforeach; ?>
      <?php endif; ?>
      <div class="opciones-tarjeta">
        <label class="opcion-tarjeta opcion-bueno"><input type="radio" name="inventario" value="reingreso"> <strong>Vuelve al stock</strong> <span class="sutil">Reingreso.</span></label>
        <label class="opcion-tarjeta opcion-danado"><input type="radio" name="inventario" value="merma"> <strong>Merma</strong> <span class="sutil">Se registra como dañada.</span></label>
        <label class="opcion-tarjeta"><input type="radio" name="inventario" value="nada"> <strong>No mover</strong> <span class="sutil">Solo anotar.</span></label>
      </div>
      <label>Nota de la bodega <input name="nota" maxlength="255" placeholder="Qué se vio al abrir el paquete"></label>
    <?php endif; ?>
    <button class="btn btn-primario">Guardar</button>
  </form>
  <script>
  (function () {
    var f = document.getElementById('form-devolucion'); if (!f) return;
    var tocado = false;
    f.querySelectorAll('input[name=inventario]').forEach(function (r) { r.addEventListener('change', function () { tocado = true; }); });
    // Sugerencia: llegó bien → vuelve al stock; con falla → merma (se puede cambiar).
    f.querySelectorAll('input[name=resultado]').forEach(function (r) {
      r.addEventListener('change', function () {
        if (tocado) return;
        var inv = f.querySelector('input[name=inventario][value=' + (r.value === 'ok' ? 'reingreso' : 'merma') + ']');
        if (inv) inv.checked = true;
      });
    });
    var m = document.getElementById('motivo-ml'), aviso = document.getElementById('aviso-fotos');
    if (m && aviso) m.addEventListener('change', function () { var o = m.options[m.selectedIndex]; aviso.hidden = !(o && o.dataset.fotos === '1'); });
  })();
  </script>
<?php endif; ?>
