<form method="post" class="tarjeta login">
  <h1><span class="logo-marca">XC</span> Inventario Xtremechiwas</h1>
  <?= campo_csrf() ?>
  <?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
  <label>Usuario <input name="usuario" autocomplete="username" autocapitalize="none" required autofocus></label>
  <label>Contraseña <input name="pass" type="password" autocomplete="current-password" required></label>
  <button class="btn btn-primario">Entrar</button>
</form>
