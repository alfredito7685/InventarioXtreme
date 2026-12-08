<?php $r = $editar ?: ['id' => 0, 'nombre' => '', 'usuario' => '', 'email' => '', 'rol' => 'bodega', 'activo' => 1]; ?>
<div class="encabezado"><div><h1>Usuarios</h1><p class="bajada">Cada persona entra con su usuario y solo ve lo que su rol permite.</p></div></div>
<div class="dos-col">
<section class="tarjeta">
  <h2><?= $r['id'] ? 'Editar usuario' : 'Nuevo usuario' ?></h2>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?>
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>Nombre <input name="nombre" value="<?= e($r['nombre']) ?>" required></label>
    <label>Usuario <input name="usuario" value="<?= e($r['usuario']) ?>" required autocapitalize="none" pattern="[a-zA-Z0-9._\-]{3,50}"></label>
    <label>Correo (para alertas) <input name="email" type="email" value="<?= e($r['email']) ?>"></label>
    <label>Rol
      <select name="rol"><?php foreach (NOMBRES_ROL as $k => $t): ?><option value="<?= $k ?>" <?= $r['rol'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    </label>
    <label>Contraseña <?= $r['id'] ? '(vacía = no cambiar)' : '' ?> <input name="pass" type="password" minlength="10" autocomplete="new-password" <?= $r['id'] ? '' : 'required' ?>></label>
    <label class="check"><input type="checkbox" name="activo" <?= $r['activo'] ? 'checked' : '' ?>> Activo</label>
    <div><button class="btn btn-primario">Guardar</button> <?php if ($r['id']): ?><a class="btn" href="?p=usuarios">Nuevo</a><?php endif; ?></div>
  </form>
  <h3>Qué puede hacer cada rol</h3>
  <ul class="sutil">
    <li><strong>Administrador:</strong> todo, incluso importar, usuarios y deshacer cualquier movimiento.</li>
    <li><strong>Compras:</strong> ver inventario, entradas, verificar, crear y editar productos, alertas y mínimos sugeridos.</li>
    <li><strong>Bodega:</strong> entradas, salidas, devoluciones, conteos, verificar, ver alertas y deshacer lo suyo de los últimos 15 minutos.</li>
    <li><strong>Paquetería:</strong> salidas, verificar y deshacer lo suyo de los últimos 15 minutos.</li>
  </ul>
</section>
<section class="tarjeta">
  <h2>Equipo</h2>
  <div class="tabla-scroll"><table class="tabla">
    <thead><tr><th>Nombre</th><th>Usuario</th><th>Rol</th><th>Correo</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $x): ?>
      <tr class="<?= $x['activo'] ? '' : 'tachado' ?>">
        <td><?= e($x['nombre']) ?></td><td class="mono"><?= e($x['usuario']) ?></td><td><?= e(NOMBRES_ROL[$x['rol']]) ?></td>
        <td><?= e($x['email']) ?></td><td class="der"><a href="?p=usuarios&id=<?= (int)$x['id'] ?>">Editar</a></td>
      </tr>
    <?php endforeach; ?>
  </tbody></table></div>
</section>
</div>
