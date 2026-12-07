<?php
/** Listas: lo que se elige al capturar sin teclearlo. Pestañas por GET (?tab=). */
$es_ubic = $tab === 'ubicacion';
$singular = $es_ubic ? 'ubicación' : mb_strtolower(GRUPOS_CATALOGO[$tab][0]);
$es_marca = $tab === 'marca';
$es_sub = $tab === 'submarca';
$marca_get = entero($_GET['marca'] ?? 0);
$extra_col = $es_marca || $es_sub ? 1 : 0;
?>
<h1>Listas</h1>
<p class="sutil">Lo que se elige al capturar, sin tener que teclearlo. Lo que ya se usa no se borra: se desactiva y deja de salir al capturar, pero se conserva en los productos y en el historial.</p>

<nav class="pestanas" aria-label="Listas">
  <?php foreach (PESTANAS_LISTAS as $k => $t): ?>
    <a href="?p=listas&amp;tab=<?= $k ?>" class="pestana <?= $tab === $k ? 'activa' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?></a>
  <?php endforeach; ?>
</nav>

<section class="tarjeta">
  <h2>Agregar <?= e($singular) ?></h2>
  <form method="post" action="?p=listas&amp;tab=<?= e($tab) ?>" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar">
    <?php if ($es_ubic): ?>
      <label>Piso <input name="piso" required maxlength="40" placeholder="Piso 1" list="lista-pisos"></label>
      <datalist id="lista-pisos"><?php foreach ($pisos as $piso): ?><option value="<?= e($piso) ?>"><?php endforeach; ?></datalist>
      <label>Anaquel o sección <input name="seccion" maxlength="40" placeholder="A1 (opcional)"></label>
    <?php else: ?>
      <?php if ($es_sub): ?>
        <label>Marca <select name="padre_id" required><option value="">Elige la marca</option><?php foreach ($marcas as $mid => $mt): ?><option value="<?= (int)$mid ?>" <?= $marca_get === (int)$mid ? 'selected' : '' ?>><?= e($mt) ?></option><?php endforeach; ?></select></label>
      <?php endif; ?>
      <label class="campo-crece"><?= e(GRUPOS_CATALOGO[$tab][0]) ?> <input name="valor" required maxlength="100" placeholder="Nombre"></label>
    <?php endif; ?>
    <button class="btn btn-primario">Agregar</button>
  </form>
