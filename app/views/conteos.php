<?php
/** Conteo físico: empezar un conteo por ubicación y lista de conteos. */
$abierto_en = [];
foreach ($abiertos as $a) $abierto_en[(int)$a['ubicacion_id']] = (int)$a['id'];
?>
<?php parcial('modos_escanear'); ?>
<h1>Contar anaquel <span class="sutil">conteo físico</span></h1>
<p class="sutil">Elige el anaquel y escanea todo lo que hay en él. Al terminar se compara contra el sistema y el conteo queda pendiente
  hasta que un administrador lo aprueba; entonces se corrigen las existencias.</p>

<section class="tarjeta">
  <h2>Empezar o seguir un conteo</h2>
  <?php if (!$ubicaciones): ?>
    <p class="sutil">No hay ubicaciones. Agrégalas en Listas → Ubicaciones.</p>
  <?php else: ?>
  <form method="post" class="fila-form">
    <?= campo_csrf() ?>
    <label class="campo-crece">Ubicación (piso y anaquel)
      <select name="ubicacion_id" required>
        <option value="">Elige la ubicación…</option>
        <?php foreach ($ubicaciones as $ub): $uid = (int)$ub['id']; ?>
          <option value="<?= $uid ?>"><?= e(texto_ubicacion($ub['piso'], $ub['seccion'])) ?><?= isset($abierto_en[$uid]) ? ' · conteo #' . $abierto_en[$uid] . ' en curso' : '' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn btn-primario">Contar</button>
  </form>
  <p class="sutil">Si ya hay un conteo en curso en ese anaquel, se continúa el mismo (pueden contar dos personas a la vez).</p>
  <?php endif; ?>
</section>

<div class="barra-herramientas">
  <h2 class="sin-margen">Conteos</h2>
  <?php parcial('filtros', ['filtros' => $filtros]); ?>
</div>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Conteo</th><th>Ubicación</th><th>Estado</th><th class="num">Productos</th><th class="num">Con diferencia</th><th>Quién</th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Todavía no hay conteos.', 'texto' => 'Empieza uno eligiendo la ubicación arriba.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $c): $id = (int)$c['id']; ?>
    <tr data-href="?p=conteo&amp;id=<?= $id ?>" class="<?= $c['estado'] === 'rechazado' ? 'fila-inactiva' : '' ?>">
      <td class="celda-principal"><a href="?p=conteo&amp;id=<?= $id ?>" class="fuerte">#<?= $id ?></a> <span class="sutil"><?= e(fecha_corta($c['creado'])) ?></span></td>
      <td data-etiqueta="Ubicación"><?= e(texto_ubicacion($c['piso'], $c['seccion'])) ?></td>
      <td data-etiqueta="Estado"><span class="chip chip-mini chip-conteo-<?= e($c['estado']) ?>"><?= e(ESTADOS_CONTEO[$c['estado']]) ?></span></td>
      <td data-etiqueta="Productos" class="num"><?= (int)$c['productos'] ?></td>
      <td data-etiqueta="Con diferencia" class="num"><?= $c['estado'] === 'abierto' ? '<span class="sutil">—</span>' : ((int)$c['diferencias'] ? '<span class="rojo fuerte">' . (int)$c['diferencias'] . '</span>' : '0') ?></td>
      <td data-etiqueta="Quién"><?= e($c['creado_por_nombre']) ?>
        <?php if ($c['aprobado_por_nombre']): ?><div class="mov-sub"><?= $c['estado'] === 'aprobado' ? 'Aprobó' : 'Rechazó' ?>: <?= e($c['aprobado_por_nombre']) ?></div><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
