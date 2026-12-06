<?php
/** Estado vacío. Opcionales: $titulo, $texto. */
?>
<div class="vacio">
  <strong><?= e($titulo ?? 'Sin movimientos.') ?></strong>
  <span><?= e($texto ?? 'Todavía no hay registros.') ?></span>
</div>
