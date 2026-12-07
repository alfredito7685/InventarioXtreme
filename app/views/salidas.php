<?php
/** Pedidos (antes Salidas): ventas por etapa, con buscador, filtros y tarjetas. */
$puede_empacar = puede('ventas_empacar_despachar') && $estado === 'surtida';
$vacios = [
    'pendiente_surtir' => ['Nada por surtir.', 'Cuando se registre una venta aparecerá aquí para surtirla escaneando sus piezas.'],
    'surtida' => ['Nada por empacar.', 'Aquí aparecen los pedidos ya surtidos (escaneados) que falta empacar.'],
    'empacada' => ['Nada por entregar.', 'Aquí aparecen los pedidos empacados que falta entregar a paquetería.'],
    'despachada' => ['Sin pedidos entregados.', 'Aquí aparecen los pedidos que ya se entregaron a paquetería.'],
    'cancelada' => ['Sin pedidos cancelados.', 'Los pedidos cancelados se quedan aquí como registro; nada se borra.'],
];
?>
<div class="titulo-fila">
  <h1>Pedidos</h1>
  <div class="acciones">
    <a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null])) ?>">Exportar CSV</a>
    <?php if (puede('ventas_registrar')): ?><a class="btn btn-primario" href="?p=venta_nueva">+ Registrar venta</a><?php endif; ?>
  </div>
</div>
<p class="sutil">Cada pedido pasa por: <strong>Por surtir</strong> (escanear sus piezas) → <strong>Por empacar</strong> → <strong>Por entregar</strong> (a paquetería) → <strong>Entregado</strong>.</p>

<?php if (!puede('dashboard') && guia_visible()): ?>
  <div class="aviso aviso-ok guia-aviso">
    <strong>¿Primera vez?</strong> La <a href="?p=guia">guía de inicio</a> explica en 4 pasos cómo surtir, empacar y entregar pedidos, y el conteo físico.
    <form method="post" action="?p=guia" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="ocultar"><button class="link">No volver a mostrar</button></form>
  </div>
<?php endif; ?>
<nav class="pestanas" aria-label="Estado de las ventas">
  <?php foreach (PESTANAS_VENTAS as $k => $t): ?>
    <a href="<?= e(url_pagina(['estado' => $k, 'pag' => null])) ?>" class="pestana <?= $estado === $k ? 'activa' : '' ?>">
      <?= e($t) ?><?php if (!empty($contadores[$k])): ?> <span class="chip-rojo"><?= (int)$contadores[$k] ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</nav>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => ['estado', 'canal', 'cuenta_ml', 'vendedor', 'surtidor', 'desde', 'hasta'],
      'placeholder' => 'Folio, número de venta o producto']); ?>
  <?php parcial('filtros', ['conservar' => ['estado', 'q'], 'filtros' => $filtros]); ?>
</div>

<form method="post" id="form-masivo">
  <?= campo_csrf() ?>
  <?php if ($puede_empacar && $pg['filas']): ?>
    <div class="barra-masiva">
      <label class="check"><input type="checkbox" data-todos="ids[]"> Seleccionar todas</label>
      <button class="btn">Marcar empacados</button>
    </div>
  <?php endif; ?>

  <?php if (!$pg['filas']): ?>
    <div class="tarjeta"><?php parcial('vacio', ['titulo' => $vacios[$estado][0], 'texto' => $vacios[$estado][1]]); ?></div>
  <?php endif; ?>

  <div class="lista-ventas">
  <?php foreach ($pg['filas'] as $v): $vid = (int)$v['id']; $renglones = $partidas[$vid] ?? []; ?>
    <article class="tarjeta-venta estado-<?= e($v['estado']) ?>">
      <?php if ($puede_empacar): ?>
        <label class="check marca-venta" aria-label="Seleccionar <?= e($v['folio']) ?>"><input type="checkbox" name="ids[]" value="<?= $vid ?>"></label>
      <?php endif; ?>
      <a class="tarjeta-venta-liga" href="?p=venta&amp;id=<?= $vid ?>">
        <div class="tv-cabeza">
          <strong class="mono"><?= e($v['folio']) ?></strong>
          <span class="chip chip-mini chip-estado-<?= e($v['estado']) ?>"><?= e(etiqueta_estado_venta($v['estado'])) ?></span>
          <?php if ($v['requiere_revision']): ?><span class="chip chip-mini chip-rojo">Revisar</span><?php endif; ?>
          <?php if ($v['rebasa_disponible'] && $v['estado'] === 'pendiente_surtir'): ?><span class="chip chip-mini chip-aviso">Pedía más de lo disponible</span><?php endif; ?>
          <?php if ($v['surtida_incompleta']): ?><span class="chip chip-mini chip-aviso">Surtida incompleta</span><?php endif; ?>
          <?php if ($v['es_full']): ?><span class="chip chip-mini">Full</span><?php endif; ?>
          <?php if (!empty($v['es_apartado']) && $v['estado'] === 'pendiente_surtir'): ?><span class="chip chip-mini chip-apartado">Apartado</span><?php endif; ?>
          <?php if ($v['origen'] !== 'manual'): ?><span class="chip chip-mini">Entró sola</span><?php endif; ?>
          <span class="tv-piezas"><?= array_sum(array_map(fn($r) => (int)$r['cantidad'], $renglones)) ?> pz</span>
        </div>
        <div class="sutil"><?= e(texto_canal_venta($v)) ?><?= $v['ml_pack_id'] && (string)$v['ml_pack_id'] !== (string)$v['numero_venta'] ? ' · carrito ' . e((string)$v['ml_pack_id']) : '' ?></div>
        <?php if ($v['fecha_limite_despacho'] && in_array($v['estado'], ['pendiente_surtir', 'surtida', 'empacada'], true)): $vence = strtotime($v['fecha_limite_despacho']); ?>
          <div class="<?= $vence < time() ? 'rojo fuerte' : ($vence < time() + 4 * 3600 ? 'fuerte' : 'sutil') ?>">Entregar antes de: <?= e(fecha_corta($v['fecha_limite_despacho'])) ?><?= $vence < time() ? ' (vencida)' : '' ?></div>
        <?php endif; ?>
        <ul class="tv-renglones">
          <?php foreach (array_slice($renglones, 0, 4) as $r): ?>
            <li><?= (int)$r['cantidad'] ?> × <?= e($r['nombre'] ?? ('SKU ' . $r['sku_externo'] . ' (sin ligar)')) ?></li>
          <?php endforeach; ?>
          <?php if (count($renglones) > 4): ?><li class="sutil">y <?= count($renglones) - 4 ?> productos más</li><?php endif; ?>
        </ul>
        <div class="tv-pie sutil">
          <?php if ($v['surtidor']): ?><span>Saca: <?= e($v['surtidor']) ?></span><?php endif; ?>
          <?php if ($v['vendedor']): ?><span>Vendió: <?= e($v['vendedor']) ?></span><?php endif; ?>
          <span><?= e(fecha_corta($v['creado'])) ?></span>
        </div>
      </a>
    </article>
  <?php endforeach; ?>
  </div>
</form>
<?php parcial('paginacion', ['pg' => $pg]); ?>
