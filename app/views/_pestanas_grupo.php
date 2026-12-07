<?php
/**
 * Pestañas de una sección agrupada (las sub-pantallas ya no están en el menú de arriba).
 *   $grupo: 'escanear' (Escanear, Entradas, Devoluciones, Dañados) o 'resurtir' (Por resurtir, Mínimos sugeridos).
 *   $actual: la página que se está viendo (?p=…).
 */
$grupos = [
    'escanear' => [['escanear', 'Escanear', ['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo']],
                   ['entradas', 'Entradas', ['entrada']], ['devoluciones', 'Devoluciones', ['devolucion']], ['danados', 'Dañados', ['danado']]],
    'resurtir' => [['resurtir', 'Por resurtir', ['resurtir']], ['sugeridos', 'Mínimos sugeridos', ['sugeridos']]],
];
$visibles = array_filter($grupos[$grupo], fn($x) => puede_alguno(...$x[2]));
if (count($visibles) < 2) return;
?>
<nav class="pestanas" aria-label="Secciones">
  <?php foreach ($visibles as [$p, $texto]): ?>
    <a href="?p=<?= $p ?>" class="pestana <?= $p === $actual ? 'activa' : '' ?>"<?= $p === $actual ? ' aria-current="page"' : '' ?>><?= e($texto) ?></a>
  <?php endforeach; ?>
</nav>
