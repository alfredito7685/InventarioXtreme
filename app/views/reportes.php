<?php
/**
 * Reportes ("¿Cómo nos fue?"): filtros arriba, 6 cifras con su comparación, la gráfica del periodo y los rankings.
 * Las cifras en dinero (ventas, utilidad, margen) solo con el permiso de costos.
 */
$n = fn($x) => number_format((int)$x);
$pesos = fn($x) => texto_dinero((float)$x);
$frase = fn(string $t) => mb_strtoupper(mb_substr($t, 0, 1)) . mb_strtolower(mb_substr($t, 1));
$url = fn(array $c) => e(url_pagina($c + ['csv' => null]));
$nombre_periodo = ['dia' => 'del día', 'semana' => 'de la semana', 'mes' => 'del mes', 'anio' => 'del año'][$r['periodo']];
$unidad_serie = ['dia' => 'por hora', 'anio' => 'por mes'][$r['periodo']] ?? 'por día';
$pct_dev = $act['piezas'] > 0 ? $act['devoluciones'] * 100 / $act['piezas'] : null;
$cifra = function (string $titulo, string $valor, ?array $comp, string $nota = '') {
    ?>
    <div class="kpi">
      <span class="kpi-titulo"><?= e($titulo) ?></span>
      <span class="kpi-valor"><?= e($valor) ?></span>
      <?php if ($nota !== ''): ?><span class="kpi-nota"><?= e($nota) ?></span><?php endif; ?>
      <?php if ($comp): ?><span class="kpi-comp <?= e($comp['tono']) ?>"><?= e($comp['texto']) ?></span><?php endif; ?>
    </div>
    <?php
};
?>
<div class="titulo-fila">
  <h1>¿Cómo nos fue?</h1>
  <div class="acciones"><a class="btn" href="<?= $url(['csv' => '1']) ?>">Exportar CSV</a></div>
</div>

<form method="get" class="filtros-reporte" id="filtros-reporte">
  <input type="hidden" name="p" value="reportes">
  <input type="hidden" name="periodo" value="<?= e($r['periodo']) ?>">
  <div class="segmentado" role="group" aria-label="Periodo">
    <?php foreach (PERIODOS_PANEL as $k => $t): ?>
      <a class="<?= $r['periodo'] === $k ? 'activo' : '' ?>" href="<?= $url(['periodo' => $k, 'ref' => null]) ?>"><?= e($t) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="periodo-nav">
    <a class="btn btn-chico" href="<?= $url(['ref' => $r['ref_anterior']]) ?>" aria-label="Periodo anterior">‹</a>
    <strong><?= e($r['etiqueta']) ?></strong>
    <?php if ($r['ref_siguiente']): ?>
      <a class="btn btn-chico" href="<?= $url(['ref' => $r['ref_siguiente']]) ?>" aria-label="Periodo siguiente">›</a>
    <?php else: ?>
      <span class="btn btn-chico deshabilitado" aria-disabled="true">›</span>
    <?php endif; ?>
    <?php if (!empty($_GET['ref'])): ?><input type="hidden" name="ref" value="<?= e((string)$_GET['ref']) ?>"><?php endif; ?>
  </div>
  <div class="filtros-selects">
    <?php foreach ([['canal', 'Canal', 'Todos los canales', $opciones['canales']], ['cuenta', 'Cuenta ML', 'Todas las cuentas', $opciones['cuentas']], ['vendedor', 'Vendedor', 'Todos', $opciones['vendedores']]] as [$k, $t, $todos, $ops]): ?>
      <label><?= e($t) ?>
        <select name="<?= $k ?>" onchange="this.form.submit()">
          <option value=""><?= e($todos) ?></option>
          <?php foreach ($ops as $id => $nom): ?><option value="<?= (int)$id ?>" <?= $f[$k] === (int)$id ? 'selected' : '' ?>><?= e($nom) ?></option><?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>
    <noscript><button class="btn">Aplicar</button></noscript>
    <?php if ($hay_filtros): ?><a class="link" href="<?= $url(['canal' => null, 'cuenta' => null, 'vendedor' => null]) ?>">Quitar filtros</a><?php endif; ?>
  </div>
