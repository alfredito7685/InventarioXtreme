<?php
/**
 * Full · un modelo (SKU): bolsas generales y, por cada cuenta de Mercado Libre, publicaciones, Full, en camino,
 * ventas, días de cobertura, mínimo en Full (actual y sugerido) y cuánto enviar.
 */
$n = fn($x) => number_format((int)$x);
$b = $a['bolsas'];
$planear = puede('full_planear');
$hay_full = (bool)array_filter(array_column($a['cuentas'], 'es_full'));
$csrf = campo_csrf();
?>
<p><a href="?p=full_sku">← Por modelo</a></p>
<div class="titulo-fila">
  <h1><?= e($p['nombre']) ?> <span class="sutil mono"><?= e((string)$p['sku']) ?></span></h1>
  <div class="acciones">
    <?php if ($planear && $hay_full): ?>
      <form method="post" class="en-linea"><?= $csrf ?><input type="hidden" name="accion" value="actualizar"><button class="btn">Actualizar desde Mercado Libre</button></form>
    <?php endif; ?>
    <a class="btn" href="?p=producto&amp;id=<?= (int)$p['id'] ?>">Ficha del producto</a>
  </div>
</div>

<section class="kpis kpis-5">
  <div class="kpi"><span class="kpi-titulo">En bodega</span><span class="kpi-valor"><?= $n($b['bodega']) ?></span><?php if ($b['apartado']): ?><span class="kpi-nota"><?= $n($b['apartado']) ?> apartadas</span><?php endif; ?></div>
  <div class="kpi"><span class="kpi-titulo">Disponible</span><span class="kpi-valor"><?= $n($b['disponible']) ?></span><span class="kpi-nota">para vender o enviar</span></div>
  <div class="kpi"><span class="kpi-titulo">En camino a Full</span><span class="kpi-valor"><?= $n($b['transito']) ?></span></div>
  <div class="kpi"><span class="kpi-titulo">En Full</span><span class="kpi-valor"><?= $n($b['full']) ?></span><span class="kpi-nota">todas las cuentas</span></div>
  <div class="kpi"><span class="kpi-titulo">Stock general</span><span class="kpi-valor"><?= $n($b['total']) ?></span><span class="kpi-nota">bodega + camino + Full</span></div>
</section>

