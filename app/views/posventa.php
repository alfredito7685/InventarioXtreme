<?php
/** Reclamos y devoluciones de Mercado Libre (Fase C), de todas las cuentas. */
/** [texto, clase] del estado de una devolución: falta la bodega, falta ML o ya quedó. */
$estado_dev = function (array $x): array {
    if (!$x['revisado'] && !$x['revisado_ml']) return ['Por revisar', 'chip-aviso'];
    if (!$x['revisado_ml']) return $x['error_ml'] ? ['ML no la aceptó', 'chip-rojo'] : ['Falta mandarla a ML', 'chip-aviso'];
    if (!$x['revisado']) return ['Falta la bodega', 'chip-aviso'];
    return $x['revision'] === 'ok' ? ['Llegó bien', 'verde'] : ['Con falla', 'chip-rojo'];
};
?>
<div class="titulo-fila"><h1>Reclamos y devoluciones</h1></div>
<p class="sutil">Llegan solos de las cuentas de Mercado Libre. Cuando una devolución llegue a la bodega, ábrela: se le dice a Mercado Libre si llegó bien o con falla (con su motivo y fotos) y, aparte, si vuelve al stock o es merma.</p>

<nav class="pestanas" aria-label="Posventa">
  <a href="?p=posventa" class="pestana <?= $tab === 'reclamos' ? 'activa' : '' ?>">Reclamos abiertos <?php if ($n['reclamos']): ?><b class="globo"><?= $n['reclamos'] ?></b><?php endif; ?></a>
  <a href="?p=posventa&amp;tab=devoluciones" class="pestana <?= $tab === 'devoluciones' ? 'activa' : '' ?>">Devoluciones por revisar <?php if ($n['devoluciones']): ?><b class="globo"><?= $n['devoluciones'] ?></b><?php endif; ?></a>
</nav>

<form method="get" class="barra-herramientas">
  <input type="hidden" name="p" value="posventa"><input type="hidden" name="tab" value="<?= e($tab) ?>">
  <label>Cuenta
    <select name="cuenta" onchange="this.form.submit()">
      <option value="0">Todas</option>
      <?php foreach ($cuentas as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $cuenta ? 'selected' : '' ?>><?= e($c['alias']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Mostrar
    <select name="estado" onchange="this.form.submit()">
      <?php if ($tab === 'reclamos'): ?>
        <option value="opened">Solo abiertos</option><option value="todos" <?= ($_GET['estado'] ?? '') === 'todos' ? 'selected' : '' ?>>Todos</option>
      <?php else: ?>
        <option value="pendiente">Solo por revisar</option><option value="todas" <?= ($_GET['estado'] ?? '') === 'todas' ? 'selected' : '' ?>>Todas</option>
      <?php endif; ?>
    </select>
  </label>
</form>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
<?php if ($tab === 'reclamos'): ?>
  <thead><tr><th>Reclamo</th><th>Cuenta</th><th>Pedido</th><th>Motivo</th><th>Etapa</th><th>Qué espera ML</th><th>Actualizado</th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?><tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Sin reclamos abiertos.', 'texto' => 'Cuando un comprador abra un reclamo en cualquier cuenta aparecerá aquí.']); ?></td></tr><?php endif; ?>
  <?php foreach ($pg['filas'] as $x): ?>
    <tr class="<?= $x['estado'] === 'opened' ? '' : 'fila-inactiva' ?>">
      <td class="celda-principal"><strong class="mono"><?= e((string)$x['claim_id']) ?></strong><div class="mov-sub"><?= e((string)$x['tipo']) ?> · <?= $x['estado'] === 'opened' ? 'abierto' : 'cerrado' ?></div></td>
      <td data-etiqueta="Cuenta"><?= e($x['cuenta']) ?></td>
      <td data-etiqueta="Pedido"><?= $x['venta_id'] ? '<a href="?p=venta&amp;id=' . (int)$x['venta_id'] . '" class="mono">' . e($x['folio']) . '</a>' : e((string)$x['recurso_id']) ?></td>
      <td data-etiqueta="Motivo"><?= e(ucfirst(texto_motivo_reclamo((string)$x['motivo']))) ?></td>
      <td data-etiqueta="Etapa"><?= e((string)$x['etapa']) ?></td>
      <td data-etiqueta="Qué espera ML"><?= $x['accion_pendiente'] ? e(str_replace('_', ' ', $x['accion_pendiente'])) : '—' ?></td>
      <td data-etiqueta="Actualizado"><?= $x['actualizado_ml'] ? e(hace_tiempo($x['actualizado_ml'])) : '—' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
<?php else: ?>
  <thead><tr><th>Devolución</th><th>Cuenta</th><th>Pedido</th><th>Envío de regreso</th><th>Costo</th><th>Revisión</th><th></th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?><tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Nada por revisar.', 'texto' => 'Aquí aparecen las devoluciones que vienen en camino o ya llegaron a la bodega.']); ?></td></tr><?php endif; ?>
  <?php foreach ($pg['filas'] as $x): [$txt, $cls] = $estado_dev($x); $pend = !$x['revisado'] || !$x['revisado_ml']; ?>
    <tr>
      <td class="celda-principal"><strong class="mono"><?= e((string)$x['return_id']) ?></strong><div class="mov-sub"><?= e((string)$x['estado']) ?></div></td>
      <td data-etiqueta="Cuenta"><?= e($x['cuenta']) ?></td>
      <td data-etiqueta="Pedido"><?= $x['venta_id'] ? '<a href="?p=venta&amp;id=' . (int)$x['venta_id'] . '" class="mono">' . e($x['folio']) . '</a>' : '—' ?></td>
      <td data-etiqueta="Envío de regreso"><?= e((string)($x['estado_envio'] ?? '—')) ?><?= $x['guia'] ? '<div class="mov-sub mono">' . e($x['guia']) . '</div>' : '' ?></td>
      <td data-etiqueta="Costo" class="num"><?= $x['costo'] !== null && puede('costos') ? e(texto_dinero($x['costo'])) : '—' ?></td>
      <td data-etiqueta="Revisión"><span class="chip chip-mini <?= $cls ?>" <?= $x['error_ml'] ? 'title="' . e($x['error_ml']) . '"' : '' ?>><?= e($txt) ?></span></td>
      <td><a class="btn btn-chico <?= $pend ? 'btn-primario' : '' ?>" href="?p=posventa&amp;tab=devoluciones&amp;id=<?= (int)$x['id'] ?>"><?= $pend ? 'Revisar' : 'Ver' ?></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
<?php endif; ?>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
