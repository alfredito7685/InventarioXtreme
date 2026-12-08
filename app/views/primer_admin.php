<div class="acceso">
  <div class="acceso-marca">
    <span class="marca-sello" aria-hidden="true">XC</span>
    <h1>Bienvenido</h1>
    <p>Crea la cuenta del administrador. Esta pantalla solo aparece la primera vez.</p>
  </div>
  <form method="post" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <?php if ($error): ?><div class="aviso aviso-error" role="alert"><?= icono('aviso') ?><span><?= e($error) ?></span></div><?php endif; ?>
    <label>Tu nombre <input name="nombre" required autofocus autocomplete="name"></label>
    <label>Usuario para entrar <input name="usuario" autocapitalize="none" spellcheck="false" required pattern="[a-zA-Z0-9._\-]{3,50}" title="De 3 a 50 letras, números, punto, guion o guion bajo, sin espacios" autocomplete="username"></label>
    <label>Correo para recibir alertas <input name="email" type="email" autocomplete="email" placeholder="Opcional"></label>
    <label>Contraseña <input name="pass" type="password" minlength="10" required autocomplete="new-password"></label>
    <p class="ayuda">Mínimo 10 caracteres.</p>
    <button class="btn btn-primario btn-grande">Crear administrador</button>
  </form>
</div>
