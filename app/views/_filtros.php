<?php
/**
 * Panel de filtros plegable. Los filtros viven en la URL (GET).
 *   $filtros   lista de ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => [valor => texto]]
 *              o ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => '2026-12-01']
 *              Un select puede depender de otro: 'depende' => 'linea', 'padres' => [valor => valor del otro (0 = ninguno)]
 *              (la Marca solo muestra las de la Línea elegida; con "sin" solo las que no tienen línea).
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
          <select name="<?= e($n) ?>" <?= isset($f['depende']) ? 'data-depende="' . e($f['depende']) . '"' : '' ?>>
            <option value="">Todos</option>
            <?php foreach ($f['opciones'] as $v => $t): ?>
              <option value="<?= e($v) ?>" <?= $get($n) === (string)$v ? 'selected' : '' ?> <?= isset($f['padres']) ? 'data-padre="' . (int)($f['padres'][$v] ?? 0) . '"' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endif; ?>
    <?php endforeach; ?>
    <button class="btn btn-primario">Aplicar</button>
    <script>
    (function (form) {
      form.querySelectorAll('select[data-depende]').forEach(function (hijo) {
        var padre = form.querySelector('select[name="' + hijo.dataset.depende + '"]');
        if (!padre) return;
        function filtrar() {
          var p = padre.value, quieto = hijo.options[hijo.selectedIndex];
          Array.prototype.forEach.call(hijo.options, function (op) {
            if (!op.value) return;
            var ver = p === '' || (p === 'sin' ? op.dataset.padre === '0' : op.dataset.padre === p);
            op.hidden = !ver; op.disabled = !ver;
          });
          if (quieto && quieto.disabled) hijo.value = '';
        }
        padre.addEventListener('change', filtrar);
        filtrar();
      });
    })(document.currentScript.closest('form'));
    </script>
    <?php if ($activos): ?><a class="btn" href="<?= e(url_pagina($limpiar)) ?>">Quitar filtros</a><?php endif; ?>
  </form>
</details>
