<?php $u = usuario(); ?>
<h1>Mi cuenta</h1>
<form method="post" class="tarjeta form-grid" style="max-width:420px">
  <?= campo_csrf() ?>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <label>Nueva contraseña (mínimo 10 caracteres) <input name="nueva" type="password" minlength="10" required autocomplete="new-password"></label>
  <div><button class="btn btn-primario">Cambiar contraseña</button></div>
</form>

<?php if ($u['rol'] === 'admin'): $chat = telegram_chat_de((int)$u['id']); ?>
<section class="tarjeta" id="telegram" style="max-width:640px">
  <h2>Avisos por Telegram</h2>
  <?php if (!telegram_activo()): ?>
    <p class="sutil">Todavía no hay bot de Telegram. Se crea una vez con @BotFather y su token se pone en <code>config.php</code> (<code>telegram_bot_token</code>); ver LEEME → Avisos por Telegram.</p>
  <?php elseif ($chat): ?>
    <p>✓ Tu Telegram está ligado: aquí te llegan las alertas (de las reglas con el canal Telegram) y los avisos urgentes de integraciones.</p>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="telegram" value="probar"><button class="btn">Mandar prueba</button></form>
    <form method="post" class="en-linea" onsubmit="return confirm('¿Dejar de recibir avisos por Telegram?')"><?= campo_csrf() ?><input type="hidden" name="telegram" value="quitar"><button class="btn">Quitar</button></form>
  <?php else: $codigo = telegram_codigo_ligar(); $bot = telegram_bot_usuario(); ?>
    <ol>
      <li><?php if ($bot !== ''): ?><a class="btn btn-primario" href="https://t.me/<?= e($bot) ?>?start=<?= e($codigo) ?>" target="_blank" rel="noopener">Abrir el bot en Telegram</a> y toca <strong>Iniciar</strong>.<?php else: ?>Abre el bot de la empresa en Telegram.<?php endif; ?>
        <div class="sutil">Si no aparece el botón Iniciar, mándale este código: <strong class="mono"><?= e($codigo) ?></strong></div></li>
      <li><form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="telegram" value="ligar"><button class="btn">Ya lo mandé</button></form></li>
    </ol>
  <?php endif; ?>
</section>
<?php endif; ?>
