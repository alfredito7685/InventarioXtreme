<?php
/** Paginación. Recibe $pg (resultado de paginar()). */
$pag = (int)$pg['pagina'];
$tot = (int)$pg['paginas'];
$ini = max(1, $pag - 2);
$fin = min($tot, $pag + 2);
?>
<div class="paginacion">
  <span class="sutil">Mostrando <?= number_format((int)$pg['desde']) ?>–<?= number_format((int)$pg['hasta']) ?> de <?= number_format((int)$pg['total']) ?></span>

  <?php if ($tot > 1): ?>
  <nav aria-label="Páginas">
    <?php if ($pag > 1): ?>
      <a class="btn pag" href="<?= e(url_pagina(['pag' => null])) ?>" aria-label="Primera página">«</a>
      <a class="btn pag" href="<?= e(url_pagina(['pag' => $pag - 1])) ?>" aria-label="Página anterior">‹</a>
    <?php endif; ?>
    <?php for ($i = $ini; $i <= $fin; $i++): ?>
      <?php if ($i === $pag): ?>
        <span class="btn pag pag-actual" aria-current="page"><?= $i ?></span>
      <?php else: ?>
        <a class="btn pag" href="<?= e(url_pagina(['pag' => $i > 1 ? $i : null])) ?>"><?= $i ?></a>
      <?php endif; ?>
    <?php endfor; ?>
    <?php if ($pag < $tot): ?>
      <a class="btn pag" href="<?= e(url_pagina(['pag' => $pag + 1])) ?>" aria-label="Página siguiente">›</a>
      <a class="btn pag" href="<?= e(url_pagina(['pag' => $tot])) ?>" aria-label="Última página">»</a>
    <?php endif; ?>
    <span class="sutil">Página <?= $pag ?> de <?= $tot ?></span>
  </nav>
  <?php endif; ?>

  <form method="get" class="por-pagina">
    <?php foreach ($_GET as $k => $v): if (in_array($k, ['por', 'pag'], true) || !is_scalar($v) || $v === '') continue; ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
    <?php endforeach; ?>
    <label class="check">Por página
      <select name="por" onchange="this.form.submit()">
        <?php foreach (OPCIONES_POR_PAGINA as $n): ?>
          <option value="<?= $n ?>" <?= (int)$pg['por_pagina'] === $n ? 'selected' : '' ?>><?= $n ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <noscript><button class="btn">Cambiar</button></noscript>
  </form>
</div>
