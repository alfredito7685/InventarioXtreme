<form method="post" class="tarjeta login">
  <?php $logo = logo_empresa(); ?>
  <h1><?php if ($logo !== ''): ?><img class="logo-img" src="<?= e($logo) ?>" alt=""><?php else: ?><span class="logo-marca"><?= e(iniciales_empresa()) ?></span><?php endif; ?> <?= e(sistema_nombre() . ' ' . empresa_nombre()) ?></h1>
  <?= campo_csrf() ?>
  <?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
  <label>Usuario <input name="usuario" autocomplete="username" autocapitalize="none" required autofocus></label>
  <label>Contraseña <input name="pass" type="password" autocomplete="current-password" required></label>
  <button class="btn btn-primario">Entrar</button>
</form>
