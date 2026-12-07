<?php
/** Bandeja única de preguntas de Mercado Libre (Fase E): las sin responder de todas las cuentas, las más viejas primero. */
?>
<div class="titulo-fila"><h1>Preguntas <span class="sutil"><?= (int)$sin_responder ?> sin responder</span></h1></div>
<p class="sutil">Responder rápido sube las ventas y la reputación. La respuesta se publica en Mercado Libre al enviarla.</p>

<form method="get" class="barra-herramientas">
  <input type="hidden" name="p" value="preguntas">
  <label>Cuenta
    <select name="cuenta" onchange="this.form.submit()">
      <option value="0">Todas</option>
      <?php foreach ($cuentas as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $cuenta ? 'selected' : '' ?>><?= e($c['alias']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Mostrar
    <select name="estado" onchange="this.form.submit()"><option value="">Sin responder</option><option value="todas" <?= $todas ? 'selected' : '' ?>>Todas</option></select>
  </label>
</form>

<?php if (!$pg['filas']): ?>
  <div class="tarjeta"><?php parcial('vacio', ['titulo' => 'No hay preguntas sin responder.', 'texto' => 'Las preguntas de las 11 cuentas llegan aquí solas.']); ?></div>
<?php endif; ?>
<div class="lista-preguntas">
<?php foreach ($pg['filas'] as $x): ?>
  <article class="tarjeta pregunta">
    <div class="tv-cabeza">
      <strong><?= e($x['cuenta']) ?></strong>
      <span class="sutil"><?= e((string)($x['titulo'] ?? $x['item_id'])) ?></span>
      <?php if ($x['disponible'] !== null): ?><span class="chip chip-mini <?= (int)$x['disponible'] > 0 ? 'verde' : 'chip-rojo' ?>"><?= (int)$x['disponible'] ?> disponibles</span><?php endif; ?>
      <span class="sutil"><?= $x['creada'] ? e(hace_tiempo($x['creada'])) : '' ?></span>
    </div>
    <p class="fuerte"><?= e($x['texto']) ?></p>
    <?php if ($x['estado'] === 'UNANSWERED'): ?>
      <form method="post" class="fila-form">
        <?= campo_csrf() ?><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
        <textarea name="respuesta" rows="2" maxlength="2000" required placeholder="Escribe la respuesta" data-sin-mayusculas class="crece"></textarea>
        <button class="btn btn-primario">Responder</button>
      </form>
      <?php if ($x['error']): ?><p class="mov-sub rojo"><?= e($x['error']) ?></p><?php endif; ?>
    <?php elseif ($x['respuesta']): ?>
      <p class="sutil">Respuesta: <?= e($x['respuesta']) ?></p>
    <?php else: ?>
      <p class="sutil"><?= e(strtolower(str_replace('_', ' ', $x['estado']))) ?></p>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
