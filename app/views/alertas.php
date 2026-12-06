<div class="titulo-fila">
  <h1>Alertas</h1>
  <div class="acciones">
    <?php if (puede('reglas')): ?><a class="btn btn-primario" href="?p=reglas">Crear y editar alertas</a><?php endif; ?>
  </div>
</div>

<form class="filtros" method="get">
  <input type="hidden" name="p" value="alertas">
  <select name="estado" onchange="this.form.submit()">
    <option value="abierta" <?= $estado === 'abierta' ? 'selected' : '' ?>>Abiertas</option>
    <option value="resuelta" <?= $estado === 'resuelta' ? 'selected' : '' ?>>Atendidas o resueltas</option>
  </select>
  <select name="regla" onchange="this.form.submit()">
    <option value="">Todas las alertas</option>
    <?php foreach ($reglas as $r): ?>
      <option value="<?= (int)$r['id'] ?>" <?= ($_GET['regla'] ?? '') == $r['id'] ? 'selected' : '' ?>><?= e($r['nombre']) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<form method="post">
  <?= campo_csrf() ?>
  <div class="tabla-scroll">
  <table class="tabla">
    <thead><tr>
      <?php if ($estado === 'abierta'): ?><th><input type="checkbox" data-todos="ids[]" aria-label="Seleccionar todas"></th><?php endif; ?>
      <th>Fecha</th><th>Alerta</th><th>Producto</th><th>SKU</th><th class="num">Stock</th><th class="num">Mínimo</th><th>Detalle</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="8" class="sutil">No hay alertas <?= $estado === 'abierta' ? 'abiertas' : 'resueltas' ?>.</td></tr><?php endif; ?>
    <?php foreach ($rows as $a): ?>
      <tr class="<?= $a['tipo'] === 'agotado' ? 'fila-rojo' : '' ?>">
        <?php if ($estado === 'abierta'): ?><td><input type="checkbox" name="ids[]" value="<?= (int)$a['id'] ?>"></td><?php endif; ?>
        <td><?= e(fecha_corta($a['creada'])) ?></td>
        <td><?= e($a['regla']) ?></td>
        <td><a href="?p=producto&id=<?= (int)$a['pid'] ?>"><?= e(trim(($a['marca'] ?? '') . ' ' . $a['nombre'])) ?></a></td>
        <td class="mono"><?= e($a['sku']) ?></td>
        <td class="num"><?= (int)$a['stock'] ?></td>
        <td class="num"><?= (int)$a['stock_min'] ?: '—' ?></td>
        <td><?= e($a['mensaje']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($estado === 'abierta' && $rows): ?>
    <p><button class="btn">Marcar seleccionadas como atendidas</button>
    <span class="sutil">Las de stock se cierran solas cuando entra mercancía.</span></p>
  <?php endif; ?>
</form>