</form>

<section class="kpis">
  <?php
  $cifra('Piezas vendidas', $n($act['piezas']), $comp['piezas'], $n($act['ventas']) . ' ' . ($act['ventas'] === 1 ? 'venta' : 'ventas'));
  if ($dinero) {
      $cifra('Ventas en dinero', $pesos($act['dinero']), $comp['dinero']);
      $cifra('Utilidad', $pesos($act['utilidad']), $comp['utilidad']);
      $cifra('Margen', $act['margen'] === null ? '—' : number_format($act['margen'], 1) . '%', $comp['margen']);
  }
  $cifra('Devoluciones', $n($act['devoluciones']) . ' pz', $comp['devoluciones'], $pct_dev === null ? '' : number_format($pct_dev, $pct_dev < 10 ? 1 : 0) . '% de lo vendido');
  $cifra('Dañados', $n($act['danados']) . ' pz', $comp['danados']);
  ?>
</section>
<?php if ($dinero && ($act['comision_ml'] > 0 || $act['envio_ml'] > 0)): ?>
<h2 class="titulo-seccion">Descontando lo que cobra Mercado Libre</h2>
<section class="kpis">
  <?php
  $cifra('Comisión de ML', $pesos($act['comision_ml']), null, 'lo que cobró por vender');
  $cifra('Envíos pagados', $pesos($act['envio_ml']), null, 'lo que pagamos por envío');
  $cifra('Utilidad neta', $pesos($act['utilidad_neta']), $comp['utilidad_neta']);
  $cifra('Margen neto', $act['margen_neto'] === null ? '—' : number_format($act['margen_neto'], 1) . '%', null);
  ?>
</section>
<?php if ($act['ml_sin_dato']): ?><p class="sutil nota-kpi"><?= $n($act['ml_sin_dato']) ?> ventas de Mercado Libre no tienen todavía comisión registrada (entraron antes de esta función o se capturaron a mano).</p><?php endif; ?>
<?php endif; ?>
<?php if ($dinero && ($act['sin_precio'] || $act['sin_costo'])): ?>
  <p class="sutil nota-kpi">No cuentan <?= e(implode(' ni ', array_filter([
      $act['sin_precio'] ? $n($act['sin_precio']) . ' piezas vendidas sin precio' : '',
      $act['sin_costo'] ? 'en la utilidad ' . $n($act['sin_costo']) . ' piezas sin costo' : '',
  ]))) ?>. Captura costo y precio en la ficha del producto.</p>
<?php endif; ?>
<?php if ($hay_filtros): ?><p class="sutil nota-kpi">Con filtros: entradas, devoluciones y dañados son de toda la bodega (un movimiento no tiene canal ni vendedor).</p><?php endif; ?>

