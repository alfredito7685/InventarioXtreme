<?php
$u = usuario();
$actual = $_GET['p'] ?? 'inicio';
if ($actual === 'reglas') $actual = 'alertas';
$principal = [];
$secundario = [];
if ($u) {
    if ($u['rol'] !== 'paqueteria') $principal['inicio'] = 'Inicio';
    $principal['escanear'] = 'Escanear';
    $principal['inventario'] = 'Inventario';
    if (puede('alertas')) $principal['alertas'] = 'Alertas';
    if (puede('historial')) $principal['historial'] = 'Historial';
    if (puede('sugeridos')) $secundario['sugeridos'] = 'Mínimos sugeridos';
    if (puede('importar')) $secundario['importar'] = 'Importar';
    if (puede('usuarios')) $secundario['usuarios'] = 'Usuarios';
}
// Barra inferior del celular: máximo 4 + "Más"
$movil = array_intersect_key($principal, array_flip(['inicio', 'inventario', 'escanear', 'alertas']));
$en_mas = array_diff_key($principal + $secundario, $movil);
$n_alertas = $u && puede('alertas') ? contar_alertas_abiertas() : 0;
$iniciales = $u ? mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($u['nombre'])), 0, 2)))) : '';
$v = '2';
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf" content="<?= e(token_csrf()) ?>">
<meta name="theme-color" content="#F5F5F7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#08080A" media="(prefers-color-scheme: dark)">
<meta name="color-scheme" content="light dark">
<title><?= e($titulo ?? 'Inventario') ?> · Inventario Xtremechiwas</title>
<script>try{var t=localStorage.getItem('tema');if(t)document.documentElement.dataset.tema=t}catch(e){}</script>
<link rel="preload" href="assets/fonts/geist.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><defs><linearGradient id='g' x1='0' y1='0' x2='1' y2='1'><stop offset='0' stop-color='%23D1D1D6'/><stop offset='1' stop-color='%23847D74'/></linearGradient></defs><rect width='32' height='32' rx='8' fill='url(%23g)'/><path d='M8 10h2v12H8zm3.5 0h1v12h-1zm2.5 0h2.5v12H14zm4 0h1v12h-1zm2.5 0h3v12h-3z' fill='%231C1C1E'/></svg>">
</head>
<body class="<?= !empty($sin_menu) ? 'sin-menu' : 'con-menu' ?>">
<a class="saltar" href="#contenido">Saltar al contenido</a>
<?php if (empty($sin_menu) && $u): ?>
<header class="barra" id="barra">
  <a class="marca" href="?p=<?= $u['rol'] === 'paqueteria' ? 'escanear' : 'inicio' ?>" aria-label="Inventario Xtremechiwas, inicio">
    <span class="marca-sello" aria-hidden="true">XC</span><span class="marca-txt">Inventario</span>
  </a>
  <nav class="nav" aria-label="Principal">
    <?php foreach ($principal as $k => $t): ?>
      <a href="?p=<?= $k ?>" class="nav-item<?= $actual === $k ? ' activo' : '' ?>"<?= $actual === $k ? ' aria-current="page"' : '' ?>>
        <?= icono($k) ?><span><?= e($t) ?></span><?php if ($k === 'alertas' && $n_alertas): ?><span class="insignia" data-insignia><?= $n_alertas ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
    <?php if ($secundario): ?>
      <button type="button" class="nav-item<?= isset($secundario[$actual]) ? ' activo' : '' ?>" data-abrir-mas><?= icono('puntos') ?><span><?= isset($secundario[$actual]) ? e($secundario[$actual]) : 'Más' ?></span></button>
    <?php endif; ?>
  </nav>
  <div class="barra-der">
    <button type="button" class="boton-icono" data-tema-toggle aria-label="Cambiar entre modo claro y oscuro"><?= icono('luna', 'ico ico-luna') . icono('sol', 'ico ico-sol') ?></button>
    <button type="button" class="avatar" data-abrir-mas aria-label="Menú de <?= e($u['nombre']) ?>"><?= e($iniciales) ?></button>
  </div>
