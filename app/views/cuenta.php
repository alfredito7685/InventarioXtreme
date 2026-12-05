<h1>Mi cuenta</h1>
<form method="post" class="tarjeta form-grid" style="max-width:420px">
  <?= campo_csrf() ?>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <label>Nueva contraseña (mínimo 10 caracteres) <input name="nueva" type="password" minlength="10" required autocomplete="new-password"></label>
  <div><button class="btn btn-primario">Cambiar contraseña</button></div>
</form>