<section class="tarjeta">
  <div class="tarjeta-cabeza">
    <h2>Movimiento <?= e($nombre_periodo) ?>: piezas <?= e($unidad_serie) ?></h2>
    <ul class="leyenda">
      <li><i class="muestra serie-1"></i> Vendidas</li>
      <li><i class="muestra serie-2"></i> Entraron</li>
    </ul>
  </div>
  <div class="grafica" id="grafica-barras" role="img" aria-label="Piezas vendidas y piezas que entraron <?= e($unidad_serie) ?>">
    <script type="application/json"><?= json_encode($serie, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </div>
  <details class="tabla-datos">
    <summary class="link">Ver como tabla</summary>
    <div class="tabla-scroll"><table class="tabla">
      <thead><tr><th><?= ['dia' => 'Hora', 'anio' => 'Mes'][$r['periodo']] ?? 'Día' ?></th><th class="num">Vendidas</th><th class="num">Entraron</th></tr></thead>
      <tbody><?php foreach ($serie as $p): if (!$p['vendidas'] && !$p['entraron']) continue; ?>
        <tr><td><?= e($p['etiqueta']) ?></td><td class="num"><?= $p['vendidas'] ?></td><td class="num"><?= $p['entraron'] ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </details>
</section>

<div class="rejilla-2">
  <section class="tarjeta">
    <h2>Ventas por canal</h2>
    <?php if (!$canales): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas en el periodo.', 'texto' => 'Aquí se reparte lo vendido por canal.']); ?>
    <?php else: ?>
      <ul class="ranking">
        <?php foreach ($canales as $c): ?>
          <li>
            <span class="ranking-nombre"><?= e($c['nombre']) ?></span>
            <span class="ranking-pista"><span style="width: <?= max(2, (int)round($c['pct'])) ?>%"></span></span>
            <span class="ranking-n"><?= number_format($c['pct'], 0) ?>%<?= $dinero ? ' · ' . e($pesos($c['dinero'])) : ' · ' . $n($c['piezas']) . ' pz' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="tarjeta">
    <h2>Ranking de cuentas de Mercado Libre</h2>
    <?php if (!$cuentas): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas de Mercado Libre en el periodo.', 'texto' => 'Aquí se ordenan las cuentas por lo que vendieron.']); ?>
    <?php else: $max = max(1.0, (float)$cuentas[0][$dinero ? 'dinero' : 'piezas']); ?>
      <ol class="ranking">
        <?php foreach ($cuentas as $i => $c): ?>
          <li<?= $i >= 5 ? ' class="ranking-extra" hidden' : '' ?>>
            <span class="ranking-nombre"><b><?= $i + 1 ?></b> <?= e($c['alias']) ?></span>
            <span class="ranking-pista"><span style="width: <?= max(2, (int)round((float)$c[$dinero ? 'dinero' : 'piezas'] * 100 / $max)) ?>%"></span></span>
            <span class="ranking-n"><?= $dinero ? e($pesos($c['dinero'])) : $n($c['piezas']) . ' pz' ?></span>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if (count($cuentas) > 5): ?>
        <button type="button" class="link" onclick="this.previousElementSibling.querySelectorAll('.ranking-extra').forEach(function (li) { li.hidden = false; }); this.remove();">Ver las <?= count($cuentas) ?> cuentas</button>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<div class="rejilla-2">
  <section class="tarjeta">
    <h2>Top 5 productos más vendidos</h2>
    <?php if (!$top): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas en el periodo.', 'texto' => 'Aquí aparecen los 5 productos con más piezas vendidas.']); ?>
    <?php else: ?>
      <table class="tabla tabla-top">
        <thead><tr><th>#</th><th>Producto · stock</th><th class="num">Piezas</th><?php if ($dinero): ?><th class="num">Utilidad</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($top as $i => $x): ?>
          <tr>
            <td class="top-pos"><?= $i + 1 ?></td>
            <td><a href="?p=producto&amp;id=<?= (int)$x['id'] ?>"><?= e($x['nombre']) ?></a>
              <div class="mov-sub">Quedan <strong class="<?= (int)$x['stock'] <= 0 ? 'rojo' : '' ?>"><?= $n($x['stock']) ?></strong></div></td>
            <td class="num fuerte"><?= $n($x['piezas']) ?></td>
            <?php if ($dinero): ?><td class="num"><?= $x['utilidad'] === null ? '<span class="sutil">sin costo</span>' : e($pesos($x['utilidad'])) ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="tarjeta">
    <h2>Top 5 por cuenta de Mercado Libre</h2>
    <?php if (!$cuentas): ?>
      <?php parcial('vacio', ['titulo' => 'Sin ventas de Mercado Libre en el periodo.', 'texto' => 'Elige una cuenta para ver sus 5 productos más vendidos.']); ?>
    <?php else: ?>
      <div class="chips chips-desliza">
        <?php foreach ($cuentas as $c): ?>
          <a class="chip <?= (int)$c['id'] === $top_cuenta ? 'chip-activo' : '' ?>" href="<?= $url(['top_cuenta' => (int)$c['id']]) ?>#top-cuenta"><?= e($c['alias']) ?></a>
        <?php endforeach; ?>
      </div>
      <ol class="lista-top" id="top-cuenta">
        <?php foreach ($top_de_cuenta as $x): ?>
          <li><a href="?p=producto&amp;id=<?= (int)$x['id'] ?>"><?= e($x['nombre']) ?></a>
            <span class="ranking-n"><?= $n($x['piezas']) ?> pz<?= $dinero && $x['utilidad'] !== null ? ' · ' . e($pesos($x['utilidad'])) : '' ?></span></li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>
</div>

<div class="rejilla-3">
  <section class="tarjeta">
    <h2>Devoluciones por motivo</h2>
    <?php if (!$motivos): ?>
      <p class="sutil">Sin devoluciones de clientes en el periodo.</p>
    <?php else: ?>
      <ul class="ranking ranking-compacto">
        <?php foreach ($motivos as $x): ?>
          <li><span class="ranking-nombre"><?= e($frase($x['motivo'])) ?></span>
            <span class="ranking-pista"><span class="serie-rojo" style="width: <?= max(2, (int)round($x['pct'])) ?>%"></span></span>
            <span class="ranking-n"><?= $n($x['piezas']) ?> pz</span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <?php if ($full !== null): ?>
  <section class="tarjeta">
    <h2>Envíos a Full <?= e($nombre_periodo) ?></h2>
    <div class="mini-cifras">
      <a href="?p=full"><b><?= $n($full['enviados']) ?></b><span>Enviados</span></a>
      <a href="?p=full"><b><?= $n($full['en_camino']) ?></b><span>En camino</span></a>
      <a href="?p=full" class="<?= $full['diferencias'] ? 'mini-rojo' : '' ?>"><b><?= $n($full['diferencias']) ?></b><span>Con diferencias</span></a>
    </div>
  </section>
  <?php endif; ?>

  <section class="tarjeta">
    <h2>Productos sin movimiento</h2>
    <p class="cifra-grande"><b><?= $n($sin_mov['productos']) ?></b> <span>sin venderse en <?= (int)$sin_mov['dias'] ?> días</span></p>
    <?php if ($dinero && $sin_mov['productos']): ?>
      <p class="sutil"><?= e($pesos($sin_mov['valor'])) ?> parados en bodega (a costo · <?= $n($sin_mov['piezas']) ?> pz)<?= $sin_mov['sin_costo'] ? ' · ' . $n($sin_mov['sin_costo']) . ' sin costo' : '' ?></p>
    <?php endif; ?>
    <?php if ($sin_mov['productos']): ?><a class="btn btn-chico" href="?p=reportes&amp;vista=sin_movimiento&amp;dias=<?= (int)$sin_mov['dias'] ?>">Ver lista para liquidar</a><?php endif; ?>
  </section>
</div>

<details class="tarjeta plegable">
  <summary><h2>Equipo: vendedores y productividad</h2></summary>
  <div class="rejilla-2">
    <div>
      <h3>Vendedores</h3>
      <?php if (!$vendedores): ?><p class="sutil">Sin ventas en el periodo.</p><?php else: $max = max(1, (int)$vendedores[0]['piezas']); ?>
        <ul class="ranking">
          <?php foreach ($vendedores as $x): ?>
            <li><span class="ranking-nombre"><?= e($x['nombre']) ?></span><span class="ranking-pista"><span style="width: <?= max(2, (int)round((int)$x['piezas'] * 100 / $max)) ?>%"></span></span>
              <span class="ranking-n"><?= $n($x['piezas']) ?> pz · <?= $n($x['ventas']) ?> ventas</span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <div>
      <h3>Productividad</h3>
      <?php if (!$productividad): ?><p class="sutil">Sin actividad en el periodo.</p><?php else: ?>
        <table class="tabla"><thead><tr><th>Trabajador</th><th class="num">Vendió</th><th class="num">Surtió</th></tr></thead><tbody>
          <?php foreach ($productividad as $x): ?><tr><td><?= e($x['nombre']) ?></td><td class="num"><?= (int)$x['vendio'] ?: '—' ?></td><td class="num"><?= (int)$x['surtio'] ?: '—' ?></td></tr><?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
      <?php if ($min_surtido !== null): ?><p class="sutil">Tiempo promedio entre que entra la venta y se surte: <strong><?= $min_surtido < 120 ? $min_surtido . ' min' : round($min_surtido / 60, 1) . ' h' ?></strong></p><?php endif; ?>
    </div>
  </div>
</details>
<script src="assets/reportes.js?v=1" defer></script>
