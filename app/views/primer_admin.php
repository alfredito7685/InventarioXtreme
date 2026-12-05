<form method="post" class="tarjeta login">
  <h1>Crear el primer administrador</h1>
  <p class="sutil">Esta pantalla solo aparece una vez, mientras no exista ningún usuario.</p>
  <?= campo_csrf() ?>
  <?php if ($error): ?><div class="aviso aviso-error"><?= e($error) ?></div><?php endif; ?>
  <label>Nombre <input name="nombre" required autofocus></label>
  <label>Usuario <input name="usuario" autocapitalize="none" required pattern="[a-zA-Z0-9._-]{3,50}"></label>
  <label>Correo (para recibir alertas) <input name="email" type="email"></label>
  <label>Contraseña (mínimo 10 caracteres) <input name="pass" type="password" minlength="10" required autocomplete="new-password"></label>
  <button class="btn btn-primario">Crear administrador</button>
</form>
