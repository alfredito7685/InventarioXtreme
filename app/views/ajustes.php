<?php
/** Ajustes (el engrane de arriba): todo lo que se configura, en tarjetas. Solo aparecen las que el rol puede abrir. */
$globos = ['alertas' => $contadores['alertas'] ?? 0, 'integraciones' => $contadores['integraciones'] ?? 0];
?>
<div class="titulo-fila"><h1>Ajustes</h1></div>
<div class="hub">
  <?php foreach ($opciones as [$p, $texto, $desc]): $g = (int)($globos[$p] ?? 0); ?>
    <a class="hub-tarjeta" href="?p=<?= e($p) ?>">
      <strong><?= e($texto) ?><?php if ($g): ?> <b class="globo"><?= $g > 99 ? '99+' : $g ?></b><?php endif; ?></strong>
      <span><?= e($desc) ?></span>
    </a>
  <?php endforeach; ?>
  <a class="hub-tarjeta" href="?p=guia"><strong>Guía de inicio</strong><span>Cómo usar cada parte según tu rol.</span></a>
</div>
