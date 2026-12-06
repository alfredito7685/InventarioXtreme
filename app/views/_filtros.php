<?php
/**
 * Panel de filtros plegable. Los filtros viven en la URL (GET).
 *   $filtros   lista de ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => [valor => texto]]
 *              o ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => '2026-12-01']
 *   $conservar claves GET que se mantienen (por ejemplo la búsqueda 'q')
 * "Todos" (valor vacío) es el valor por defecto de cada select. El botón se resalta si hay filtros activos.
 */
$conservar = $conservar ?? [];
$get = fn(string $k): string => is_scalar($_GET[$k] ?? null) ? (string)$_GET[$k] : '';
$activos = 0;
$limpiar = ['pag' => null];
foreach ($filtros as $f) {
    if ($get($f['nombre']) !== '') $activos++;
    $limpiar[$f['nombre']] = null;
}
?>
<details class="panel-filtros">
  <summary class="btn <?= $activos ? 'btn-activo' : '' ?>">Filtros<?= $activos ? ' · ' . $activos : '' ?></summary>
  <form method="get" class="filtros">
    <input type="hidden" name="p" value="<?= e(preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'))) ?>">
    <?php foreach ($conservar as $k): if ($get($k) === '') continue; ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= e($get($k)) ?>">
    <?php endforeach; ?>
    <?php foreach ($filtros as $f): $n = $f['nombre']; ?>
      <?php if (($f['tipo'] ?? 'select') === 'fecha'): ?>
        <label><?= e($f['etiqueta']) ?> <input type="date" name="<?= e($n) ?>" value="<?= e($f['valor'] ?? $get($n)) ?>"></label>
      <?php else: ?>
        <label><?= e($f['etiqueta']) ?>
          <select name="<?= e($n) ?>">
            <option value="">Todos</option>
            <?php foreach ($f['opciones'] as $v => $t): ?>
              <option value="<?= e($v) ?>" <?= $get($n) === (string)$v ? 'selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endif; ?>
    <?php endforeach; ?>
    <button class="btn btn-primario">Aplicar</button>
    <?php if ($activos): ?><a class="btn" href="<?= e(url_pagina($limpiar)) ?>">Quitar filtros</a><?php endif; ?>
  </form>
</details>
