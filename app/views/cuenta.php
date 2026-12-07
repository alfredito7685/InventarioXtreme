<?php $u = usuario(); ?>
<h1>Mi cuenta</h1>
<form method="post" class="tarjeta form-grid" style="max-width:420px">
  <?= campo_csrf() ?>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <label>Nueva contraseña (mínimo 10 caracteres) <input name="nueva" type="password" minlength="10" required autocomplete="new-password"></label>
  <div><button class="btn btn-primario">Cambiar contraseña</button></div>
</form>

<?php if (telegram_activo()): $chat = telegram_chat_de((int)$u['id']); $es_admin = $u['rol'] === 'admin'; ?>
<section class="tarjeta" id="telegram" style="max-width:640px">
  <h2>Telegram</h2>
  <?php if ($chat): ?>
    <p>✓ Tu Telegram está ligado. <?= $es_admin ? 'Te llegan las alertas (de las reglas con el canal Telegram) y los avisos urgentes de integraciones, y ' : '' ?>puedes mandar las fotos de evidencia de los pedidos.</p>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="telegram" value="probar"><button class="btn">Mandar prueba</button></form>
    <form method="post" class="en-linea" onsubmit="return confirm('¿Quitar tu Telegram?')"><?= campo_csrf() ?><input type="hidden" name="telegram" value="quitar"><button class="btn">Quitar</button></form>
  <?php else: ?>
    <p class="sutil">Para mandar las fotos de evidencia de los pedidos<?= $es_admin ? ' y recibir las alertas' : '' ?>. Se abre el bot de la empresa: toca <strong>Iniciar</strong> y queda ligado. El enlace sirve una sola vez y vence en <?= TG_CODIGO_MIN ?> minutos.</p>
    <form method="post" target="_blank"><?= campo_csrf() ?><input type="hidden" name="telegram" value="ligar"><button class="btn btn-primario">Ligar Telegram</button></form>
  <?php endif; ?>
</section>
<?php endif; ?>
