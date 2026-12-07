<?php
/** Ajustes → Telegram (011): estado del bot y del webhook, y ajustes de las fotos de evidencia. */
$conectado = $webhook && ($webhook['url'] ?? '') === $url_webhook;
?>
<div class="titulo-fila"><h1>Telegram</h1></div>

<?php if (!telegram_activo()): ?>
  <section class="tarjeta" style="max-width:720px">
    <h2>Bot sin configurar</h2>
    <p>Sin bot no se mandan alertas por Telegram ni se reciben las fotos de evidencia de los pedidos; el resto de la app funciona igual.</p>
    <ol>
      <li>En Telegram busquen <strong>@BotFather</strong> y manden <code>/newbot</code>. Pónganle nombre (por ejemplo "Inventario Xtremechiwas") y un usuario que termine en <code>bot</code>.</li>
      <li>BotFather da un <strong>token</strong> (algo como <code>123456789:AA…</code>). Es secreto: va solo en <code>config.php</code> como <code>'telegram_bot_token'</code>.</li>
      <li>En <code>config.php</code> pongan también <code>'telegram_webhook_secret'</code>: una cadena aleatoria (ver <code>config.example.php</code>).</li>
      <li>Vuelvan aquí y toquen <strong>Conectar webhook</strong>. Después cada persona liga su Telegram en <strong>Mi cuenta</strong>.</li>
    </ol>
  </section>
<?php else: ?>
  <section class="tarjeta" style="max-width:720px">
    <h2>Bot</h2>
    <?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
    <dl class="datos-integracion">
      <dt>Bot</dt><dd><?= $bot ? '@' . e((string)($bot['username'] ?? '')) . ' · ' . e((string)($bot['first_name'] ?? '')) : '—' ?></dd>
      <dt>Webhook</dt><dd><?php if ($conectado): ?><span class="chip chip-mini verde">Conectado</span><?php elseif ($webhook && !empty($webhook['url'])): ?><span class="chip chip-mini chip-aviso">Apunta a otra dirección</span> <span class="mono sutil"><?= e((string)$webhook['url']) ?></span><?php else: ?><span class="chip chip-mini chip-aviso">Sin conectar</span><?php endif; ?></dd>
      <?php if ($webhook): ?>
        <dt>Pendientes en Telegram</dt><dd><?= (int)($webhook['pending_update_count'] ?? 0) ?></dd>
        <?php if (!empty($webhook['last_error_message'])): ?><dt>Último error</dt><dd class="rojo"><?= e((string)$webhook['last_error_message']) ?><?= !empty($webhook['last_error_date']) ? ' · ' . e(fecha_corta(date('Y-m-d H:i:s', (int)$webhook['last_error_date']))) : '' ?></dd><?php endif; ?>
      <?php endif; ?>
      <dt>Secreto del webhook</dt><dd><?= $secreto ? 'Configurado' : '<span class="rojo">Falta telegram_webhook_secret en config.php</span>' ?></dd>
      <dt>Personas ligadas</dt><dd><?= $ligados ?></dd>
      <dt>Fotos recibidas hoy</dt><dd><?= $hoy ?></dd>
    </dl>
    <p class="sutil">Dirección del webhook: <span class="mono"><?= e($url_webhook) ?></span></p>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="conectar"><button class="btn btn-primario" <?= $secreto ? '' : 'disabled' ?>><?= $conectado ? 'Volver a conectar' : 'Conectar webhook' ?></button></form>
    <?php if ($webhook && !empty($webhook['url'])): ?>
      <form method="post" class="en-linea" onsubmit="return confirm('¿Desconectar el webhook? El bot deja de recibir mensajes y fotos.')"><?= campo_csrf() ?><input type="hidden" name="accion" value="desconectar"><button class="btn">Desconectar</button></form>
    <?php endif; ?>
  </section>
<?php endif; ?>

<form method="post" class="tarjeta form-grid" style="max-width:720px">
  <?= campo_csrf() ?><input type="hidden" name="accion" value="ajustes">
  <h2>Fotos de evidencia</h2>
  <p class="sutil">Telegram guarda las fotos; la app guarda solo su referencia y las trae al abrirlas. Solo se guarda copia en el servidor de los pedidos con reclamo o devolución (para mandarlas a Mercado Libre).</p>
  <label>Días que se guardan las copias locales <input type="number" name="dias" min="1" max="3650" value="<?= $dias ?>" class="campo-corto num"></label>
  <label class="check"><input type="checkbox" name="exigir" value="1" <?= $exigir ? 'checked' : '' ?>> Exigir las 3 fotos de empaque para marcar un pedido como entregado</label>
  <div><button class="btn btn-primario">Guardar</button></div>
</form>
