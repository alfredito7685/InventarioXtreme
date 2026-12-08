<?php
$u = usuario();
$nombre = explode(' ', trim($u['nombre']))[0];
$dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$fecha = $dias[(int)date('w')] . ' ' . date('j') . ' de ' . $meses[(int)date('n') - 1];
$colores = ['entrada' => 'var(--m-entrada)', 'salida' => 'var(--m-salida)', 'devolucion' => 'var(--m-devolucion)', 'ajuste' => 'var(--m-ajuste)'];
$max = max(1, ...array_map(fn($h) => (int)$h['piezas'], $hoy ?: [['piezas' => 1]]));
?>
<section class="inicio-hero">
  <div>
    <p class="fecha"><?= e($fecha) ?></p>
    <h1><?= e(saludo()) ?>, <?= e($nombre) ?>.</h1>
  </div>
  <a class="cta-escanear" href="?p=escanear">
    <span class="cta-ico"><?= icono('escanear') ?></span>
    <span>Escanear<small>Entradas, salidas y conteos</small></span>
  </a>
</section>

<?php if ($total === 0): ?>
<section class="tarjeta">
  <div class="tarjeta-cab"><h2>Empieza en tres pasos</h2></div>
  <ol class="pasos">
    <li><strong>Carga tus productos</strong><p>Sube el CSV de tu hoja de inventario o crea los productos uno por uno.</p>
      <?php if (puede('importar')): ?><a class="btn btn-primario" href="?p=importar"><?= icono('importar') ?> Importar CSV</a><?php endif; ?>
      <?php if (puede('editar_producto')): ?><a class="btn" href="?p=producto"><?= icono('mas') ?> Nuevo producto</a><?php endif; ?></li>
    <li><strong>Invita a tu equipo</strong><p>Dale a cada persona su usuario y su rol: Compras, Bodega o Paquetería.</p>
      <?php if (puede('usuarios')): ?><a class="btn" href="?p=usuarios"><?= icono('usuarios') ?> Usuarios</a><?php endif; ?></li>
    <li><strong>Escanea</strong><p>Con el lector o la cámara registras entradas, salidas, devoluciones y conteos.</p>
      <a class="btn" href="?p=escanear"><?= icono('escanear') ?> Ir a escanear</a></li>
  </ol>
</section>
<?php endif; ?>

<div class="cifras">
  <a class="cifra luz" href="?p=inventario"><span class="cifra-cab">Productos <?= icono('inventario') ?></span><span class="num"><?= number_format($total) ?></span></a>
  <a class="cifra luz" href="?p=inventario"><span class="cifra-cab">Piezas en bodega <?= icono('kit') ?></span><span class="num"><?= number_format($piezas) ?></span></a>
  <a class="cifra luz <?= $bajo_min ? 'cifra-aviso' : 'cifra-cero' ?>" href="?p=inventario&f=minimo"><span class="cifra-cab">En stock mínimo <?= icono('aviso') ?></span><span class="num"><?= number_format($bajo_min) ?></span></a>
  <a class="cifra luz <?= $agotados ? 'cifra-rojo' : 'cifra-cero' ?>" href="?p=inventario&f=agotado"><span class="cifra-cab">Agotados <?= icono('x') ?></span><span class="num"><?= number_format($agotados) ?></span></a>
</div>

<div class="dos-col">
  <section class="tarjeta">
    <div class="tarjeta-cab"><h2>Movimientos de hoy</h2><?php if (puede('historial')): ?><a href="?p=historial">Historial</a><?php endif; ?></div>
    <?php if (!$hoy): ?>
      <p class="sutil">Todavía no hay movimientos hoy.</p>
    <?php else: ?>
      <div class="barras">
        <?php foreach ($hoy as $h): ?>
          <div class="barra-mov">
            <span><?= e(TIPOS_MOVIMIENTO[$h['tipo']]) ?></span>
            <span class="pista"><span class="relleno" style="width:<?= max(4, round((int)$h['piezas'] / $max * 100)) ?>%;background:<?= $colores[$h['tipo']] ?? 'var(--tenue)' ?>"></span></span>
            <span class="cuantos"><?= (int)$h['piezas'] ?> pz · <?= (int)$h['n'] ?> mov.</span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <?php if (puede('alertas')): ?>
  <section class="tarjeta">
    <div class="tarjeta-cab"><h2>Alertas abiertas</h2><a href="?p=alertas">Ver todas</a></div>
    <?php if (!$alertas): ?>
      <p class="sutil">Todo en orden: no hay alertas abiertas.</p>
    <?php else: ?>
      <ul class="lista-alertas">
        <?php foreach ($alertas as $a): ?>
          <li><a href="?p=producto&id=<?= (int)$a['pid'] ?>">
            <span class="punto <?= str_contains(mb_strtolower($a['regla']), 'agot') ? 'punto-rojo' : 'punto-ambar' ?>"></span>
            <span><strong><?= e($a['marca'] . ' ' . $a['modelo']) ?></strong><br><span class="sutil"><?= e($a['regla']) ?> · <?= e($a['mensaje']) ?></span></span>
          </a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
