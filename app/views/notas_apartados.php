<?php
/** Apartados abiertos: notas con anticipo que esperan el producto y/o la liquidación para surtirse. */
$por_liquidar = array_sum(array_map(fn($a) => $a['totales']['saldo'], $apartados));
$listos = count(array_filter($apartados, fn($a) => $a['llego']));
?>
<div class="titulo-fila">
  <h1>Notas de venta</h1>
  <div class="acciones">
    <a class="btn btn-primario" href="?p=nota_nueva">+ Nueva nota</a>
  </div>
</div>
<nav class="pestanas" aria-label="Notas de venta">
  <a href="?p=notas" class="pestana">Notas</a>
  <a href="?p=notas&amp;tab=apartados" class="pestana activa" aria-current="page">Apartados</a>
  <a href="?p=notas&amp;tab=resumen" class="pestana">Resumen</a>
</nav>
<p class="sutil">Notas marcadas como apartado que todavía no salen de bodega. Las piezas quedan guardadas para el cliente; cuando llega el producto se le avisa, liquida y ya se puede surtir y enviar. Si llega menos de lo que se espera, le toca primero a la venta que entró antes (por eso van en orden de entrada).</p>

<div class="cifras cifras-chicas">
  <div class="cifra"><span class="num"><?= count($apartados) ?></span><span>Apartados</span></div>
  <div class="cifra"><span class="num"><?= $listos ?></span><span>Ya llegó el producto</span></div>
  <div class="cifra"><span class="num"><?= e(texto_dinero($por_liquidar)) ?></span><span>Por liquidar</span></div>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Folio</th><th>Cliente</th><th>Productos</th><th>Producto</th><th class="num">Total</th><th class="num">Pagado</th><th class="num">Saldo</th></tr></thead>
  <tbody>
  <?php if (!$apartados): ?>
    <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'No hay apartados abiertos.', 'texto' => 'Al crear una nota marca "Es apartado" y registra el anticipo.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($apartados as $a): $id = (int)$a['id']; $t = $a['totales']; ?>
    <tr data-href="?p=venta&amp;id=<?= $id ?>">
      <td class="celda-principal"><a href="?p=venta&amp;id=<?= $id ?>" class="mono fuerte"><?= e($a['folio']) ?></a>
        <div class="mov-sub"><?= e(date('d/m/Y', strtotime($a['fecha_venta']))) ?></div></td>
      <td data-etiqueta="Cliente"><?= e($a['cliente'] ?? '—') ?>
        <?php if ($a['telefono']): ?><div class="mov-sub"><a href="tel:<?= e($a['telefono']) ?>"><?= e($a['telefono']) ?></a></div><?php endif; ?>
        <?php if ($a['vendedor']): ?><div class="mov-sub">Vendió: <?= e($a['vendedor']) ?></div><?php endif; ?></td>
      <td data-etiqueta="Productos"><?php foreach ($a['productos'] as $p): ?><div><?= (int)$p['cantidad'] ?> × <?= e($p['nombre']) ?></div><?php endforeach; ?></td>
      <td data-etiqueta="Producto"><?= $a['llego'] ? '<span class="chip chip-mini chip-verde">Ya llegó</span>' : '<span class="chip chip-mini chip-estado-pendiente_surtir">Esperando</span>' ?>
        <?php foreach ($a['sin_turno'] as $f): if ((int)$f['antes'] > 0): ?><div class="mov-sub">Antes: <?= e((string)$f['folios_antes']) ?></div><?php endif; endforeach; ?></td>
      <td data-etiqueta="Total" class="num"><?= e(texto_dinero($t['total'])) ?></td>
      <td data-etiqueta="Pagado" class="num"><?= e(texto_dinero($t['anticipo'])) ?></td>
      <td data-etiqueta="Saldo" class="num fuerte"><?= $t['saldo'] > 0.004 ? e(texto_dinero($t['saldo'])) : '<span class="verde">Liquidado</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
