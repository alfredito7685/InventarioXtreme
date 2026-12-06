<?php
/**
 * Listas con registro propio: trabajadores, canales, cuentas ML, cuentas de pago, teléfonos de venta y paqueterías.
 * También la pantalla Clientes (?p=clientes, con $en_listas = false): misma tabla, sin las pestañas de Listas.
 */
$d = LISTAS_REGISTRO[$tab];
$col_principal = $d['columna'];
$en_listas = $en_listas ?? true;
$accion_url = $en_listas ? '?p=listas&amp;tab=' . e($tab) : '?p=clientes';
$es_cliente = $tab === 'cliente';
$es_trab = $tab === 'trabajador';
$es_canal = $tab === 'canal';
$titulo_usos = $d['usos_titulo'] ?? 'Ventas';

// Un campo del formulario (agregar o editar). $r = registro actual o [] al agregar.
$campo = function (string $c, array $def, array $r, bool $autofocus = false) use ($usuarios) {
    [$etiqueta, $tipo, $largo, $obligatorio] = $def;
    $v = $r[$c] ?? null;
    switch ($tipo) {
        case 'check': ?>
          <label class="check"><input type="checkbox" name="<?= e($c) ?>" value="1" <?= $v ? 'checked' : '' ?>> <?= e($etiqueta) ?></label>
        <?php break;
        case 'terminacion': ?>
          <label class="campo-corto"><?= e($etiqueta) ?> <span class="sutil">(4 dígitos)</span>
            <input name="<?= e($c) ?>" value="<?= e((string)$v) ?>" maxlength="4" pattern="\d{4}" inputmode="numeric" placeholder="1234"></label>
        <?php break;
        case 'numero': ?>
          <label class="campo-corto"><?= e($etiqueta) ?> <input type="number" name="<?= e($c) ?>" min="0" max="<?= (int)$largo ?>" value="<?= (int)$v ?>" inputmode="numeric"></label>
        <?php break;
        case 'usuario': ?>
          <label><?= e($etiqueta) ?> <span class="sutil">(opcional)</span>
            <select name="<?= e($c) ?>">
              <option value="">Sin cuenta</option>
              <?php foreach ($usuarios as $u):
                  // Solo cuentas libres, más la que ya tiene este trabajador.
                  if ($u['trabajador_id'] && (int)$u['trabajador_id'] !== (int)($r['id'] ?? 0)) continue; ?>
                <option value="<?= (int)$u['id'] ?>" <?= (int)$v === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['nombre'] . ' (' . $u['usuario'] . ')') ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php break;
        default: ?>
          <label class="campo-crece"><?= e($etiqueta) ?><?= $obligatorio ? ' <span class="rojo">*</span>' : ' <span class="sutil">(opcional)</span>' ?>
            <input type="<?= $tipo === 'email' ? 'email' : 'text' ?>" name="<?= e($c) ?>" value="<?= e((string)$v) ?>"
                   maxlength="<?= (int)$largo ?>" <?= $obligatorio ? 'required' : '' ?> <?= $autofocus ? 'autofocus' : '' ?>>
          </label>
        <?php
    }
};
?>
<?php if ($en_listas): ?>
<h1>Listas</h1>
<p class="sutil">Lo que se elige al registrar una venta, sin tener que teclearlo. Lo que ya se usa no se borra: se desactiva y deja de salir al capturar, pero sigue en filtros e historial.</p>

<nav class="pestanas" aria-label="Listas">
  <?php foreach (PESTANAS_LISTAS as $k => $t): ?>
    <a href="?p=listas&amp;tab=<?= $k ?>" class="pestana <?= $tab === $k ? 'activa' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?></a>
  <?php endforeach; ?>
</nav>
<?php else: ?>
<p><a href="?p=notas">← Volver a notas de venta</a></p>
<h1>Clientes</h1>
<p class="sutil">Los clientes de las notas de venta. Corrige aquí sus datos cuando haga falta: las notas (también las ya hechas) se muestran e imprimen con los datos de hoy. Un cliente con notas no se borra: se desactiva.</p>
<?php endif; ?>

<section class="tarjeta">
  <h2>Agregar <?= e($d['singular']) ?></h2>
  <form method="post" action="<?= $accion_url ?>" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="agregar">
    <?php foreach ($d['campos'] as $c => $def) $campo($c, $def, []); ?>
    <button class="btn btn-primario">Agregar</button>
  </form>
  <?php if ($tab === 'cuenta_ml'): ?>
    <p class="sutil">Después de agregarla, conéctala con Mercado Libre en <?php if (puede('integraciones')): ?><a href="?p=integraciones">Integraciones</a><?php else: ?>Integraciones (solo administración)<?php endif; ?> con el botón <strong>Conectar</strong>. Al conectar, inicia sesión en ML con la cuenta correcta.</p>
  <?php endif; ?>
</section>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <?php if ($en_listas): ?><input type="hidden" name="p" value="listas"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <?php else: ?><input type="hidden" name="p" value="clientes"><?php endif; ?>
    <input type="search" name="q" value="<?= e(is_scalar($_GET['q'] ?? null) ? $_GET['q'] : '') ?>" placeholder="Buscar en <?= e(mb_strtolower($d['plural'])) ?>">
    <button class="btn">Buscar</button>
  </form>
