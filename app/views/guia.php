<?php
/** Guía de inicio: pasos breves según la vista (admin, compras u operativa). */
$paso = function (string $titulo, string $texto, ?string $liga = null, ?string $boton = null) { ?>
  <li class="guia-paso"><strong><?= e($titulo) ?></strong> <span><?= $texto ?></span>
    <?php if ($liga): ?> <a class="btn btn-chico" href="<?= e($liga) ?>"><?= e($boton ?? 'Ir') ?></a><?php endif; ?></li>
<?php };
?>
<div class="titulo-fila">
  <h1>Guía de inicio</h1>
  <div class="acciones"><?php if (guia_visible()): ?>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="ocultar"><button class="btn">Ya la leí: quitar el aviso</button></form>
  <?php endif; ?></div>
</div>
<p class="sutil">Lo básico para arrancar. La puedes volver a abrir cuando quieras con "Guía" (arriba, junto a tu nombre).</p>

<section class="tarjeta">
  <h2>Cómo se mueve un pedido</h2>
  <p><strong>Por surtir</strong> (escanear sus piezas) → <strong>Por empacar</strong> → <strong>Por entregar</strong> (a paquetería) → <strong>Entregado</strong>. Los números rojos del menú dicen cuántos hay pendientes; si no hay, no aparece número.</p>
</section>

<?php if ($vista_guia === 'operativa'): ?>
<section class="tarjeta">
  <h2>Tu día en bodega</h2>
  <ol class="guia">
    <?php $paso('1. Pedidos → Por surtir.', 'Abre el pedido y toca <strong>Surtir (escanear)</strong>. Escanea cada pieza con el lector o la cámara; si escaneas algo que no va, la pantalla te avisa. Al terminar toca <strong>Confirmar surtido</strong>.', '?p=salidas&estado=pendiente_surtir', 'Por surtir'); ?>
    <?php $paso('2. Por empacar.', 'Empaca los pedidos surtidos y márcalos con <strong>Marcar empacados</strong> (puedes elegir varios a la vez).', '?p=salidas&estado=surtida', 'Por empacar'); ?>
    <?php $paso('3. Por entregar.', 'Al dar el paquete a la paquetería, abre el pedido, elige la paquetería, escribe la guía si la hay y toca <strong>Marcar entregado</strong>.', '?p=salidas&estado=empacada', 'Por entregar'); ?>
    <?php $paso('4. Conteo físico.', 'Cuando te toque contar una sección: elige la ubicación, escanea lo que hay y envíalo. Un administrador revisa las diferencias y las aprueba.', '?p=conteo', 'Conteo físico'); ?>
  </ol>
  <p class="sutil">Si un pedido dice "Esperando su turno" es porque esas piezas le tocan primero a un pedido que entró antes. Si algo no cuadra, avisa a un administrador: no se corrige a mano.</p>
</section>
<?php endif; ?>

<?php if ($vista_guia === 'admin'): ?>
<section class="tarjeta">
  <h2>1. Preparar el sistema (una sola vez)</h2>
  <ol class="guia">
    <?php $paso('Datos de la empresa.', 'Nombre, logo, colores y los datos que salen en la nota de venta.', '?p=configuracion', 'Configuración'); ?>
    <?php $paso('Listas.', 'Trabajadores (vendedores), canales de venta, cuentas de pago con la terminación de cada tarjeta, teléfonos de venta, paqueterías y ubicaciones de la bodega.', '?p=listas', 'Listas'); ?>
    <?php $paso('Productos.', 'Súbelos de golpe desde Google Sheets con Importar, o uno por uno en Productos. Pon a cada uno su stock mínimo para que aparezca en Por resurtir.', '?p=importar', 'Importar'); ?>
    <?php $paso('Cuentas.', 'Crea una cuenta por persona (nadie comparte usuario): así la bitácora dice quién hizo cada cosa.' . ($principal ? ' Solo tú, como administrador principal, creas otros administradores.' : ''), '?p=usuarios', 'Cuentas'); ?>
    <?php $paso('Integraciones.', 'Conecta las cuentas de Mercado Libre y la página para que las ventas entren solas.', '?p=integraciones', 'Integraciones'); ?>
    <?php $paso('Avisos por Telegram.', 'Liga tu Telegram para recibir las alertas en el celular.', '?p=cuenta#telegram', 'Mi cuenta'); ?>
  </ol>
</section>
<?php endif; ?>

<?php if ($vista_guia !== 'operativa'): ?>
<section class="tarjeta">
  <h2><?= $vista_guia === 'admin' ? '2. El día a día' : 'El día a día' ?></h2>
  <ol class="guia">
    <?php $paso('Panel → Hoy.', 'Lo que hay que hacer: pedidos por surtir, por empacar y por entregar, y productos por resurtir. <strong>Reportes</strong> tiene las cifras, la gráfica y los rankings del periodo.', '?p=inicio', 'Panel'); ?>
    <?php $paso('Escanear.', 'Recibe mercancía (Entradas), devoluciones de clientes y piezas dañadas. Escaneas, eliges la cantidad y listo.', '?p=escanear', 'Escanear'); ?>
    <?php $paso('Notas de venta.', 'Las ventas de WhatsApp: cliente, productos con precio, quién vendió, en qué teléfono y la tarjeta del pago. Marca "Es apartado" si paga en varias fechas.', '?p=nota_nueva', 'Nueva nota'); ?>
    <?php $paso('Por resurtir.', 'Lo que llegó a su mínimo. Desde ahí armas la orden de compra; la pestaña Mínimos sugeridos propone mínimos con la venta real.', '?p=resurtir', 'Por resurtir'); ?>
    <?php $paso('Campanita 🔔.', 'Las alertas abiertas. Márcalas como atendidas cuando las resuelvas.', '?p=alertas', 'Alertas'); ?>
    <?php if ($vista_guia === 'admin'): ?>
      <?php $paso('Seguridad.', 'Quién está conectado, qué hizo cada usuario (Por usuario) y la bitácora completa.', '?p=seguridad&pestana=usuarios', 'Seguridad'); ?>
    <?php endif; ?>
  </ol>
</section>
<?php endif; ?>
