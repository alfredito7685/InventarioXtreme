<?php
/**
 * Inicio (ideas 4, 6, 7 y 8): solo lo que hay que hacer hoy.
 *   - Administrador: "Para empezar" (desaparece al terminar), Pendientes de hoy (4 cifras grandes) y la liga a Reportes.
 *   - Bodega y paquetería: botones grandes con lo suyo (teléfono primero).
 * Ventas, utilidad, gráfica y rankings viven en Reportes.
 */
$n = fn($x) => number_format((int)$x);
$hechos = $arranque ? count(array_filter($arranque, fn($p) => $p[0])) : 0;
$pendientes = [];
if (puede('ventas_validar') || puede('dashboard')) $pendientes[] = ['Por surtir', $etapas['pendiente_surtir'], 'Ir a Pedidos', '?p=salidas&estado=pendiente_surtir'];
if (puede('ventas_empacar_despachar') || puede('dashboard')) {
    $pendientes[] = ['Por empacar', $etapas['surtida'], 'Ir a Pedidos', '?p=salidas&estado=surtida'];
    $pendientes[] = ['Por entregar', $etapas['empacada'], 'Ir a Pedidos', '?p=salidas&estado=empacada'];
}
if ($resurtir !== null) $pendientes[] = ['Por resurtir', $resurtir, 'Ir a Productos', '?p=resurtir'];
if ($botones_rol) $pendientes = []; // bodega y paquetería: los números van en sus botones
?>
<div class="titulo-fila"><h1><?= e($saludo) ?></h1></div>

<?php if ($guia_visible): ?>
  <div class="aviso aviso-ok guia-aviso">
    <strong>¿Primera vez?</strong> La <a href="?p=guia">guía de inicio</a> explica en pocos pasos cómo usar cada parte según tu rol.
    <form method="post" action="?p=guia" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="ocultar"><button class="link">No volver a mostrar</button></form>
  </div>
<?php endif; ?>

<?php if ($arranque && $hechos < count($arranque)): ?>
<section class="tarjeta arranque">
  <div class="tarjeta-cabeza">
    <h2>Para empezar a usar el sistema</h2>
    <span class="sutil"><?= $hechos ?> de <?= count($arranque) ?> listo · desaparece al terminar</span>
  </div>
  <div class="progreso" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($arranque) ?>" aria-valuenow="<?= $hechos ?>"><span style="width: <?= (int)round($hechos * 100 / count($arranque)) ?>%"></span></div>
  <ol class="pasos">
    <?php foreach ($arranque as $i => [$hecho, $titulo, $texto, $url, $boton]): ?>
      <li class="<?= $hecho ? 'hecho' : '' ?>">
        <span class="paso-marca"><?= $hecho ? '✓' : $i + 1 ?></span>
        <span class="paso-texto"><small>Paso <?= $i + 1 ?></small><strong><?= e($titulo) ?></strong><span class="sutil"><?= e($texto) ?></span></span>
        <?php if (!$hecho): ?><a class="btn btn-chico" href="<?= e($url) ?>"><?= e($boton) ?></a><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
</section>
<?php endif; ?>

<?php if ($botones_rol): ?>
  <nav class="botones-rol" aria-label="Lo tuyo">
    <?php foreach ($botones_rol as [$texto, $sub, $url, $num]): ?>
      <a class="boton-rol" href="<?= e($url) ?>">
        <strong><?= e($texto) ?></strong><span><?= e($sub) ?></span>
        <?php if ($num): ?><b class="globo"><?= $n($num) ?></b><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>

<?php if ($pendientes): ?>
<h2 class="titulo-seccion">Pendientes de hoy</h2>
<section class="pendientes">
  <?php foreach ($pendientes as [$titulo, $num, $accion, $url]): ?>
    <a class="pendiente <?= $num ? '' : 'en-cero' ?>" href="<?= e($url) ?>">
      <span class="pendiente-titulo"><?= e($titulo) ?></span>
      <span class="pendiente-num"><?= $n($num) ?></span>
      <span class="pendiente-accion"><?= e($accion) ?> →</span>
    </a>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($por_vencer || $conteos || !empty($full['por_agotarse'])): ?>
<div class="avisos-hoy">
  <?php if ($por_vencer): ?><a class="aviso-hoy tono-rojo" href="?p=salidas&amp;estado=pendiente_surtir"><strong><?= $n($por_vencer) ?></strong> <?= $por_vencer === 1 ? 'pedido vence' : 'pedidos vencen' ?> en menos de 4 horas →</a><?php endif; ?>
  <?php if ($conteos): ?><a class="aviso-hoy tono-aviso" href="?p=conteo"><strong><?= $n($conteos) ?></strong> <?= $conteos === 1 ? 'conteo espera' : 'conteos esperan' ?> tu aprobación →</a><?php endif; ?>
  <?php if (!empty($full['por_agotarse'])): ?><a class="aviso-hoy tono-azul" href="?p=full&amp;tab=cobertura"><strong><?= $n($full['por_agotarse']) ?></strong> <?= $full['por_agotarse'] === 1 ? 'publicación' : 'publicaciones' ?> de Full por agotarse →</a><?php endif; ?>
</div>
<?php endif; ?>

<?php if (puede('dashboard')): ?>
  <a class="franja-reportes" href="?p=reportes">
    <span><strong>Ventas, utilidad, gráfica y rankings</strong><br><span class="sutil">Están en Reportes<?= puede('costos') ? '' : ' (sin cifras en dinero para tu rol)' ?>.</span></span>
    <span class="btn">Ver Reportes</span>
  </a>
<?php endif; ?>
