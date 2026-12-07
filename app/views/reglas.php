<?php
$r = $editar ?: ['id' => 0, 'nombre' => '', 'tipo' => 'stock_minimo', 'alcance' => 'todos', 'alcance_valor' => '', 'umbral' => '', 'roles' => 'admin,compras', 'correos' => '', 'canales' => 'correo', 'activa' => 1];
$roles_sel = array_map('trim', explode(',', $r['roles']));
$canales_sel = array_map('trim', explode(',', (string)($r['canales'] ?? 'correo')));
$alc = function ($x) {
    return match ($x['alcance']) { 'linea' => 'Línea: ' . $x['alcance_valor'], 'marca' => 'Marca: ' . $x['alcance_valor'], 'sku' => 'SKU: ' . $x['alcance_valor'], default => 'Todos los productos' };
};
?>
<p><a href="?p=alertas">← Alertas</a></p>
<h1>Crear y editar alertas</h1>

<div class="dos-col">
<section class="tarjeta">
  <h2><?= $r['id'] ? 'Editar alerta' : 'Nueva alerta' ?></h2>
  <form method="post" class="form-grid" id="form-regla">
    <?= campo_csrf() ?>
    <input type="hidden" name="accion" value="guardar">
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>¿Cuándo avisar?
      <select name="tipo" id="tipo-regla">
        <?php foreach (TIPOS_ALERTA as $k => [$nom, $desc, $num]): ?>
          <option value="<?= $k ?>" data-desc="<?= e($desc) ?>" data-num="<?= $num ? 1 : 0 ?>" <?= $r['tipo'] === $k ? 'selected' : '' ?>><?= e($nom) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <p class="sutil" id="desc-regla"></p>
    <label id="lbl-umbral">Número <input name="umbral" type="number" step="1" min="0" value="<?= e($r['umbral'] !== null && $r['umbral'] !== '' ? (int)$r['umbral'] : '') ?>"></label>
    <label>¿A qué productos?
      <select name="alcance" id="alcance">
        <option value="todos" <?= $r['alcance'] === 'todos' ? 'selected' : '' ?>>Todos</option>
        <option value="linea" <?= $r['alcance'] === 'linea' ? 'selected' : '' ?>>Una línea (todas sus marcas)</option>
        <option value="marca" <?= $r['alcance'] === 'marca' ? 'selected' : '' ?>>Una marca</option>
        <option value="sku" <?= $r['alcance'] === 'sku' ? 'selected' : '' ?>>Un SKU</option>
      </select>
    </label>
    <label id="lbl-alcance">Línea, marca o SKU <input name="alcance_valor" value="<?= e($r['alcance_valor']) ?>"></label>
    <fieldset><legend>¿A quién le llega?</legend>
      <?php foreach (NOMBRES_ROL as $k => $t): ?>
        <label class="check"><input type="checkbox" name="roles[]" value="<?= $k ?>" <?= in_array($k, $roles_sel, true) ? 'checked' : '' ?>> <?= e($t) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <fieldset><legend>¿Por dónde avisa?</legend>
      <?php foreach (CANALES_ALERTA as $k => $t): ?>
        <label class="check"><input type="checkbox" name="canales[]" value="<?= $k ?>" <?= in_array($k, $canales_sel, true) ? 'checked' : '' ?>> <?= e($t) ?></label>
      <?php endforeach; ?>
      <small class="ayuda">WhatsApp llega al número de cada cuenta (en Cuentas). Por ahora solo queda en el registro del servidor: el envío real se conecta después.</small>
    </fieldset>
    <label>Correos extra (separados por coma) <input name="correos" value="<?= e($r['correos']) ?>" placeholder="compras@xtremechiwas.com"></label>
    <label>Nombre de la alerta (opcional) <input name="nombre" value="<?= e($r['nombre']) ?>"></label>
    <label class="check"><input type="checkbox" name="activa" <?= $r['activa'] ? 'checked' : '' ?>> Activa</label>
    <div><button class="btn btn-primario">Guardar alerta</button> <?php if ($r['id']): ?><a href="?p=reglas" class="btn">Nueva</a><?php endif; ?></div>
  </form>
