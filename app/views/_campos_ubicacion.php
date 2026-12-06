<?php
/**
 * Piso + Anaquel o sección. El select de piso solo filtra; lo que se guarda es ubicacion_id.
 *   $ubicaciones (lista_ubicaciones()), $pisos, $piso_sel, $ubic_sel, $deshabilitado (bool)
 */
$deshabilitado = !empty($deshabilitado);
?>
<div class="campos-ubicacion campo-ancho" data-ubicacion>
  <label>Piso
    <select data-piso <?= $deshabilitado ? 'disabled' : '' ?>>
      <option value="">Todos los pisos</option>
      <?php foreach ($pisos as $piso): ?>
        <option value="<?= e($piso) ?>" <?= $piso_sel === $piso ? 'selected' : '' ?>><?= e($piso) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Anaquel o sección
    <select name="ubicacion_id" <?= $deshabilitado ? 'disabled' : '' ?>>
      <option value="">Sin ubicación</option>
      <?php foreach ($ubicaciones as $u): ?>
        <option value="<?= (int)$u['id'] ?>" data-piso="<?= e($u['piso']) ?>" <?= (int)$u['id'] === (int)$ubic_sel ? 'selected' : '' ?>>
          <?= e(texto_ubicacion($u['piso'], $u['seccion'] !== '' ? $u['seccion'] : 'sin sección')) ?><?= $u['activo'] ? '' : ' (desactivada)' ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if (!$ubicaciones): ?>
    <small class="ayuda campo-ancho">Todavía no hay ubicaciones. <?= puede('listas') ? '<a href="?p=listas&amp;tab=ubicacion">Agrégalas en Listas</a>.' : 'Pide a Compras o a un administrador que las agregue en Listas.' ?></small>
  <?php endif; ?>
</div>