</section>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="listas"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <input type="search" name="q" value="<?= e(is_scalar($_GET['q'] ?? null) ? $_GET['q'] : '') ?>" placeholder="Buscar en <?= e(mb_strtolower(PESTANAS_LISTAS[$tab])) ?>">
    <?php if ($es_sub): ?>
      <select name="marca" aria-label="Marca" onchange="this.form.submit()"><option value="">Todas las marcas</option>
        <?php foreach ($marcas as $mid => $mt): ?><option value="<?= (int)$mid ?>" <?= $marca_get === (int)$mid ? 'selected' : '' ?>><?= e($mt) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <button class="btn">Buscar</button>
  </form>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr>
    <?php if ($es_ubic): ?><th>Piso</th><th>Anaquel o sección</th><?php else: ?><th><?= e(GRUPOS_CATALOGO[$tab][0]) ?></th><?php endif; ?>
    <?php if ($es_sub): ?><th>Marca</th><?php elseif ($es_marca): ?><th class="num">Submarcas</th><?php endif; ?>
    <th class="num">Productos</th><th>Estado</th><th></th>
  </tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="<?= ($es_ubic ? 5 : 4) + $extra_col ?>"><?php parcial('vacio', ['titulo' => 'Sin registros.', 'texto' => 'Agrega el primero con el formulario de arriba.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r): $id = (int)$r['id']; $en_edicion = $editar === $id; ?>
    <tr class="<?= $r['activo'] ? '' : 'fila-inactiva' ?>">
      <?php if ($en_edicion): ?>
        <td colspan="<?= $es_ubic ? 2 : 1 ?>" class="celda-principal">
          <form method="post" action="?p=listas&amp;tab=<?= e($tab) ?>" class="fila-form sin-margen" id="editar-<?= $id ?>">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="renombrar"><input type="hidden" name="id" value="<?= $id ?>">
            <?php if ($es_ubic): ?>
              <input name="piso" value="<?= e($r['piso']) ?>" required maxlength="40" aria-label="Piso" autofocus>
              <input name="seccion" value="<?= e($r['seccion']) ?>" maxlength="40" aria-label="Anaquel o sección">
            <?php else: ?>
              <input name="valor" value="<?= e($r['valor']) ?>" required maxlength="100" aria-label="Nombre" autofocus>
            <?php endif; ?>
            <button class="btn btn-primario btn-chico">Guardar</button>
            <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => null])) ?>">Cancelar</a>
          </form>
        </td>
      <?php elseif ($es_ubic): ?>
        <td data-etiqueta="Piso" class="celda-principal"><strong><?= e($r['piso']) ?></strong></td>
        <td data-etiqueta="Sección"><?= $r['seccion'] !== '' ? e($r['seccion']) : '<span class="sutil">—</span>' ?></td>
      <?php else: ?>
        <td data-etiqueta="Nombre" class="celda-principal"><strong><?= e($r['valor']) ?></strong></td>
      <?php endif; ?>
      <?php if ($es_sub): ?>
        <td data-etiqueta="Marca">
          <form method="post" action="?p=listas&amp;tab=submarca" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="mover"><input type="hidden" name="id" value="<?= $id ?>">
            <select name="padre_id" aria-label="Marca de <?= e($r['valor']) ?>" onchange="if (confirm('¿Pasar la submarca a otra marca? Sus productos se van con ella.')) this.form.submit(); else this.value = this.dataset.antes;" data-antes="<?= (int)$r['padre_id'] ?>">
              <?php foreach ($marcas as $mid => $mt): ?><option value="<?= (int)$mid ?>" <?= (int)$r['padre_id'] === (int)$mid ? 'selected' : '' ?>><?= e($mt) ?></option><?php endforeach; ?>
            </select><noscript><button class="btn btn-chico">Mover</button></noscript>
          </form>
        </td>
      <?php elseif ($es_marca): ?>
        <td data-etiqueta="Submarcas" class="num"><a href="?p=listas&amp;tab=submarca&amp;marca=<?= $id ?>"><?= (int)$r['submarcas'] ?></a></td>
      <?php endif; ?>
      <td data-etiqueta="Productos" class="num">
        <?php if ((int)$r['usos'] > 0): ?>
          <a href="?p=inventario&amp;<?= $es_ubic ? 'ubicacion' : e($tab) ?>=<?= $id ?>"><?= (int)$r['usos'] ?></a>
        <?php else: ?>0<?php endif; ?>
      </td>
      <td data-etiqueta="Estado"><?= $r['activo'] ? 'Activo' : '<span class="chip chip-mini">Desactivado</span>' ?></td>
      <td class="der celda-accion acciones-fila">
        <?php if (!$en_edicion): ?>
          <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => $id])) ?>" aria-label="Editar">✎ Editar</a>
          <form method="post" action="?p=listas&amp;tab=<?= e($tab) ?>" class="en-linea">
            <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="accion" value="<?= $r['activo'] ? 'desactivar' : 'activar' ?>">
            <button class="btn btn-chico"><?= $r['activo'] ? 'Desactivar' : 'Reactivar' ?></button>
          </form>
          <?php if ((int)$r['usos'] === 0): ?>
            <form method="post" action="?p=listas&amp;tab=<?= e($tab) ?>" class="en-linea" onsubmit="return confirm('¿Borrar? Nadie lo usa todavía.')">
              <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="accion" value="borrar">
              <button class="link-rojo">Borrar</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