</header>

<nav class="tabbar" aria-label="Principal (celular)">
  <?php foreach (['inicio', 'inventario', 'escanear', 'alertas'] as $k): if (!isset($movil[$k])) continue; ?>
    <a href="?p=<?= $k ?>" class="tab<?= $k === 'escanear' ? ' tab-escanear' : '' ?><?= $actual === $k ? ' activo' : '' ?>"<?= $actual === $k ? ' aria-current="page"' : '' ?>>
      <span class="tab-ico"><?= icono($k) ?><?php if ($k === 'alertas' && $n_alertas): ?><span class="insignia" data-insignia><?= $n_alertas ?></span><?php endif; ?></span><span class="tab-txt"><?= e($principal[$k]) ?></span>
    </a>
  <?php endforeach; ?>
  <button type="button" class="tab<?= isset($en_mas[$actual]) || $actual === 'cuenta' ? ' activo' : '' ?>" data-abrir-mas><span class="tab-ico"><?= icono('puntos') ?></span><span class="tab-txt">Más</span></button>
</nav>

<dialog class="hoja" id="mas" aria-label="Más opciones">
  <div class="hoja-asa" aria-hidden="true"></div>
  <div class="hoja-quien">
    <span class="avatar avatar-grande" aria-hidden="true"><?= e($iniciales) ?></span>
    <div><strong><?= e($u['nombre']) ?></strong><span class="sutil"><?= e(NOMBRES_ROL[$u['rol']]) ?> · <?= e($u['usuario']) ?></span></div>
  </div>
  <?php if ($en_mas): ?>
  <div class="hoja-grupo">
    <?php foreach ($en_mas as $k => $t): ?>
      <a href="?p=<?= $k ?>" class="hoja-item<?= $actual === $k ? ' activo' : '' ?>"><?= icono($k) ?><span><?= e($t) ?></span><?= icono('flecha', 'ico ico-flecha') ?></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div class="hoja-grupo">
    <a href="?p=cuenta" class="hoja-item"><?= icono('cuenta') ?><span>Mi cuenta y contraseña</span><?= icono('flecha', 'ico ico-flecha') ?></a>
    <button type="button" class="hoja-item" data-tema-toggle><?= icono('luna', 'ico ico-luna') . icono('sol', 'ico ico-sol') ?><span data-tema-txt>Modo oscuro</span></button>
    <form method="post" action="?p=salir"><?= campo_csrf() ?><button class="hoja-item hoja-peligro"><?= icono('salir') ?><span>Cerrar sesión</span></button></form>
  </div>
  <button type="button" class="btn btn-bloque" data-cerrar-mas>Cerrar</button>
</dialog>
<?php endif; ?>

<main id="contenido" class="<?= !empty($sin_menu) ? 'centrado' : 'pagina' ?>">
  <?php foreach (flash() as [$tipo, $msg]): ?>
    <div class="aviso aviso-<?= e($tipo) ?>" role="<?= $tipo === 'error' ? 'alert' : 'status' ?>"><?= icono($tipo === 'ok' ? 'ok' : 'aviso') ?><span><?= e($msg) ?></span></div>
  <?php endforeach; ?>
  <?= $contenido ?>
</main>
<dialog class="dialogo" id="dialogo" aria-labelledby="dialogo-titulo">
  <form method="dialog">
    <div class="dialogo-ico" id="dialogo-ico"></div>
    <h2 id="dialogo-titulo"></h2>
    <p id="dialogo-texto"></p>
    <div class="dialogo-botones">
      <button value="no" class="btn" id="dialogo-no">Cancelar</button>
      <button value="si" class="btn btn-primario" id="dialogo-si">Aceptar</button>
    </div>
  </form>
</dialog>
<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
