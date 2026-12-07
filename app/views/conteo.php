<?php
/** Un conteo: abierto = escanear y comparar; enviado = revisar (y aprobar si es admin); cerrado = consulta. */
$id = (int)$c['id'];
$estado = $c['estado'];
$abierto = $estado === 'abierto';
$url = '?p=conteo&amp;id=' . $id;
$ubicacion = texto_ubicacion($c['piso'], $c['seccion']);
?>
<?php parcial('modos_escanear'); ?>
<p><a href="?p=conteo">← Contar anaquel</a></p>
<div class="titulo-fila">
  <h1>Conteo #<?= $id ?> · <?= e($ubicacion) ?> <span class="chip chip-conteo-<?= e($estado) ?>"><?= e(ESTADOS_CONTEO[$estado]) ?></span></h1>
</div>
<p class="sutil">Empezó <?= e($c['creado_por_nombre']) ?> el <?= e(fecha_corta($c['creado'])) ?>.
  <?php if ($c['enviado']): ?>Enviado el <?= e(fecha_corta($c['enviado'])) ?>.<?php endif; ?>
  <?php if ($c['aprobado']): ?><?= $estado === 'aprobado' ? 'Aprobó' : 'Rechazó' ?> <?= e((string)$c['aprobado_por_nombre']) ?> el <?= e(fecha_corta($c['aprobado'])) ?>.<?php endif; ?>
  <?php if ($c['nota']): ?><br>Nota: <?= e($c['nota']) ?><?php endif; ?></p>

<?php if ($abierto): ?>
<section class="tarjeta captura" id="conteo-captura" data-conteo="<?= $id ?>">
  <p class="sutil">Escanea cada pieza del anaquel: cada escaneo suma 1. Para una caja cerrada, escanea una vez y escribe cuántas trae con el botón ✎.</p>
  <?php parcial('buscador_escaneo', ['id' => 'conteo-codigo', 'nombre' => 'conteo', 'sin_form' => true, 'autofocus' => true,
      'placeholder' => 'Escanea o busca por nombre, SKU o código']); ?>
  <div id="conteo-resultados" class="cap-resultados" hidden></div>
  <div id="conteo-estado" class="resultado" hidden aria-live="polite"></div>
</section>
<?php endif; ?>

<?php if ($aprobar): ?><form method="post" action="<?= $url ?>" id="form-aprobar"><?= campo_csrf() ?><input type="hidden" name="accion" value="aprobar"></form><?php endif; ?>

<div id="conteo-tabla">
  <?php parcial('conteo_tabla', ['c' => $c, 'renglones' => $renglones, 'aprobar' => $aprobar]); ?>
</div>

<?php if ($abierto): ?>
  <section class="tarjeta accion-venta">
    <div><strong>¿Terminaste de contar este anaquel?</strong>
      <div class="sutil">Al enviarlo ya no se puede sumar más. Queda pendiente hasta que un administrador lo apruebe; mientras, la existencia no cambia.</div></div>
    <form method="post" action="<?= $url ?>" class="form-grid" onsubmit="return confirm('¿Enviar el conteo? Ya no se podrá sumar más.')">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="enviar">
      <label>Nota <span class="sutil">(opcional)</span><input name="nota" maxlength="255" placeholder="Ej. faltó revisar la parte de arriba"></label>
      <div><button class="btn btn-primario">Enviar conteo</button></div>
    </form>
  </section>
  <?php if ($puede_descartar): ?>
    <details class="zona-peligro">
      <summary>Descartar este conteo</summary>
      <form method="post" action="<?= $url ?>" class="form-grid" onsubmit="return confirm('¿Descartar el conteo #<?= $id ?>? No se corrige nada.')">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="rechazar">
        <label>Motivo <span class="sutil">(opcional)</span><input name="nota" maxlength="255"></label>
        <div><button class="btn link-rojo">Descartar</button></div>
      </form>
    </details>
  <?php endif; ?>
<?php elseif ($aprobar): ?>
  <section class="tarjeta accion-venta">
    <div><strong>Aprobar el conteo</strong>
      <div class="sutil">Cada renglón con diferencia crea un ajuste con el motivo "Conteo físico #<?= $id ?>". Marca "No aplicar" en los que quieras volver a contar.</div></div>
    <button class="btn btn-primario" form="form-aprobar" onclick="return confirm('¿Aprobar y corregir las existencias?')">Aprobar y corregir</button>
  </section>
  <details class="zona-peligro">
    <summary>Rechazar todo el conteo</summary>
    <form method="post" action="<?= $url ?>" class="form-grid">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="rechazar">
      <label>Motivo <span class="rojo">*</span><input name="nota" maxlength="255" required placeholder="Ej. hay que volver a contar el anaquel"></label>
      <div><button class="btn link-rojo">Rechazar sin corregir nada</button></div>
    </form>
  </details>
<?php elseif ($estado === 'enviado'): ?>
  <div class="aviso aviso-aviso">Pendiente de que un administrador lo apruebe.</div>
<?php endif; ?>

<div id="elegir" class="modal" hidden>
  <div class="modal-caja">
    <h2 id="elegir-titulo">Elige el producto</h2>
    <div id="elegir-lista"></div>
    <button type="button" class="btn" id="elegir-cancelar">Cancelar</button>
  </div>
</div>
<?php if ($abierto): ?><script src="assets/conteo.js?v=1" defer></script><?php endif; ?>