<section class="tarjeta">
  <div class="tarjeta-cabeza">
    <h2>Por cuenta de Mercado Libre</h2>
    <span class="sutil">Mínimo sugerido en Full = venta diaria en Full × <?= (int)$a['reabasto'] + 3 ?> días (reabasto + 3). Enviar = <?= (int)$a['objetivo'] ?> días de venta − lo que hay y lo que va en camino.</span>
  </div>
  <?php if (!$a['cuentas']): ?>
    <?php parcial('vacio', ['titulo' => 'Este modelo no tiene publicaciones ligadas ni ventas en Mercado Libre.', 'texto' => 'Liga sus publicaciones en Ajustes → Integraciones.']); ?>
  <?php else: ?>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Cuenta y publicaciones</th><th class="num">En Full</th><th class="num">En camino</th><th class="num">Vendidas 7 / 30 d</th><th class="num">Le alcanza</th><th class="num">Mínimo en Full</th><th class="num">Sugerido</th><th class="num">Enviar</th></tr></thead>
    <tbody>
    <?php foreach ($a['cuentas'] as $c): ?>
      <tr class="<?= $c['alerta'] ? 'fila-aviso' : '' ?>">
        <td class="celda-principal"><strong><?= e($c['alias']) ?></strong>
          <?php foreach ($c['pubs'] as $x): ?>
            <div class="mov-sub"><span class="mono"><?= e($x['externo_id']) ?></span> · <?= $x['logistica'] === 'fulfillment' ? '<span class="chip chip-mini chip-verde">Full</span>' : e((string)($x['logistica'] ?: 'sin logística')) ?>
              <?= $x['estado_externo'] && $x['estado_externo'] !== 'active' ? ' · <span class="rojo">' . e($x['estado_externo']) . '</span>' : '' ?></div>
          <?php endforeach; ?>
          <?php if (!$c['pubs']): ?><div class="mov-sub rojo">Vendió este modelo, pero su publicación no está ligada.</div><?php endif; ?>
          <?php if ($c['actualizado']): ?><div class="mov-sub">Stock de Full leído <?= e(hace_tiempo($c['actualizado'])) ?></div><?php endif; ?>
        </td>
        <td data-etiqueta="En Full" class="num fuerte"><?= $c['es_full'] ? $n($c['full']) . ($c['no_disponible'] ? ' <span class="sutil">+' . $n($c['no_disponible']) . ' no disp.</span>' : '') : '<span class="sutil">Sin Full</span>' ?></td>
        <td data-etiqueta="En camino" class="num"><?= $c['transito'] ? $n($c['transito']) : '<span class="sutil">—</span>' ?></td>
        <td data-etiqueta="Vendidas 7 / 30 d" class="num"><?= $n($c['v7']) ?> / <?= $n($c['v30']) ?><?php if ($c['es_full'] && $c['f30'] !== $c['v30']): ?><div class="mov-sub"><?= $n($c['f30']) ?> desde Full</div><?php endif; ?></td>
        <td data-etiqueta="Le alcanza" class="num"><?= $c['dias'] === null ? '<span class="sutil">—</span>' : '<span class="' . ($c['dias'] < $a['reabasto'] + 3 ? 'rojo fuerte' : '') . '">' . (int)floor($c['dias']) . ' días</span>' ?></td>
        <td data-etiqueta="Mínimo en Full" class="num"><?= $c['minimo_full'] === null ? '<span class="sutil">—</span>' : $n($c['minimo_full']) ?></td>
        <td data-etiqueta="Sugerido" class="num">
          <?php if ($c['minimo_sugerido'] === null): ?><span class="sutil">—</span>
          <?php elseif ($c['minimo_sugerido'] === $c['minimo_full'] || ($c['minimo_sugerido'] === 0 && $c['minimo_full'] === null)): ?><span class="sutil">Igual</span>
          <?php else: ?>
            <strong><?= $n($c['minimo_sugerido']) ?></strong>
            <?php if ($planear): ?><form method="post" class="en-linea"><?= $csrf ?><input type="hidden" name="accion" value="minimos"><input type="hidden" name="cuenta" value="<?= (int)$c['id'] ?>"><button class="btn btn-chico">Aplicar</button></form><?php endif; ?>
          <?php endif; ?>
        </td>
        <td data-etiqueta="Enviar" class="num fuerte"><?= $c['enviar'] ? $n($c['enviar']) : '<span class="sutil">—</span>' ?>
          <?php if (!empty($c['sugerencia_ml'])): $sm = $c['sugerencia_ml']; ?>
            <div class="mov-sub">ML sugiere <?= $n($sm['cantidad']) ?><?= $sm['urgencia'] ? ' · <span class="' . ($sm['urgencia'] === 'URGENT' ? 'rojo fuerte' : '') . '">' . e(URGENCIAS_FULL[$sm['urgencia']] ?? $sm['urgencia']) . '</span>' : '' ?></div>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($a['no_alcanza']): ?>
    <p class="aviso aviso-error">Las cuentas piden <?= $n($a['enviar']) ?> piezas y en bodega hay <?= $n($b['disponible']) ?> disponibles. Al armar cada envío se reparte proporcional a lo que vende cada cuenta.</p>
  <?php endif; ?>
  <div class="acciones" style="margin-top:.8rem">
    <?php if ($planear && $hay_full): ?>
      <form method="post" class="en-linea"><?= $csrf ?><input type="hidden" name="accion" value="minimos"><button class="btn btn-primario">Aplicar los mínimos sugeridos en todas las cuentas</button></form>
      <a class="btn" href="?p=full&amp;tab=cobertura">Armar envío a Full</a>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<section class="tarjeta">
  <h2>Mínimo de bodega (stock general)</h2>
  <p>Mínimo actual: <strong><?= $p['stock_min'] ? $n($p['stock_min']) : 'sin aviso' ?></strong> · sugerido con la venta real: <strong><?= $a['minimo_general'] ? $n($a['minimo_general']) : 'sin ventas recientes' ?></strong>
    <span class="sutil">(es el que avisa en Por resurtir para comprar más).</span></p>
  <?php if (puede('editar_producto') && $a['minimo_general'] && (int)$a['minimo_general'] !== (int)$p['stock_min']): ?>
    <form method="post"><?= $csrf ?><input type="hidden" name="accion" value="minimo_general"><button class="btn">Aplicar <?= $n($a['minimo_general']) ?> como mínimo de bodega</button></form>
  <?php endif; ?>
</section>
