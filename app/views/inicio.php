<?php
/**
 * Panel en dos pestañas: "Hoy" (lo que hay que hacer: pedidos por etapa, por resurtir, Full) y
 * "Reportes" (lo que hay que analizar: periodo, cifras, gráfica y rankings). $tab: 'hoy' o 'reportes'.
 */
$n = fn($x) => number_format((int)$x);
$url_periodo = fn(array $c) => e(url_pagina($c + ['csv' => null]));
$en_proceso = $etapas['pendiente_surtir'] + $etapas['surtida'] + $etapas['empacada'];
$barra = function (int $valor, int $max) { return $max > 0 ? max(2, (int)round($valor * 100 / $max)) : 0; };
?>
<div class="titulo-fila">
  <h1><?= e($saludo) ?></h1>
  <?php if ($completo && $tab === 'reportes'): ?><div class="acciones"><a class="btn" href="<?= $url_periodo(['csv' => '1']) ?>">Exportar CSV</a></div><?php endif; ?>
</div>
<?php if ($guia_visible): ?>
  <div class="aviso aviso-ok guia-aviso">
    <strong>¿Primera vez?</strong> La <a href="?p=guia">guía de inicio</a> explica en pocos pasos cómo usar cada parte según tu rol.
    <form method="post" action="?p=guia" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="ocultar"><button class="link">No volver a mostrar</button></form>
  </div>
<?php endif; ?>
<?php if ($completo): ?>
<nav class="pestanas" aria-label="Panel">
  <a href="?p=inicio" class="pestana <?= $tab === 'hoy' ? 'activa' : '' ?>">Hoy · qué hay que hacer</a>
  <a href="?p=inicio&amp;tab=reportes" class="pestana <?= $tab === 'reportes' ? 'activa' : '' ?>">Reportes · qué analizar</a>
</nav>
<?php endif; ?>

<?php if ($tab === 'hoy'): ?>


<section class="cifras cifras-estado">
  <a class="cifra" href="?p=salidas&amp;estado=pendiente_surtir"><span class="num"><?= $n($etapas['pendiente_surtir']) ?></span><span><strong>Por surtir</strong><br><small>falta escanear sus piezas</small></span></a>
  <a class="cifra" href="?p=salidas&amp;estado=surtida"><span class="num"><?= $n($etapas['surtida']) ?></span><span><strong>Por empacar</strong><br><small>ya surtidos, falta empacarlos</small></span></a>
  <a class="cifra" href="?p=salidas&amp;estado=empacada"><span class="num"><?= $n($etapas['empacada']) ?></span><span><strong>Por entregar</strong><br><small>empacados, falta entregarlos a paquetería</small></span></a>
  <?php if (!empty($por_vencer)): ?>
    <a class="cifra cifra-rojo" href="?p=salidas&amp;estado=pendiente_surtir"><span class="num"><?= $n($por_vencer) ?></span><span><strong>Por vencer</strong><br><small>deben entregarse en menos de 4 h</small></span></a>
  <?php endif; ?>
  <a class="cifra <?= $resurtir ? 'cifra-aviso' : '' ?>" href="?p=resurtir"><span class="num"><?= $n($resurtir) ?></span><span><strong>Por resurtir</strong><br><small>productos en su mínimo</small></span></a>
</section>

<?php if (!empty($full['hay'])): ?>
<section class="cifras cifras-estado" aria-label="Mercado Libre Full">
  <a class="cifra" href="?p=full&amp;tab=cobertura&amp;solo=0"><span class="num"><?= $n($full['full']) ?></span><span><strong>En Full</strong><br><small>piezas en los centros de ML</small></span></a>
  <a class="cifra" href="?p=full"><span class="num"><?= $n($full['transito']) ?></span><span><strong>En tránsito</strong><br><small>enviadas, ML aún no las recibe</small></span></a>
  <a class="cifra <?= $full['por_agotarse'] ? 'cifra-aviso' : '' ?>" href="?p=full&amp;tab=cobertura"><span class="num"><?= $n($full['por_agotarse']) ?></span><span><strong>Full por agotarse</strong><br><small>publicaciones a punto de quedarse sin piezas</small></span></a>