</div>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr>
    <th><?= e($d['campos'][$col_principal][0]) ?></th>
    <?php if ($es_trab): ?><th>Correo</th><th>Cuenta de acceso</th><?php endif; ?>
    <?php if ($es_canal): ?><th>Pide</th><?php endif; ?>
    <?php if ($es_cliente): ?><th>Datos</th><?php endif; ?>
    <th class="num"><?= e($titulo_usos) ?></th><th>Estado</th><th></th>
  </tr></thead>
  <tbody>
  <?php $columnas = 4 + ($es_trab ? 2 : 0) + ($es_canal ? 1 : 0) + ($es_cliente ? 1 : 0); ?>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="<?= $columnas ?>"><?php parcial('vacio', ['titulo' => 'Sin registros.', 'texto' => 'Agrega el primero con el formulario de arriba.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r): $id = (int)$r['id']; ?>
    <?php if ($editar === $id): ?>
    <tr>
      <td colspan="<?= $columnas ?>" class="celda-principal">
        <form method="post" action="<?= $accion_url ?>" class="fila-form sin-margen">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="editar"><input type="hidden" name="id" value="<?= $id ?>">
          <?php $primero = true; foreach ($d['campos'] as $c => $def) { $campo($c, $def, $r, $primero); $primero = false; } ?>
          <button class="btn btn-primario btn-chico">Guardar</button>
          <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => null])) ?>">Cancelar</a>
        </form>
      </td>
    </tr>
    <?php continue; endif; ?>
    <tr class="<?= $r['activo'] ? '' : 'fila-inactiva' ?>">
      <td data-etiqueta="Nombre" class="celda-principal"><strong><?= e($r[$col_principal]) ?></strong>
        <?php if (!empty($r['terminacion'])): ?><div class="mov-sub">Tarjeta ·· <?= e($r['terminacion']) ?></div><?php endif; ?>
        <?php if ($tab === 'linea_venta' && !empty($r['numero'])): ?><div class="mov-sub"><?= e($r['numero']) ?></div><?php endif; ?></td>
      <?php if ($es_trab): ?>
        <td data-etiqueta="Correo"><?= $r['email'] ? e($r['email']) : '<span class="sutil">—</span>' ?></td>
        <td data-etiqueta="Cuenta"><?= $r['usuario_id'] ? e($r['usuario_nombre'] . ' (' . $r['usuario_login'] . ')') : '<span class="sutil">Sin cuenta</span>' ?></td>
      <?php endif; ?>
      <?php if ($es_canal): ?>
        <td data-etiqueta="Pide">
          <?php foreach (['pide_cuenta_ml' => 'Cuenta ML', 'pide_numero_venta' => 'Número de venta', 'pide_telefono' => 'Teléfono'] as $b => $txt): ?>
            <?php if ($r[$b]): ?><span class="chip chip-mini"><?= e($txt) ?></span><?php endif; ?>
          <?php endforeach; ?>
          <?php if (!$r['pide_cuenta_ml'] && !$r['pide_numero_venta'] && !$r['pide_telefono']): ?><span class="sutil">Nada extra</span><?php endif; ?>
        </td>
      <?php endif; ?>
      <?php if ($es_cliente): ?>
        <td data-etiqueta="Datos"><?php $datos_cli = array_filter([$r['rfc'], $r['telefono'], $r['email']]); ?>
          <?= $datos_cli ? e(implode(' · ', $datos_cli)) : '<span class="sutil">—</span>' ?>
          <?php if ($r['direccion']): ?><div class="mov-sub"><?= e($r['direccion']) ?></div><?php endif; ?>
          <?php if ($r['direccion_envio']): ?><div class="mov-sub">ENVÍO: <?= e($r['direccion_envio']) ?></div><?php endif; ?>
          <?php if ($r['notas']): ?><div class="mov-sub"><?= e($r['notas']) ?></div><?php endif; ?></td>
      <?php endif; ?>
      <td data-etiqueta="<?= e($titulo_usos) ?>" class="num"><?= (int)$r['usos'] ?></td>
      <td data-etiqueta="Estado"><?= $r['activo'] ? 'Activo' : '<span class="chip chip-mini">Desactivado</span>' ?></td>
      <td class="der celda-accion acciones-fila">
        <a class="btn btn-chico" href="<?= e(url_pagina(['editar' => $id])) ?>">✎ Editar</a>
        <form method="post" action="<?= $accion_url ?>" class="en-linea">
          <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="<?= $r['activo'] ? 'desactivar' : 'activar' ?>">
          <button class="btn btn-chico"><?= $r['activo'] ? 'Desactivar' : 'Reactivar' ?></button>
        </form>
        <?php if ((int)$r['usos'] === 0): ?>
          <form method="post" action="<?= $accion_url ?>" class="en-linea" onsubmit="return confirm('¿Borrar? No se ha usado en ningún lado.')">
            <?= campo_csrf() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="accion" value="borrar">
            <button class="link-rojo">Borrar</button>
          </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
