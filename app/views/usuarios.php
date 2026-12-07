<?php
/** Cuentas (5.10): lista con buscador y filtros; formulario para crear o editar. */
$r = $editar ?: ['id' => 0, 'nombre' => '', 'usuario' => '', 'email' => '', 'rol' => 'bodega', 'activo' => 1];
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
$soy_principal = es_admin_principal((int)$quien['id']);
$principal_id = admin_principal_id();
// Un administrador que no es el principal no puede dar ni quitar el rol de administrador.
$roles_elegibles = $soy_principal || ($r['id'] && $r['rol'] === 'admin' && (int)$r['id'] === (int)$quien['id']) ? NOMBRES_ROL : array_diff_key(NOMBRES_ROL, ['admin' => 1]);
?>
<div class="titulo-fila">
  <h1>Cuentas <span class="sutil"><?= $total ?> <?= $total === 1 ? 'cuenta' : 'cuentas' ?></span></h1>
  <div class="acciones"><a class="btn btn-primario" href="?p=usuarios&amp;nueva=1">+ Nueva cuenta</a></div>
</div>
<p class="sutil">Quién puede entrar al sistema y con qué rol. Solo el <strong>administrador principal</strong> crea o cambia cuentas de administrador.</p>

<?php if ($mostrar_form): ?>
<section class="tarjeta" style="margin-bottom:1rem">
  <h2><?= $r['id'] ? 'Editar cuenta de ' . e($r['nombre']) : 'Nueva cuenta' ?></h2>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?>
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>Nombre <input name="nombre" value="<?= e($r['nombre']) ?>" maxlength="100" required></label>
    <label>Usuario <input name="usuario" value="<?= e($r['usuario']) ?>" required autocapitalize="none" pattern="[a-zA-Z0-9._-]{3,50}"></label>
    <label>Correo (para alertas) <input name="email" type="email" maxlength="150" value="<?= e((string)$r['email']) ?>"></label>
    <label>WhatsApp (para alertas) <input name="telefono" type="tel" inputmode="tel" maxlength="20" placeholder="10 dígitos" value="<?= e((string)($r['telefono'] ?? '')) ?>"></label>
    <label>Rol
      <select name="rol"><?php foreach ($roles_elegibles as $k => $t): ?><option value="<?= $k ?>" <?= $r['rol'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    </label>
    <label>Contraseña <?= $r['id'] ? '(vacía = no cambiar)' : '(mínimo 10 caracteres)' ?> <input name="pass" type="password" minlength="10" autocomplete="new-password" <?= $r['id'] ? '' : 'required' ?>></label>
    <label class="check"><input type="checkbox" name="activo" <?= $r['activo'] ? 'checked' : '' ?> <?= (int)$r['id'] === (int)$quien['id'] ? 'disabled' : '' ?>> Activa</label>
    <?php if ((int)$r['id'] === (int)$quien['id']): ?><input type="hidden" name="activo" value="1"><?php endif; ?>
    <?php if (!$es_trabajador): ?>
      <label class="check"><input type="checkbox" name="trabajador" <?= $r['id'] ? '' : 'checked' ?>> Crear también como trabajador (aparece en Vendedor y Quién saca al registrar ventas)</label>
    <?php else: ?>
      <p class="sutil">Ya está en la lista de trabajadores.</p>
    <?php endif; ?>
    <?php if ($r['id']): ?><p class="sutil">Al desactivar la cuenta o cambiarle la contraseña, sus sesiones abiertas se cierran al instante.</p><?php endif; ?>
    <div><button class="btn btn-primario">Guardar</button> <a class="btn" href="?p=usuarios">Cancelar</a></div>
  </form>
  <details class="sutil" style="margin-top:.8rem">
    <summary>Qué puede hacer cada rol</summary>
    <ul>
      <li><strong>Administrador principal:</strong> el dueño. Todo, y es el único que crea o cambia cuentas de administrador y pasa su cargo a otro.</li>
      <li><strong>Administrador:</strong> todo, incluso el dinero, cuentas (que no sean de administrador), seguridad, configuración, cancelar ventas, deshacer movimientos, hacer Ajustes de existencia y aprobar los conteos de anaquel (es el único).</li>
      <li><strong>Compras:</strong> reportes, productos con costo y precio, entradas, registrar ventas, listas, por resurtir, órdenes de compra, alertas y mínimos sugeridos.</li>
      <li><strong>Bodega:</strong> Escanear (entrada, devolución, dañado, chequeo), surtir pedidos, Contar anaquel y buscar productos. No ve precios, utilidad, compras ni ajustes.</li>
      <li><strong>Paquetería:</strong> empacar y entregar pedidos. No ve Full, entradas, compras, precios ni ajustes.</li>
      <li><strong>Full (Mercado Libre):</strong> el área de Full. Por modelo (SKU por cuenta, mínimos en Full), armar, preparar y enviar envíos a Full, retornos y ligar publicaciones. No ve precios ni ajustes.</li>
    </ul>
  </details>
</section>
<?php endif; ?>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="usuarios">
    <?php foreach (['rol', 'activo'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Busca por nombre, usuario o correo" autocomplete="off">
  </form>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => $filtros]); ?>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Estado</th><th>Último acceso</th><th></th></tr></thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Sin cuentas con esos filtros.', 'texto' => 'Quita los filtros o busca otro nombre.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $x): $yo = (int)$x['id'] === (int)$quien['id']; ?>
    <tr class="<?= $x['activo'] ? '' : 'tachado' ?>">
      <td class="celda-principal"><?= e($x['nombre']) ?><?= $yo ? ' <span class="sutil">(tú)</span>' : '' ?><div class="mov-sub mono"><?= e($x['usuario']) ?></div></td>
      <td data-etiqueta="Correo"><?= e((string)$x['email']) ?></td>
      <td data-etiqueta="Rol"><?= (int)$x['id'] === $principal_id ? '<strong>Administrador principal</strong>' : e(NOMBRES_ROL[$x['rol']] ?? $x['rol']) ?>
        <?php if ($soy_principal && $x['rol'] === 'admin' && $x['activo'] && (int)$x['id'] !== $principal_id): ?>
          <form method="post" class="en-linea" onsubmit="return confirm('¿Pasar el cargo de administrador principal a <?= e(addslashes($x['nombre'])) ?>? Dejarás de poder cambiar cuentas de administrador.')">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="principal"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
            <button class="link">Hacer principal</button>
          </form>
        <?php endif; ?></td>
      <td data-etiqueta="Estado"><?= $x['activo'] ? 'Activa' . ((int)$x['sesiones'] ? ' · <span class="chip chip-mini">' . (int)$x['sesiones'] . ' abierta' . ((int)$x['sesiones'] === 1 ? '' : 's') . '</span>' : '') : '<span class="chip chip-mini">Inactiva</span>' ?></td>
      <td data-etiqueta="Último acceso"><?= $x['ultimo_acceso'] ? e(hace_tiempo($x['ultimo_acceso'])) : '<span class="sutil">Nunca</span>' ?></td>
      <td class="der celda-accion"><a href="?p=usuarios&amp;id=<?= (int)$x['id'] ?>">Editar</a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