</section>
<?php endif; ?>
<?php endif; /* fin de Hoy */ ?>

<?php if ($tab === 'reportes'): ?>
<div class="chips chips-resumen">
  <a class="chip" href="?p=inventario"><strong><?= $n($productos) ?></strong> productos activos</a>
  <a class="chip" href="?p=inventario"><strong><?= $n($piezas) ?></strong> piezas en bodega</a>
  <a class="chip" href="?p=salidas"><strong><?= $n($en_proceso) ?></strong> pedidos en proceso</a>
</div>
<!-- Selector de periodo -->
<nav class="periodo" aria-label="Periodo">
  <div class="periodo-tipos">
    <?php foreach (PERIODOS_PANEL as $k => $t): ?>
      <a class="chip <?= $r['periodo'] === $k ? 'chip-activo' : '' ?>" href="<?= $url_periodo(['periodo' => $k, 'ref' => null]) ?>"><?= e($t) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="periodo-nav">
    <a class="btn btn-chico" href="<?= $url_periodo(['periodo' => $r['periodo'], 'ref' => $r['ref_anterior']]) ?>" aria-label="Periodo anterior">‹</a>
    <strong><?= e($r['etiqueta']) ?></strong>
    <?php if ($r['ref_siguiente']): ?>
      <a class="btn btn-chico" href="<?= $url_periodo(['periodo' => $r['periodo'], 'ref' => $r['ref_siguiente']]) ?>" aria-label="Periodo siguiente">›</a>
    <?php else: ?>
      <span class="btn btn-chico deshabilitado" aria-disabled="true">›</span>
    <?php endif; ?>
  </div>
</nav>

<?php if (!$completo): ?>
  <section class="tarjeta">
    <h2>Tus números · <?= e($r['etiqueta']) ?></h2>
    <?php if ($propios): ?>
      <div class="cifras">
        <div class="cifra"><span class="num"><?= $n($propios['vendio']) ?></span><span>ventas que hiciste</span></div>
        <div class="cifra"><span class="num"><?= $n($propios['surtio']) ?></span><span>ventas que surtiste</span></div>
      </div>
    <?php else: ?>
      <p class="sutil">Tu cuenta no está ligada a un trabajador. Pide a un administrador que la ligue en Listas → Trabajadores.</p>
    <?php endif; ?>
  </section>
<?php else: ?>

<section class="cifras cifras-periodo">
  <?php
  $tarjetas = [
      ['vendidas', 'Piezas vendidas', 'en ' . $n($act['ventas']) . ' ventas'],
      ['entraron', 'Piezas que entraron', ''],
      ['devoluciones', 'Devoluciones', 'piezas que regresaron clientes'],
      ['danados', 'Piezas dañadas', ''],
  ];
  foreach ($tarjetas as [$k, $t, $sub]): $c = $comp[$k]; ?>
    <div class="cifra">
      <span class="num"><?= $n($act[$k]) ?></span>
      <span><strong><?= e($t) ?></strong><?php if ($sub): ?><br><small><?= e($sub) ?></small><?php endif; ?>
        <br><small class="comparacion <?= $c['signo'] > 0 ? 'sube' : ($c['signo'] < 0 ? 'baja' : '') ?>"><?= e($c['texto']) ?></small></span>
    </div>
  <?php endforeach; ?>
  <?php if (!empty($dinero)): ?>
    <?php foreach ([['ventas', 'Ventas en dinero', 'comp_ventas'], ['utilidad', 'Utilidad', 'comp_utilidad']] as [$k, $t, $ck]): $c = $dinero[$ck]; ?>
      <div class="cifra cifra-dinero">
        <span class="num"><?= e(texto_dinero($dinero[$k])) ?></span>
        <span><strong><?= e($t) ?></strong><br><small><?= $k === 'utilidad' ? 'precio − costo × piezas' : 'precio × piezas vendidas' ?></small>
          <br><small class="comparacion <?= $c['signo'] > 0 ? 'sube' : ($c['signo'] < 0 ? 'baja' : '') ?>"><?= e($c['texto']) ?></small></span>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php if (!empty($dinero) && ($dinero['sin_precio'] || $dinero['sin_costo'])): ?>
  <p class="sutil">Sin contar <?= e(implode(' ni ', array_filter([
      $dinero['sin_precio'] ? $n($dinero['sin_precio']) . ' piezas vendidas sin precio' : '',
      $dinero['sin_costo'] ? 'la utilidad de ' . $n($dinero['sin_costo']) . ' piezas sin costo' : '',
  ]))) ?>. Captura el costo y el precio en la ficha de cada producto.</p>
