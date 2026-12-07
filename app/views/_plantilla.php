<?php
$u = usuario();
$menu = [];
if ($u) {
    // Entradas, devoluciones y dañados viven dentro de Escanear; mínimos sugeridos dentro de Por resurtir;
    // las alertas en la campanita de arriba. La vista operativa (bodega, paquetería) solo ve Pedidos y Conteo físico.
    if (puede('dashboard')) $menu['inicio'] = 'Panel';
    if (puede_alguno('entrada', 'salida', 'devolucion', 'ajuste', 'danado')) $menu['escanear'] = 'Escanear';
    if (puede('editar_producto') || puede('dashboard')) $menu['inventario'] = 'Productos';
    if (puede_alguno('ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar')) $menu['salidas'] = 'Pedidos';
    if (puede('ventas_registrar')) $menu['notas'] = 'Notas de venta';
    if (puede_alguno('full_planear', 'full_preparar')) $menu['full'] = 'Envíos a Full';
    if (puede('resurtir')) $menu['resurtir'] = 'Por resurtir';
    if (puede('compras')) $menu['compras'] = 'Órdenes de compra';
    if (puede('conteo')) $menu['conteo'] = 'Conteo físico';
    if (puede_alguno('integraciones', 'ligar_publicaciones')) $menu['integraciones'] = 'Integraciones';
    if (puede('historial')) $menu['historial'] = 'Historial';
    if (puede('listas')) $menu['listas'] = 'Listas';
    if (puede('importar')) $menu['importar'] = 'Importar';
    if (puede('cuentas')) $menu['usuarios'] = 'Cuentas';
    if (puede('seguridad')) $menu['seguridad'] = 'Seguridad';
    if (puede('configuracion')) $menu['configuracion'] = 'Configuración';
}
$actual = $_GET['p'] ?? 'inicio';
if ($actual === 'producto') $actual = 'inventario'; // la ficha de un producto vive dentro de Productos
if (in_array($actual, ['venta', 'venta_nueva', 'venta_editar', 'venta_validar'], true)) $actual = 'salidas';
if (in_array($actual, ['nota_nueva', 'nota_editar', 'clientes'], true)) $actual = 'notas';
if (in_array($actual, ['entradas', 'devoluciones', 'danados'], true)) $actual = 'escanear';
if ($actual === 'sugeridos') $actual = 'resurtir';
$contadores = $u ? contadores_menu() : [];
$empresa = empresa_nombre();
$sistema = sistema_nombre();
$logo = logo_empresa();
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e(token_csrf()) ?>">
<title><?= e($titulo ?? $sistema) ?> · <?= e($sistema . ' ' . $empresa) ?></title>
<link rel="stylesheet" href="assets/app.css?v=15">
<?php /* defer: se ejecutan en orden después de leer la página; los scripts de cada vista también usan defer. */ ?>
<script src="assets/app.js?v=6" defer></script>
<script src="assets/escaner.js?v=2" defer></script>
<?php if ($logo !== ''): ?><link rel="icon" href="<?= e($logo) ?>"><?php else: ?><link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='6' fill='%23d9480f'/><path d='M7 9h2v14H7zm4 0h1v14h-1zm3 0h3v14h-3zm5 0h1v14h-1zm3 0h3v14h-3z' fill='white'/></svg>"><?php endif; ?>
<?= estilo_empresa() ?>
</head>
<body<?= $u ? ' data-con-sesion' : '' ?>>
<?php if (empty($sin_menu)): ?>
<header class="barra">
  <a class="logo" href="?p=inicio"><?php if ($logo !== ''): ?><img class="logo-img" src="<?= e($logo) ?>" alt="<?= e($empresa) ?>"><?php else: ?><span class="logo-marca"><?= e(iniciales_empresa()) ?></span><?php endif; ?> <?= e($sistema) ?></a>
  <button class="menu-btn" type="button" aria-label="Menú" onclick="document.body.classList.toggle('menu-abierto')">☰</button>
  <nav class="menu">
    <?php foreach ($menu as $k => $t): ?>
      <a href="?p=<?= $k ?>" class="<?= $actual === $k ? 'activo' : '' ?>"><?= e($t) ?><?php if (isset($contadores[$k])): ?> <span class="chip-rojo" data-contador="<?= $k ?>" <?= $contadores[$k] > 0 ? '' : 'hidden' ?>><?= $contadores[$k] > 0 ? (int)$contadores[$k] : '' ?></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="quien">
    <?php if (puede('alertas')): $n_alertas = (int)($contadores['alertas'] ?? 0); ?>
      <a href="?p=alertas" class="campana <?= $actual === 'alertas' ? 'activo' : '' ?>" title="Alertas" aria-label="Alertas: <?= $n_alertas ?> abiertas">🔔<span class="chip-rojo" data-contador="alertas" <?= $n_alertas ? '' : 'hidden' ?>><?= $n_alertas > 0 ? $n_alertas : '' ?></span></a>
    <?php endif; ?>
    <a href="?p=guia" class="<?= $actual === 'guia' ? 'activo' : '' ?>">Guía</a> ·
    <a href="?p=cuenta"><?= e($u['nombre']) ?></a> · <span class="rol"><?= e(nombre_rol($u)) ?></span> · <a href="?p=salir">Salir</a>
  </div>
</header>
<?php endif; ?>
<main class="<?= !empty($sin_menu) ? 'centrado' : '' ?>">
  <?php foreach (flash() as [$tipo, $msg]): ?>
    <div class="aviso aviso-<?= e($tipo) ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?= $contenido ?>
</main>
</body>
</html>
