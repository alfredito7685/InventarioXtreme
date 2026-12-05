<h1>Inicio</h1>
<div class="cifras">
  <a class="cifra" href="?p=inventario"><span class="num"><?= number_format($total) ?></span><span>productos</span></a>
  <a class="cifra" href="?p=inventario"><span class="num"><?= number_format($piezas) ?></span><span>piezas en bodega</span></a>
  <a class="cifra cifra-aviso" href="?p=inventario&f=minimo"><span class="num"><?= number_format($bajo_min) ?></span><span>en stock mínimo</span></a>
  <a class="cifra cifra-rojo" href="?p=inventario&f=agotado"><span class="num"><?= number_format($agotados) ?></span><span>agotados</span></a>
</div>

<div class="dos-col">
  <section class="tarjeta">
    <h2>Movimientos de hoy</h2>
    <?php if (!$hoy): ?>
      <p class="sutil">Todavía no hay movimientos hoy.</p>
    <?php else: ?>
      <table class="tabla">
        <tr><th>Tipo</th><th class="num">Movimientos</th><th class="num">Piezas</th></tr>
        <?php foreach ($hoy as $h): ?>
          <tr><td><?= e(TIPOS_MOVIMIENTO[$h['tipo']]) ?></td><td class="num"><?= (int)$h['n'] ?></td><td class="num"><?= (int)$h['piezas'] ?></td></tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
    <p><a class="btn btn-primario" href="?p=escanear">Escanear</a></p>
  </section>

  <?php if (puede('alertas')): ?>
  <section class="tarjeta">
    <h2>Alertas recientes</h2>
    <?php if (!$alertas): ?>
      <p class="sutil">Sin alertas abiertas.</p>
    <?php else: ?>
      <ul class="lista-alertas">
        <?php foreach ($alertas as $a): ?>
          <li><a href="?p=producto&id=<?= (int)$a['pid'] ?>"><strong><?= e($a['marca'] . ' ' . $a['modelo']) ?></strong></a>
            <span class="sutil">SKU <?= e($a['sku']) ?> · <?= e($a['regla']) ?></span><br><?= e($a['mensaje']) ?></li>
        <?php endforeach; ?>
      </ul>
      <p><a href="?p=alertas">Ver todas</a></p>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
