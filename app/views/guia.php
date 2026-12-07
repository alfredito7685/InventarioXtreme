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
<p class="sutil">Lo básico para arrancar. La puedes volver a abrir cuando quieras desde <strong>Ajustes → Guía de inicio</strong>.</p>
<p>Arriba hay 5 botones: <strong>Inicio</strong> (lo de hoy), <strong>Escanear</strong>, <strong>Pedidos</strong>, <strong>Productos</strong> y <strong>Reportes</strong>. Cada quien ve solo los suyos. En el teléfono están abajo, para el pulgar.</p>

<section class="tarjeta">
  <h2>Cómo se mueve un pedido</h2>
  <p><strong>Por surtir</strong> (escanear sus piezas) → <strong>Por empacar</strong> → <strong>Por entregar</strong> (a paquetería) → <strong>Entregado</strong>. El número junto a Pedidos dice cuántos te tocan; si no hay, no aparece número.</p>
</section>

<?php if ($vista_guia === 'operativa'): ?>
<section class="tarjeta">
  <h2>Tu día</h2>
  <ol class="guia">
    <?php if (puede('ventas_validar')): ?>
    <?php $paso('Pedidos por surtir.', 'Abre el pedido y toca <strong>Surtir (escanear)</strong>. Escanea cada pieza con el lector o la cámara; si escaneas algo que no va, la pantalla te avisa. Al terminar toca <strong>Confirmar surtido</strong>.', '?p=salidas&estado=pendiente_surtir', 'Por surtir'); ?>
    <?php $paso('Escanear.', 'Mercancía que llega (Entrada), lo que regresa un cliente (Devolución) y piezas dañadas (Dañado). Chequeo solo verifica que el producto sea el correcto.', '?p=escanear', 'Escanear'); ?>
    <?php endif; ?>
    <?php if (puede('ventas_empacar_despachar')): ?>
    <?php $paso('Por empacar.', 'Empaca los pedidos surtidos y márcalos con <strong>Marcar empacados</strong> (puedes elegir varios a la vez).', '?p=salidas&estado=surtida', 'Por empacar'); ?>
    <?php $paso('Por entregar.', 'Al dar el paquete a la paquetería, abre el pedido, elige la paquetería, escribe la guía si la hay y toca <strong>Marcar entregado</strong>.', '?p=salidas&estado=empacada', 'Por entregar'); ?>
    <?php endif; ?>
    <?php if (puede_alguno('full_planear', 'full_preparar')): ?>
    <?php $paso('Full · Por modelo.', 'Escanea un SKU y ve, cuenta por cuenta, cuánto hay en Full, cuánto va en camino, cuánto se vende, el mínimo sugerido y cuánto enviar. "Aplicar" deja ese mínimo para que avise.', '?p=full_sku', 'Por modelo'); ?>
    <?php $paso('Envíos a Full.', 'Arma el envío con lo sugerido, prepáralo escaneando lo que va en cada caja y confirma la salida.', '?p=full', 'Envíos a Full'); ?>
    <?php endif; ?>
    <?php if (puede('conteo')): ?>
    <?php $paso('Contar anaquel.', 'Cuando te toque contar un anaquel: elígelo, escanea lo que hay y envíalo. Un administrador revisa las diferencias y las aprueba.', '?p=conteo', 'Contar anaquel'); ?>
    <?php endif; ?>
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
    <?php $paso('Inicio.', 'Pendientes de hoy: pedidos por surtir, por empacar y por entregar, y productos por resurtir. Un número en gris es que no hay nada.', '?p=inicio', 'Inicio'); ?>
    <?php $paso('Reportes.', '¿Cómo nos fue? Ventas, utilidad, margen, la gráfica y los rankings por canal, cuenta de Mercado Libre y producto, con filtros.', '?p=reportes', 'Reportes'); ?>
    <?php $paso('Escanear.', 'Un botón por movimiento: Entrada, Salida, Devolución, Dañado, Ajuste (solo administrador), Chequeo y Contar anaquel.', '?p=escanear', 'Escanear'); ?>
    <?php $paso('Notas de venta.', 'Las ventas de WhatsApp: cliente, productos con precio, quién vendió, en qué teléfono y la tarjeta del pago. Marca "Es apartado" si paga en varias fechas.', '?p=nota_nueva', 'Nueva nota'); ?>
    <?php $paso('Por resurtir.', 'Lo que llegó a su mínimo, con el mínimo sugerido al lado (toca Aplicar para usarlo). Palomea lo que vas a comprar y toca Armar orden de compra.', '?p=resurtir', 'Por resurtir'); ?>
    <?php $paso('Campanita.', 'Las últimas alertas; cada una lleva a donde se resuelve. "Ver todas y configurar" abre la lista completa y sus reglas.', '?p=alertas', 'Alertas'); ?>
    <?php $paso('Ajustes (engrane).', 'Integraciones, Listas, Importar, Cuentas, Seguridad y Configuración.', '?p=ajustes', 'Ajustes'); ?>
    <?php if ($vista_guia === 'admin'): ?>
      <?php $paso('Seguridad.', 'Quién está conectado, qué hizo cada usuario (Por usuario) y la bitácora completa.' . ($principal ? ' La viñeta de arriba (junto a la campanita) cuenta lo que hizo el equipo desde tu última revisión.' : ''), '?p=seguridad&pestana=usuarios', 'Seguridad'); ?>
    <?php endif; ?>
  </ol>
</section>
<?php endif; ?>