<?php endif; ?>
<p class="sutil">Se surtieron <strong><?= $n($act['salieron']) ?></strong> piezas de pedidos.
  <?php if ($act['salieron'] < $act['vendidas']): ?><span class="rojo">Hay <?= $n($act['vendidas'] - $act['salieron']) ?> piezas vendidas que todavía no se surten: pedidos atrasados.</span><?php endif; ?></p>

<section class="tarjeta">
  <h2>Movimiento del periodo</h2>
  <div class="grafica" id="grafica-movimiento" role="img" aria-label="Piezas vendidas y piezas que entraron en el periodo">
    <script type="application/json"><?= json_encode($serie, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </div>
  <div class="leyenda">
    <span><i class="muestra serie-1"></i> Piezas vendidas</span>
    <span><i class="muestra serie-2"></i> Piezas que entraron</span>
  </div>
  <details class="tabla-datos">
    <summary class="link">Ver como tabla</summary>
    <div class="tabla-scroll"><table class="tabla">
      <thead><tr><th><?= $r['periodo'] === 'dia' ? 'Hora' : 'Día' ?></th><th class="num">Vendidas</th><th class="num">Entraron</th></tr></thead>
      <tbody><?php foreach ($serie as $p): if (!$p['vendidas'] && !$p['entraron']) continue; ?>
        <tr><td><?= e($p['etiqueta']) ?></td><td class="num"><?= $p['vendidas'] ?></td><td class="num"><?= $p['entraron'] ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </details>
  <p class="sutil"><?= $n($act['ventas']) ?> ventas en el periodo ·
    <a href="?p=historial&amp;desde=<?= e($r['inicio']) ?>&amp;hasta=<?= e(date('Y-m-d', strtotime($r['fin'] . ' -1 day'))) ?>">Ver historial</a></p>
</section>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Pedidos por etapa</h2>
    <?php $max = max(1, $etapas['pendiente_surtir'], $etapas['surtida'], $etapas['empacada']); ?>
    <ul class="barras">
      <?php foreach (['pendiente_surtir' => 'Por surtir', 'surtida' => 'Por empacar', 'empacada' => 'Por entregar'] as $k => $t): ?>
        <li><span class="barras-nombre"><?= e($t) ?></span><span class="barras-pista"><span style="width: <?= $barra($etapas[$k], $max) ?>%"></span></span><span class="barras-n"><?= $n($etapas[$k]) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <p class="sutil">Empacados hoy: <strong><?= $n($etapas['empacados_hoy']) ?></strong> · Cancelados en el periodo: <strong><?= $n($etapas['cancelados']) ?></strong> · <a href="?p=salidas">Ver pedidos</a></p>
  </section>

  <section class="tarjeta">
    <h2>Ventas por canal</h2>
    <?php if (!$canales): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas en el periodo.', 'texto' => 'Aquí se reparte lo vendido por canal.']); ?>
    <?php else: ?>
      <div class="dona-caja">
        <div class="grafica-dona" id="grafica-canales" role="img" aria-label="Piezas vendidas por canal">
          <script type="application/json"><?= json_encode(array_map(fn($c) => ['nombre' => $c['nombre'], 'piezas' => (int)$c['piezas'], 'ventas' => (int)$c['ventas']], $canales), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
        </div>
        <ul class="leyenda leyenda-vertical" id="leyenda-canales">
          <?php foreach ($canales as $i => $c): ?>
            <li><i class="muestra serie-<?= min($i + 1, 9) ?>"></i> <?= e($c['nombre']) ?> · <?= $n($c['piezas']) ?> pz · <?= $n($c['ventas']) ?> <?= (int)$c['ventas'] === 1 ? 'venta' : 'ventas' ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php if (!empty($por_cuenta_ml)): ?>
        <h3>Mercado Libre por cuenta</h3>
        <ul class="leyenda leyenda-vertical">
          <?php foreach ($por_cuenta_ml as $c): ?>
            <li><?= e($c['alias']) ?><?= $c['es_full'] ? ' <span class="chip chip-mini">de Full</span>' : '' ?> · <?= $n($c['piezas']) ?> pz · <?= $n($c['ventas']) ?> <?= (int)$c['ventas'] === 1 ? 'venta' : 'ventas' ?></li>
          <?php endforeach; ?>
        </ul>
        <p class="mov-sub">Las ventas de Full no salen de la bodega: cuentan como vendidas, pero no en "piezas que salieron".</p>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (isset($min_surtido) && $min_surtido !== null): ?>
      <p class="sutil">Tiempo promedio entre que entra la venta y se surte: <strong><?= $min_surtido < 120 ? $min_surtido . ' min' : round($min_surtido / 60, 1) . ' h' ?></strong></p>
    <?php endif; ?>
  </section>
</div>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Vendedores del periodo</h2>
    <?php if (!$vendedores): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas en el periodo.', 'texto' => 'Aquí aparece el ranking de quien vendió.']); ?>
    <?php else: $max = max(1, (int)$vendedores[0]['piezas']); ?>
      <ul class="barras">
        <?php foreach ($vendedores as $x): ?>
          <li><span class="barras-nombre"><?= e($x['nombre']) ?></span><span class="barras-pista"><span style="width: <?= $barra((int)$x['piezas'], $max) ?>%"></span></span>
            <span class="barras-n"><?= $n($x['piezas']) ?> pz · <?= $n($x['ventas']) ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="tarjeta">
    <h2>Productos más vendidos</h2>
    <?php if (!$top): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas en el periodo.', 'texto' => 'Aquí aparecen los 5 productos con más piezas vendidas.']); ?>
    <?php else: $max = max(1, (int)$top[0]['piezas']); ?>
      <ul class="barras">
        <?php foreach ($top as $x): ?>
          <li><a class="barras-nombre" href="?p=producto&amp;id=<?= (int)$x['id'] ?>"><?= e($x['nombre']) ?></a><span class="barras-pista"><span style="width: <?= $barra((int)$x['piezas'], $max) ?>%"></span></span>
            <span class="barras-n"><?= $n($x['piezas']) ?> pz</span></li>
        <?php endforeach; ?>
      </ul>
      <p><a href="?p=inventario">Ver productos</a></p>
    <?php endif; ?>
  </section>
</div>

<section class="tarjeta">
  <h2>Productividad por empleado</h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Trabajador</th><th class="num">Vendió</th><th class="num">Surtió</th></tr></thead>
    <tbody>
    <?php if (!$productividad): ?>
      <tr class="fila-vacia"><td colspan="3"><?php parcial('vacio', ['titulo' => 'Sin actividad en el periodo.', 'texto' => 'Aquí aparece cuántas ventas hizo y surtió cada trabajador.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($productividad as $x): ?>
      <tr><td class="celda-principal"><?= e($x['nombre']) ?></td>
        <td data-etiqueta="Vendió" class="num"><?= (int)$x['vendio'] ?: '—' ?></td>
        <td data-etiqueta="Surtió" class="num"><?= (int)$x['surtio'] ?: '—' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<script src="assets/panel.js?v=1" defer></script>
<?php endif; ?>
<?php endif; /* fin de Reportes */ ?>
