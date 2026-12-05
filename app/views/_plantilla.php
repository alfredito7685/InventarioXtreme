<?php
$u = usuario();
$menu = [];
if ($u) {
    if ($u['rol'] !== 'paqueteria') $menu['inicio'] = 'Inicio';
    $menu['escanear'] = 'Escanear';
    $menu['inventario'] = 'Inventario';
    if (puede('alertas')) $menu['alertas'] = 'Alertas';
    if (puede('sugeridos')) $menu['sugeridos'] = 'Mínimos sugeridos';
    if (puede('historial')) $menu['historial'] = 'Historial';
    if (puede('importar')) $menu['importar'] = 'Importar';
    if (puede('usuarios')) $menu['usuarios'] = 'Usuarios';
}
$actual = $_GET['p'] ?? 'inicio';
$n_alertas = $u && puede('alertas') ? contar_alertas_abiertas() : 0;
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e(token_csrf()) ?>">
<title><?= e($titulo ?? 'Inventario') ?> · Inventario Xtremechiwas</title>
<link rel="stylesheet" href="assets/app.css?v=1">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='6' fill='%23d9480f'/><path d='M7 9h2v14H7zm4 0h1v14h-1zm3 0h3v14h-3zm5 0h1v14h-1zm3 0h3v14h-3z' fill='white'/></svg>">
</head>
<body>
<?php if (empty($sin_menu)): ?>
<header class="barra">
  <a class="logo" href="?p=inicio"><span class="logo-marca">XC</span> Inventario</a>
  <button class="menu-btn" type="button" aria-label="Menú" onclick="document.body.classList.toggle('menu-abierto')">☰</button>
  <nav class="menu">
    <?php foreach ($menu as $k => $t): ?>
      <a href="?p=<?= $k ?>" class="<?= $actual === $k ? 'activo' : '' ?>"><?= e($t) ?><?php if ($k === 'alertas' && $n_alertas): ?> <span class="chip-rojo" id="badge-alertas"><?= $n_alertas ?></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="quien">
    <a href="?p=cuenta"><?= e($u['nombre']) ?></a> · <span class="rol"><?= e(NOMBRES_ROL[$u['rol']]) ?></span> · <a href="?p=salir">Salir</a>
  </div>
</header>
<?php endif; ?>
<main class="<?= !empty($sin_menu) ? 'centrado' : '' ?>">
  <?php foreach (flash() as [$tipo, $msg]): ?>
    <div class="aviso aviso-<?= e($tipo) ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?= $contenido ?>
</main>
<script src="assets/app.js?v=1"></script>
</body>
</html>
