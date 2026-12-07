<?php
/** Imprimir guías de Mercado Libre (Fase B): las de los pedidos listos para enviar, de todas las cuentas o de una. */
?>
<div class="titulo-fila">
  <h1>Imprimir guías <span class="sutil"><?= count($ventas) ?> listas</span></h1>
  <div class="acciones"><a class="btn" href="?p=salidas">‹ Pedidos</a></div>
</div>
<p class="sutil">Guías de Mercado Libre de los pedidos listos para enviar (no Full). Salen en un PDF, o en ZPL para impresora Zebra. Mercado Libre las entrega de 50 en 50; si hay de varias cuentas, se descargan juntas en un ZIP.</p>

<form method="get" class="barra-herramientas">
  <input type="hidden" name="p" value="guias">
  <label>Cuenta
    <select name="cuenta" onchange="this.form.submit()">
      <option value="0">Todas</option>
      <?php foreach ($cuentas as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $f['cuenta'] ? 'selected' : '' ?>><?= e($c['alias']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Envío
    <select name="logistica" onchange="this.form.submit()">
      <?php foreach (LOGISTICAS_GUIA as $k => $t): ?><option value="<?= e($k) ?>" <?= $k === $f['logistica'] ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Mostrar
    <select name="solo_nuevas" onchange="this.form.submit()">
      <option value="1" <?= $f['solo_nuevas'] ? 'selected' : '' ?>>Solo sin imprimir</option>
      <option value="0" <?= !$f['solo_nuevas'] ? 'selected' : '' ?>>Todas (reimprimir)</option>
    </select>
  </label>
</form>

<form method="post">
  <?= campo_csrf() ?>
  <input type="hidden" name="cuenta" value="<?= (int)$f['cuenta'] ?>"><input type="hidden" name="logistica" value="<?= e($f['logistica']) ?>">
  <?php if ($f['solo_nuevas']): ?><input type="hidden" name="solo_nuevas" value="1"><?php endif; ?>
  <?php if ($ventas): ?>
    <div class="barra-masiva">
      <label class="check"><input type="checkbox" data-todos="ids[]" checked> Todas</label>
      <label>Formato <select name="formato"><option value="pdf">PDF</option><option value="zpl2">ZPL (Zebra)</option></select></label>
      <button class="btn btn-primario">Descargar guías</button>
    </div>
  <?php endif; ?>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th class="col-check"></th><th>Pedido</th><th>Cuenta</th><th>Envío</th><th>Sale</th><th>Etapa</th><th>Guía</th></tr></thead>
    <tbody>
    <?php if (!$ventas): ?>
      <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'No hay guías por imprimir.', 'texto' => $f['solo_nuevas'] ? 'Todas las guías listas ya se imprimieron. Elige "Todas (reimprimir)" para volver a sacarlas.' : 'Cuando Mercado Libre deje una guía lista para imprimir aparecerá aquí.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($ventas as $v): ?>
      <tr>
        <td class="col-check"><input type="checkbox" name="ids[]" value="<?= (int)$v['id'] ?>" checked aria-label="Incluir <?= e($v['folio']) ?>"></td>
        <td class="celda-principal"><a href="?p=venta&amp;id=<?= (int)$v['id'] ?>"><strong class="mono"><?= e($v['folio']) ?></strong></a><div class="mov-sub mono">ML <?= e((string)$v['numero_venta']) ?><?= isset($v['envio_n']) ? ' · envío ' . e($v['envio_n']) : '' ?></div></td>
        <td data-etiqueta="Cuenta"><?= e($v['cuenta']) ?></td>
        <td data-etiqueta="Envío"><?= e(LOGISTICAS_GUIA[(string)$v['logistica']] ?? (string)$v['logistica']) ?></td>
        <td data-etiqueta="Sale" class="<?= $v['fecha_limite_despacho'] && strtotime($v['fecha_limite_despacho']) < time() ? 'rojo fuerte' : '' ?>"><?= e(texto_despacho($v['fecha_limite_despacho']) ?? '—') ?></td>
        <td data-etiqueta="Etapa"><?= e(etiqueta_estado_venta($v['estado'])) ?></td>
        <td data-etiqueta="Guía"><?= $v['guia_impresa'] ? 'Impresa ' . e(hace_tiempo($v['guia_impresa'])) : ($v['ml_envio_subestado'] === 'printed' ? 'Impresa en ML' : '<span class="chip chip-mini chip-aviso">Sin imprimir</span>') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</form>
