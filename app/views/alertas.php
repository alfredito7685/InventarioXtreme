<?php $seg = function ($act) { ?>
<nav class="segmentos" aria-label="Alertas">
  <a href="?p=alertas" class="<?= $act === 'alertas' ? 'activo' : '' ?>">Alertas</a>
  <?php if (puede('reglas')): ?><a href="?p=reglas" class="<?= $act === 'reglas' ? 'activo' : '' ?>">Reglas de aviso</a><?php endif; ?>
</nav>
<?php }; ?>
<div class="encabezado"><div><h1>Alertas</h1><p class="bajada">Las de stock se cierran solas cuando entra mercancía o se corrige el conteo.</p></div></div>
<?php $seg('alertas'); ?>

<form class="filtros" method="get">
  <input type="hidden" name="p" value="alertas">
  <select name="estado" onchange="this.form.submit()" aria-label="Estado">
    <option value="abierta" <?= $estado === 'abierta' ? 'selected' : '' ?>>Abiertas</option>
    <option value="resuelta" <?= $estado === 'resuelta' ? 'selected' : '' ?>>Atendidas o resueltas</option>
  </select>
  <select name="regla" onchange="this.form.submit()" aria-label="Regla">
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
      <?php if ($estado === 'abierta'): ?><th style="width:1%"><input type="checkbox" data-todos="ids[]" aria-label="Seleccionar todas"></th><?php endif; ?>
      <th>Fecha</th><th>Alerta</th><th>Producto</th><th>SKU</th><th class="num">Stock</th><th class="num">Mínimo</th><th>Detalle</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="8" class="vacio"><?= $estado === 'abierta' ? 'Todo en orden: no hay alertas abiertas.' : 'No hay alertas resueltas.' ?></td></tr><?php endif; ?>
    <?php foreach ($rows as $a): ?>
      <tr>
        <?php if ($estado === 'abierta'): ?><td><input type="checkbox" name="ids[]" value="<?= (int)$a['id'] ?>" aria-label="Seleccionar"></td><?php endif; ?>
        <td class="fecha"><?= e(fecha_corta($a['creada'])) ?></td>
        <td><span style="display:inline-flex;align-items:center;gap:.5rem"><span class="punto <?= $a['tipo'] === 'agotado' ? 'punto-rojo' : 'punto-ambar' ?>"></span><?= e($a['regla']) ?></span></td>
        <td><a href="?p=producto&id=<?= (int)$a['pid'] ?>"><?= e($a['marca'] . ' ' . $a['modelo']) ?></a></td>
        <td class="mono"><?= e($a['sku']) ?></td>
        <td class="num"><span class="stock <?= (int)$a['stock'] <= 0 ? 'stock-rojo' : 'stock-ambar' ?>"><?= (int)$a['stock'] ?></span></td>
        <td class="num"><?= (int)$a['stock_min'] ?></td>
        <td class="sutil"><?= e($a['mensaje']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($estado === 'abierta' && $rows): ?>
    <p style="margin-top:1rem"><button class="btn btn-oscuro"><?= icono('ok') ?> Marcar seleccionadas como atendidas</button></p>
  <?php endif; ?>
</form>
