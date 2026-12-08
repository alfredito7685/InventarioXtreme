<div class="encabezado"><div><h1>Mi cuenta</h1><p class="bajada"><?= e(usuario()['nombre']) ?> · <?= e(NOMBRES_ROL[usuario()['rol']]) ?></p></div></div>
<form method="post" class="tarjeta form-grid" style="max-width:460px">
  <h2>Cambiar contraseña</h2>
  <?= campo_csrf() ?>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <label>Nueva contraseña <input name="nueva" type="password" minlength="10" required autocomplete="new-password"></label>
  <p class="ayuda">Mínimo 10 caracteres.</p>
  <div><button class="btn btn-primario">Cambiar contraseña</button></div>
</form>
