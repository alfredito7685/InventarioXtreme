<?php
/**
 * Barra de Escanear (idea 2): un botón grande por movimiento, cada uno con su subtítulo.
 * Entrada, Devolución, Dañado y Contar anaquel abren su pantalla de captura; Salida, Ajuste y Chequeo el escáner rápido.
 * Solo aparecen los que el rol puede hacer.
 */
$modos_barra = modos_escanear();
$actual_barra = modo_escanear_actual();
if (count($modos_barra) < 2) return;
?>
<nav class="modos-barra" aria-label="Qué vas a registrar">
  <?php foreach ($modos_barra as $m): $activo = $m['clave'] === $actual_barra; ?>
    <a href="?p=<?= e($m['url']) ?>" class="modo-boton modo-<?= e($m['clave']) ?> <?= $activo ? 'activo' : '' ?>"<?= $activo ? ' aria-current="page"' : '' ?>>
      <strong><?= e($m['texto']) ?></strong><span><?= e($m['sub']) ?></span>
    </a>
  <?php endforeach; ?>
</nav>
