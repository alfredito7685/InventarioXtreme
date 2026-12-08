<div class="acceso">
  <div class="acceso-marca">
    <span class="marca-sello" aria-hidden="true">XC</span>
    <h1>Inventario</h1>
    <p>Xtreme Chiwas</p>
  </div>
  <form method="post" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <?php if ($error): ?><div class="aviso aviso-error" role="alert"><?= icono('aviso') ?><span><?= e($error) ?></span></div><?php endif; ?>
    <label>Usuario <input name="usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
    <label>Contraseña <input name="pass" type="password" autocomplete="current-password" required></label>
    <button class="btn btn-primario btn-grande">Entrar</button>
  </form>
</div>