</section>

<section class="tarjeta">
  <h2>Alertas configuradas</h2>
  <table class="tabla">
    <tr><th>Alerta</th><th>Aplica a</th><th>Avisa a</th><th class="num">Abiertas</th><th></th></tr>
    <?php foreach ($reglas as $x): ?>
      <tr class="<?= $x['activa'] ? '' : 'tachado' ?>">
        <td><strong><?= e($x['nombre']) ?></strong><?php $sub = (TIPOS_ALERTA[$x['tipo']][0] !== $x['nombre'] ? TIPOS_ALERTA[$x['tipo']][0] : '') . ($x['umbral'] !== null ? ($x['tipo'] === 'sin_movimiento' || $x['tipo'] === 'baja_acelerada' ? ' · ' . (int)$x['umbral'] . ' días' : ' · ' . (int)$x['umbral'] . ' piezas') : ''); if ($sub !== ''): ?><br><span class="sutil"><?= e(ltrim($sub, ' ·')) ?></span><?php endif; ?></td>
        <td><?= e($alc($x)) ?></td>
        <td><?= e(implode(', ', array_map(fn($k) => NOMBRES_ROL[trim($k)] ?? $k, explode(',', $x['roles'])))) ?><?= $x['correos'] ? '<br><span class="sutil">' . e($x['correos']) . '</span>' : '' ?><br><span class="sutil">Por <?= e(texto_canales_alerta((string)($x['canales'] ?? 'correo'))) ?></span></td>
        <td class="num"><a href="?p=alertas&regla=<?= (int)$x['id'] ?>"><?= (int)$x['abiertas'] ?></a></td>
        <td class="der">
          <a href="?p=reglas&id=<?= (int)$x['id'] ?>">Editar</a>
          <form method="post" class="en-linea" onsubmit="return confirm('¿Borrar esta alerta y su historial?')">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="borrar"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
            <button class="link-rojo">Borrar</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
  <form method="post" style="margin-top:1rem">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="revisar_ahora">
    <button class="btn">Revisar todo el inventario ahora</button>
  </form>
</section>
</div>

<?php if (usuario()['rol'] === 'admin'): ?>
<section class="tarjeta">
  <h2>Ajustes de cálculo</h2>
  <form method="post" class="form-grid form-4">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="ajustes">
    <label>Días que tarda el reabasto <input name="dias_reabasto" type="number" min="1" max="365" value="<?= e(ajuste_app('dias_reabasto', 30)) ?>"></label>
    <label>Días de historial para el promedio <input name="dias_historial" type="number" min="14" max="365" value="<?= e(ajuste_app('dias_historial', 60)) ?>"></label>
    <label>"Baja acelerada" = vende X veces más que lo normal <input name="factor_acelerada" type="number" step="0.5" min="1" max="20" value="<?= e(ajuste_app('factor_acelerada', 2)) ?>"></label>
    <label>…y al menos estas piezas en 7 días <input name="min_piezas_acelerada" type="number" min="1" max="1000" value="<?= e(ajuste_app('min_piezas_acelerada', 3)) ?>"></label>
    <div><button class="btn">Guardar ajustes</button></div>
  </form>
</section>
<?php endif; ?>

<script>
(function () {
  var t = document.getElementById('tipo-regla'), a = document.getElementById('alcance');
  function act() {
    var o = t.options[t.selectedIndex];
    document.getElementById('desc-regla').textContent = o.dataset.desc;
    document.getElementById('lbl-umbral').hidden = o.dataset.num !== '1';
    document.getElementById('lbl-alcance').hidden = a.value === 'todos';
  }
  t.addEventListener('change', act); a.addEventListener('change', act); act();
})();
</script>
