<?php
/** Seguridad (5.11): sesiones abiertas y bitácora. */
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
?>
<div class="titulo-fila">
  <h1>Seguridad</h1>
  <?php if ($pestana === 'bitacora'): ?>
    <div class="acciones"><a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null])) ?>">Exportar CSV</a></div>
  <?php endif; ?>
</div>
<p class="sutil">Quién tiene el sistema abierto ahora y el registro de accesos y cambios: cada acción queda con el nombre del usuario que la hizo. Lo ven solo los administradores.</p>

<nav class="pestanas" aria-label="Secciones de seguridad">
  <a href="?p=seguridad" class="pestana <?= $pestana === 'sesiones' ? 'activa' : '' ?>">Sesiones abiertas<?php if ($pestana === 'sesiones'): ?> <span class="chip chip-mini"><?= count($sesiones) ?></span><?php endif; ?></a>
  <a href="?p=seguridad&amp;pestana=usuarios" class="pestana <?= $pestana === 'usuarios' ? 'activa' : '' ?>">Por usuario</a>
  <a href="?p=seguridad&amp;pestana=bitacora" class="pestana <?= $pestana === 'bitacora' ? 'activa' : '' ?>">Bitácora</a>
</nav>

<?php if ($pestana === 'sesiones'): ?>
  <p class="sutil"><?= e(texto_duracion_sesion()) ?></p>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Quién</th><th>Tipo</th><th>Dispositivo</th><th>Entró</th><th>Último uso</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($sesiones as $s): $esta = hash_equals($s['id'], (string)$actual); ?>
      <tr>
        <td class="celda-principal"><?= e($s['nombre']) ?><?php if ($esta): ?> <span class="chip chip-mini esta-pantalla">esta pantalla</span><?php endif; ?>
          <?php if ($s['email']): ?><div class="mov-sub"><?= e($s['email']) ?></div><?php endif; ?></td>
        <td data-etiqueta="Tipo"><?= e(NOMBRES_ROL[$s['rol']] ?? $s['rol']) ?></td>
        <td data-etiqueta="Dispositivo"><?= e(describir_agente($s['agente'])) ?><div class="mov-sub mono"><?= e($s['ip']) ?></div></td>
        <td data-etiqueta="Entró"><?= e(fecha_corta($s['creada'])) ?></td>
        <td data-etiqueta="Último uso"><?= e(hace_tiempo($s['ultimo_uso'])) ?></td>
        <td class="der celda-accion"><?php if (!$esta): ?>
          <form method="post" onsubmit="return confirm('¿Cerrar la sesión de <?= e(addslashes($s['nombre'])) ?>? Esa pantalla regresará a la entrada.')">
            <?= campo_csrf() ?><input type="hidden" name="sesion" value="<?= e($s['id']) ?>">
            <button class="btn btn-chico">Cerrar sesión</button>
          </form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

<?php elseif ($pestana === 'usuarios'): ?>
  <form method="get" class="barra-herramientas form-periodo">
    <input type="hidden" name="p" value="seguridad"><input type="hidden" name="pestana" value="usuarios">
    <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>" max="<?= date('Y-m-d') ?>"></label>
    <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>" max="<?= date('Y-m-d') ?>"></label>
    <button class="btn">Ver</button>
  </form>
  <?php if (!empty($nuevas)): ?><p class="aviso aviso-ok">Desde tu última revisión: <?= array_sum($nuevas) ?> acciones nuevas de <?= count($nuevas) ?> <?= count($nuevas) === 1 ? 'persona' : 'personas' ?> (marcadas con la viñeta). Ya quedan como vistas.</p><?php endif; ?>
  <p class="sutil">Cuántas acciones hizo cada usuario en el periodo. Toca un usuario o un número para ver el detalle en la bitácora.</p>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Usuario</th><?php foreach (array_keys(ACTIVIDAD_COLUMNAS) as $col): ?><th class="num"><?= e($col) ?></th><?php endforeach; ?><th class="num">Total</th><th>Última acción</th></tr></thead>
    <tbody>
    <?php if (!$actividad): ?><tr class="fila-vacia"><td colspan="<?= count(ACTIVIDAD_COLUMNAS) + 3 ?>"><span class="sutil">Nadie hizo nada en este periodo.</span></td></tr><?php endif; ?>
    <?php foreach ($actividad as $a):
        $url_u = '?p=seguridad&amp;pestana=bitacora&amp;usuario=' . $a['id'] . '&amp;desde=' . e($desde) . '&amp;hasta=' . e($hasta); ?>
      <tr class="<?= $a['activo'] ? '' : 'fila-inactiva' ?>">
        <td class="celda-principal"><a href="<?= $url_u ?>" class="fuerte"><?= e($a['nombre']) ?></a><?php if (!empty($nuevas[$a['id']])): ?> <b class="globo globo-punto" title="Acciones nuevas desde tu última revisión"><?= (int)$nuevas[$a['id']] ?> nuevas</b><?php endif; ?><div class="mov-sub"><?= e(NOMBRES_ROL[$a['rol']] ?? $a['rol']) ?><?= $a['activo'] ? '' : ' · inactivo' ?></div></td>
        <?php foreach (ACTIVIDAD_COLUMNAS as $col => $tipos): $n = $a['col'][$col]; ?>
          <td data-etiqueta="<?= e($col) ?>" class="num"><?php if ($n && count($tipos) === 1): ?><a href="<?= $url_u ?>&amp;tipo=<?= e($tipos[0]) ?>"><?= $n ?></a><?php else: ?><?= $n ?: '<span class="sutil">0</span>' ?><?php endif; ?></td>
        <?php endforeach; ?>
        <td data-etiqueta="Total" class="num fuerte"><?= (int)$a['total'] ?></td>
        <td data-etiqueta="Última acción"><?= e(hace_tiempo($a['ultima'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

<?php else: ?>
  <div class="barra-herramientas">
    <form method="get" class="buscador-escaneo" role="search">
      <input type="hidden" name="p" value="seguridad"><input type="hidden" name="pestana" value="bitacora">
      <?php foreach (['desde', 'hasta', 'tipo', 'usuario'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
        <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
      <?php endforeach; ?>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Busca por nombre o texto" autocomplete="off">
    </form>
    <?php parcial('filtros', ['conservar' => ['pestana', 'q'], 'filtros' => $filtros]); ?>
  </div>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Fecha y hora</th><th>Tipo</th><th>Quién</th><th>Detalle</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="4"><?php parcial('vacio', ['titulo' => 'Sin registros en este periodo.', 'texto' => 'Cambia las fechas o quita los filtros.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $b): ?>
      <tr>
        <td class="celda-principal mono"><?= e(date('d/m/y H:i:s', strtotime($b['creado']))) ?></td>
        <td data-etiqueta="Tipo" class="tipo-bitacora"><?= e(TIPOS_BITACORA[$b['tipo']] ?? $b['tipo']) ?></td>
        <td data-etiqueta="Quién"><?php if ($b['usuario_id']): ?><a href="<?= e(url_pagina(['usuario' => (string)$b['usuario_id'], 'pag' => null])) ?>" title="Ver solo lo de este usuario"><?= e($b['nombre'] ?? '—') ?></a><?php else: ?>—<?php endif; ?><?php if ($b['ip']): ?><div class="mov-sub mono"><?= e($b['ip']) ?></div><?php endif; ?></td>
        <td class="bitacora-detalle"><?= e($b['detalle']) ?><?php if ($liga = liga_entidad_bitacora($b['entidad'], $b['entidad_id'])): ?> <a href="<?= e($liga) ?>" class="link">Ver</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>
<?php endif; ?>
