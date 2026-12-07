<?php
/** Notas de venta: lista con búsqueda y filtros. Cada nota es una venta (su ficha es ?p=venta). */
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
?>
<div class="titulo-fila">
  <h1>Notas de venta</h1>
  <div class="acciones">
    <a class="btn" href="?p=clientes">Clientes</a>
    <a class="btn btn-primario" href="?p=nota_nueva">+ Nueva nota</a>
  </div>
</div>
<nav class="pestanas" aria-label="Notas de venta">
  <a href="?p=notas" class="pestana activa" aria-current="page">Notas</a>
  <a href="?p=notas&amp;tab=apartados" class="pestana">Apartados</a>
  <a href="?p=notas&amp;tab=resumen" class="pestana">Resumen</a>
</nav>
<p class="sutil">Una nota de venta es una venta con cliente y precios: aparta las piezas y pasa por surtir, empacar y entregar como cualquier pedido. Se imprime con el botón "Imprimir nota".</p>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="notas">
    <?php foreach (['estado', 'cliente', 'registro'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Folio, cliente o RFC" autocomplete="off">
  </form>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => $filtros]); ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Folio</th><th>Cliente</th><th>Día</th><th>Estado</th><th class="num">Piezas</th><th class="num">Total</th><th class="num">Saldo</th><th></th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="8"><?php parcial('vacio', ['titulo' => 'Sin notas de venta.', 'texto' => 'Crea la primera con el botón "+ Nueva nota".']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $n): $id = (int)$n['id']; $t = calcular_totales_nota((float)$n['subtotal'], $n); ?>
    <tr data-href="?p=venta&amp;id=<?= $id ?>" class="<?= $n['estado'] === 'cancelada' ? 'fila-inactiva' : '' ?>">
      <td class="celda-principal"><a href="?p=venta&amp;id=<?= $id ?>" class="mono fuerte"><?= e($n['folio']) ?></a>
        <?php if ($n['condiciones']): ?><div class="mov-sub"><?= e($n['condiciones']) ?></div><?php endif; ?></td>
      <td data-etiqueta="Cliente"><?= e($n['cliente'] ?? '—') ?><?php if ($n['vendedor']): ?><div class="mov-sub">Vendió: <?= e($n['vendedor']) ?></div><?php endif; ?>
        <div class="mov-sub">Registró: <?= e($n['registro'] ?? '—') ?><?php if ($n['cancelo']): ?> · <span class="rojo">Canceló: <?= e($n['cancelo']) ?></span><?php endif; ?></div></td>
      <td data-etiqueta="Día"><?= e(date('d/m/Y', strtotime($n['fecha_venta']))) ?></td>
      <td data-etiqueta="Estado"><span class="chip chip-mini chip-estado-<?= e($n['estado']) ?>"><?= e(etiqueta_estado_venta($n['estado'])) ?></span><?php if ($n['es_apartado']): ?> <span class="chip chip-mini chip-apartado">Apartado</span><?php endif; ?></td>
      <td data-etiqueta="Piezas" class="num"><?= (int)$n['piezas'] ?></td>
      <td data-etiqueta="Total" class="num fuerte"><?= e(texto_dinero($t['total'])) ?></td>
      <td data-etiqueta="Saldo" class="num"><?= $t['saldo'] > 0 ? e(texto_dinero($t['saldo'])) : '<span class="verde">Pagada</span>' ?></td>
      <td class="der celda-accion"><a class="btn btn-chico" href="?p=nota_venta&amp;id=<?= $id ?>" target="_blank">Imprimir nota</a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
