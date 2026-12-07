<?php
/**
 * Marco de todas las pantallas (idea 1): 5 botones grandes arriba (Inicio, Escanear, Pedidos, Productos, Reportes),
 * a la derecha la campanita, Ajustes y quién está dentro. En teléfono los 5 botones bajan a una barra fija abajo.
 * Debajo del título va la sub-navegación de la sección (pestanas_visibles).
 */
$u = usuario();
$pagina = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'));
$seccion = seccion_de_pagina($pagina);
$botones = $u ? botones_menu() : [];
$contadores = $u ? contadores_menu() : [];
$sub = $u && empty($sin_menu) && !in_array($seccion, ['inicio', 'escanear'], true) ? pestanas_visibles($seccion) : [];
$sub_actual = $pagina;
if (in_array($pagina, ['venta', 'venta_nueva', 'venta_editar', 'venta_validar', 'nota_venta'], true)) $sub_actual = 'salidas';
if (in_array($pagina, ['nota_nueva', 'nota_editar', 'clientes'], true)) $sub_actual = 'notas';
if (in_array($pagina, ['producto', 'etiquetas'], true)) $sub_actual = 'inventario';
if ($pagina === 'sugeridos') $sub_actual = 'resurtir';
if ($pagina === 'reglas') $sub_actual = 'alertas';
$alertas = $u ? alertas_campana() : [];
$n_alertas = (int)($contadores['alertas'] ?? 0);
$actividad = $u ? actividad_nueva() : ['total' => 0, 'ultimas' => []];
$empresa = empresa_nombre();
$sistema = sistema_nombre();
$logo = logo_empresa();
$num = fn($n) => $n > 99 ? '99+' : (string)(int)$n;
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf" content="<?= e(token_csrf()) ?>">
<meta name="theme-color" content="#16181d">
<title><?= e($titulo ?? $sistema) ?> · <?= e($sistema . ' ' . $empresa) ?></title>
<link rel="stylesheet" href="assets/app.css?v=19">
<?php /* defer: se ejecutan en orden después de leer la página; los scripts de cada vista también usan defer. */ ?>
<script src="assets/app.js?v=7" defer></script>
<script src="assets/escaner.js?v=2" defer></script>
<?php if ($logo !== ''): ?><link rel="icon" href="<?= e($logo) ?>"><?php else: ?><link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='6' fill='%23c2177a'/><path d='M7 9h2v14H7zm4 0h1v14h-1zm3 0h3v14h-3zm5 0h1v14h-1zm3 0h3v14h-3z' fill='white'/></svg>"><?php endif; ?>
<?= estilo_empresa() ?>
</head>
<body<?= $u ? ' data-con-sesion' : '' ?><?= $botones ? ' class="con-barra-abajo"' : '' ?>>
<?php if (empty($sin_menu)): ?>
<header class="barra">
  <a class="logo" href="?p=inicio"><?php if ($logo !== ''): ?><img class="logo-img" src="<?= e($logo) ?>" alt="<?= e($empresa) ?>"><?php else: ?><span class="logo-marca"><?= e(iniciales_empresa()) ?></span><?php endif; ?> <span class="logo-texto"><?= e($sistema) ?></span></a>
  <?php if ($botones): ?>
  <nav class="menu" aria-label="Secciones">
    <?php foreach ($botones as $k => [$texto, $url, $ck]): $n = $ck ? (int)($contadores[$ck] ?? 0) : 0; ?>
      <a href="<?= e($url) ?>" class="menu-boton <?= $seccion === $k ? 'activo' : '' ?>"<?= $seccion === $k ? ' aria-current="page"' : '' ?>>
        <?= icono($k) ?><span><?= e($texto) ?></span>
        <?php if ($ck): ?><b class="globo" data-contador="<?= e($ck) ?>"<?= $n ? '' : ' hidden' ?>><?= $n ? $num($n) : '' ?></b><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <?php if ($u): ?>
  <div class="quien">
    <?php if (puede('alertas')): ?>
      <details class="desplegable">
        <summary class="icono-btn" aria-label="Alertas: <?= $n_alertas ?> abiertas" title="Alertas"><?= icono('campana') ?><b class="globo" data-contador="alertas"<?= $n_alertas ? '' : ' hidden' ?>><?= $n_alertas ? $num($n_alertas) : '' ?></b></summary>
        <div class="desplegable-caja">
          <div class="desplegable-titulo">Alertas <?= $n_alertas ? "($n_alertas)" : '' ?></div>
          <?php if (!$alertas): ?><p class="sutil desplegable-vacio">Sin alertas abiertas.</p><?php endif; ?>
          <?php foreach ($alertas as $a): ?>
            <a class="alerta-item tono-<?= e($a['tono']) ?>" href="<?= e($a['url']) ?>">
              <strong><?= e($a['nombre']) ?></strong>
              <span><?= e($a['mensaje']) ?></span>
              <small><?= e($a['accion']) ?> →</small>
            </a>
          <?php endforeach; ?>
          <a class="desplegable-pie" href="?p=alertas">Ver todas y configurar</a>
        </div>
      </details>
    <?php endif; ?>
    <?php if (es_admin_principal((int)$u['id'])): ?>
      <details class="desplegable">
        <summary class="icono-btn" aria-label="Actividad del equipo: <?= (int)$actividad['total'] ?> nuevas" title="Lo que hizo el equipo"><?= icono('actividad') ?><b class="globo globo-punto" data-contador="actividad" <?= $actividad['total'] ? '' : 'hidden' ?>><?= $actividad['total'] ? $num($actividad['total']) : '' ?></b></summary>
        <div class="desplegable-caja">
          <div class="desplegable-titulo">Lo que hizo el equipo<?= $actividad['total'] ? ' · ' . (int)$actividad['total'] . ' nuevas' : '' ?></div>
          <?php if (!$actividad['ultimas']): ?><p class="sutil desplegable-vacio">Nada nuevo desde tu última revisión.</p><?php endif; ?>
          <?php foreach ($actividad['ultimas'] as $b): $liga = liga_entidad_bitacora($b['entidad'], $b['entidad_id']); ?>
            <a class="alerta-item tono-gris" href="<?= e($liga ?: '?p=seguridad&pestana=bitacora') ?>">
              <strong><?= e((string)$b['nombre']) ?> · <span class="sutil"><?= e(hace_tiempo($b['creado'])) ?></span></strong>
              <span><?= e($b['detalle']) ?></span>
            </a>
          <?php endforeach; ?>
          <a class="desplegable-pie" href="?p=seguridad&amp;pestana=usuarios">Ver todo por usuario</a>
        </div>
      </details>
    <?php endif; ?>
    <a class="icono-btn ajustes-btn <?= $seccion === 'ajustes' ? 'activo' : '' ?>" href="?p=ajustes" title="Ajustes"><?= icono('ajustes') ?><span>Ajustes</span></a>
    <a class="usuario-btn" href="?p=cuenta" title="<?= e($u['nombre'] . ' · ' . nombre_rol($u)) ?>"><?= e(etiqueta_usuario($u)) ?></a>
    <a class="salir" href="?p=salir">Salir</a>
  </div>
  <?php endif; ?>
</header>
<?php endif; ?>
<main class="<?= !empty($sin_menu) ? 'centrado' : '' ?>">
  <?php if (count($sub) > 1): ?>
    <nav class="subnav" aria-label="<?= e(SECCIONES[$seccion]['texto']) ?>">
      <?php foreach ($sub as [$p, $texto]): ?>
        <a href="?p=<?= e($p) ?>" class="<?= $p === $sub_actual ? 'activo' : '' ?>"<?= $p === $sub_actual ? ' aria-current="page"' : '' ?>><?= e($texto) ?><?php if ($p === 'resurtir' && !empty($contadores['resurtir'])): ?> <b class="globo globo-chico"><?= $num($contadores['resurtir']) ?></b><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
  <?php foreach (flash() as [$tipo, $msg]): ?>
    <div class="aviso aviso-<?= e($tipo) ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?= $contenido ?>
</main>
</body>
</html>
