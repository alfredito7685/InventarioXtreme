<?php
/** Tablero por cuenta de Mercado Libre (Fase E): qué cuenta está en riesgo, de un vistazo. */
$pct = fn($x) => $x === null ? '—' : number_format((float)$x, 2) . '%';
?>
<div class="titulo-fila">
  <h1>Cuentas de Mercado Libre</h1>
  <?php if (puede('integraciones')): ?>
    <form method="post" class="acciones"><?= campo_csrf() ?><button class="btn">Actualizar ahora</button></form>
  <?php endif; ?>
</div>
<p class="sutil">Reputación y métricas que publica Mercado Libre (se actualizan una vez al día), más lo que hay pendiente aquí: preguntas sin responder, reclamos abiertos y pedidos atrasados.</p>
<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Cuenta</th><th>Reputación</th><th class="num">Reclamos</th><th class="num">Atrasos</th><th class="num">Cancelaciones</th><th class="num">Ventas (60 días)</th><th class="num">Responde en</th><th class="num">Pendiente aquí</th></tr></thead>
  <tbody>
  <?php if (!$cuentas): ?><tr class="fila-vacia"><td colspan="8"><?php parcial('vacio', ['titulo' => 'No hay cuentas de Mercado Libre.', 'texto' => 'Agrégalas en Ajustes → Listas y conéctalas en Integraciones.']); ?></td></tr><?php endif; ?>
  <?php foreach ($cuentas as $c): [$nivel, $tono] = nivel_reputacion($c['nivel']); ?>
    <tr>
      <td class="celda-principal"><strong><?= e($c['alias']) ?></strong><div class="mov-sub"><?= e((string)$c['nickname']) ?><?= $c['conectada'] ? '' : ' · sin conectar' ?></div></td>
      <td data-etiqueta="Reputación"><span class="chip chip-mini <?= $tono === 'rojo' ? 'chip-rojo' : ($tono === 'aviso' ? 'chip-aviso' : $tono) ?>"><?= e($nivel) ?></span><?= $c['lider'] ? ' <span class="mov-sub">MercadoLíder ' . e((string)$c['lider']) . '</span>' : '' ?></td>
      <td data-etiqueta="Reclamos" class="num <?= ($c['reclamos'] ?? 0) > 2 ? 'rojo fuerte' : '' ?>"><?= $pct($c['reclamos']) ?></td>
      <td data-etiqueta="Atrasos" class="num <?= ($c['atrasos'] ?? 0) > 10 ? 'rojo fuerte' : '' ?>"><?= $pct($c['atrasos']) ?></td>
      <td data-etiqueta="Cancelaciones" class="num <?= ($c['cancelaciones'] ?? 0) > 2 ? 'rojo fuerte' : '' ?>"><?= $pct($c['cancelaciones']) ?></td>
      <td data-etiqueta="Ventas (60 días)" class="num"><?= $c['ventas_60d'] === null ? '—' : number_format($c['ventas_60d']) ?></td>
      <td data-etiqueta="Responde en" class="num"><?= $c['respuesta_min'] === null ? '—' : ($c['respuesta_min'] >= 60 ? round($c['respuesta_min'] / 60, 1) . ' h' : $c['respuesta_min'] . ' min') ?></td>
      <td data-etiqueta="Pendiente aquí" class="num">
        <?php if ($c['preguntas']): ?><a href="?p=preguntas&amp;cuenta=<?= $c['id'] ?>"><?= $c['preguntas'] ?> preguntas</a><br><?php endif; ?>
        <?php if ($c['reclamos_abiertos']): ?><a class="rojo" href="?p=posventa&amp;cuenta=<?= $c['id'] ?>"><?= $c['reclamos_abiertos'] ?> reclamos</a><br><?php endif; ?>
        <?php if ($c['atrasados']): ?><a class="rojo" href="?p=salidas&amp;cuenta_ml=<?= $c['id'] ?>"><?= $c['atrasados'] ?> atrasados</a><?php endif; ?>
        <?php if (!$c['preguntas'] && !$c['reclamos_abiertos'] && !$c['atrasados']): ?><span class="sutil">Nada</span><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<p class="sutil nota-pie">Reclamos, atrasos y cancelaciones son los porcentajes con los que Mercado Libre calcula la reputación. Arriba de 2% en reclamos o cancelaciones, o de 10% en atrasos, la cuenta empieza a bajar de color.</p>
