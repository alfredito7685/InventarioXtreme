<?php
/** Integraciones (7.8): salud de cuentas de ML y tiendas Woo, y sus pestañas de trabajo. */
$q = is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '';
$hace = function (?string $f): string {
    if (!$f) return 'nunca';
    $min = (int)floor((time() - strtotime($f)) / 60);
    if ($min < 1) return 'hace menos de un minuto';
    if ($min < 60) return "hace $min min";
    if ($min < 48 * 60) return 'hace ' . intdiv($min, 60) . ' h';
    return fecha_corta($f);
};
$destino_txt = fn(array $r): string => ($r['origen'] ?? '') === 'ml' ? 'ML · ' . ($r['cuenta'] ?? '¿?') : 'Página · ' . ($r['tienda'] ?? '¿?');
$ESTADO_CONEXION = ['sin_conectar' => 'Sin conectar', 'conectada' => 'Conectada', 'reautorizar' => 'Reautorizar', 'pausada' => 'Pausada'];
?>
<h1>Integraciones</h1>
<p class="sutil">Mercado Libre y las tiendas WooCommerce sobre un solo inventario. Aquí se ve si algo falla: nada debe fallar en silencio.</p>

<nav class="pestanas" aria-label="Integraciones">
  <?php foreach ($pestanas as $k => $t): ?>
    <a href="?p=integraciones&amp;tab=<?= $k ?>" class="pestana <?= $tab === $k ? 'activa' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($t) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'resumen'): ?>

  <?php if ($requisitos): ?>
    <div class="aviso aviso-error">
      <strong>Las integraciones no pueden correr todavía.</strong> El resto del inventario funciona normal.
      <ul><?php foreach ($requisitos as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <div class="cifras cifras-chicas">
    <div class="cifra <?= (int)$cola['con_error'] ? 'cifra-aviso' : '' ?>"><span class="num"><?= (int)$cola['total'] ?></span><span>productos en cola de stock<?= (int)$cola['con_error'] ? ' · ' . (int)$cola['con_error'] . ' reintentando' : '' ?></span></div>
    <div class="cifra"><span class="num"><?= (int)$eventos['pendientes'] ?></span><span>eventos por procesar</span></div>
    <a class="cifra <?= (int)$eventos['errores'] ? 'cifra-rojo' : '' ?>" href="?p=integraciones&amp;tab=eventos"><span class="num"><?= (int)$eventos['errores'] ?></span><span>eventos con error</span></a>
    <a class="cifra <?= $por_revisar ? 'cifra-aviso' : '' ?>" href="?p=integraciones&amp;tab=revision"><span class="num"><?= $por_revisar ?></span><span>ventas por revisar</span></a>
    <a class="cifra <?= $avisos_urgentes ? 'cifra-rojo' : ($avisos ? 'cifra-aviso' : '') ?>" href="?p=integraciones&amp;tab=avisos"><span class="num"><?= $avisos ?></span><span>avisos por atender<?= $avisos_urgentes ? ' · ' . $avisos_urgentes . ' urgentes' : '' ?></span></a>
  </div>

  <?php $ll = $llamadas_ml; ?>
  <h2>Llamadas a Mercado Libre <span class="sutil">· toda la app, máximo <?= (int)$ll['por_segundo'] ?> por segundo</span></h2>
  <div class="cifras cifras-chicas">
    <div class="cifra"><span class="num"><?= number_format($ll['minuto']) ?></span><span>en el último minuto</span></div>
    <div class="cifra"><span class="num"><?= number_format($ll['hora']) ?></span><span>en la última hora</span></div>
    <div class="cifra <?= $ll['limite_24h'] ? 'cifra-aviso' : '' ?>"><span class="num"><?= number_format($ll['limite_24h']) ?></span><span>"más despacio" (429) en 24 h</span></div>
    <div class="cifra <?= $ll['pausa_hasta'] ? 'cifra-rojo' : '' ?>"><span class="num"><?= $ll['pausa_hasta'] ? e(date('H:i:s', (int)ceil($ll['pausa_hasta']))) : 'No' ?></span><span><?= $ll['pausa_hasta'] ? 'en pausa hasta esa hora' : 'hay pausa activa' ?></span></div>
  </div>
  <p class="sutil">Mercado Libre cuenta el límite por aplicación, no por cuenta: este freno es para toda la app (se cambia en Ajustes → Configuración). Cada llamada sigue saliendo con el token de su propia cuenta.</p>

  <h2>Cuentas de Mercado Libre</h2>
  <?php if (!$cuentas): ?>
    <?php parcial('vacio', ['titulo' => 'No hay cuentas de Mercado Libre.', 'texto' => 'Agrégalas en Listas → Cuentas de Mercado Libre. La conexión con ML se hace en la siguiente etapa.']); ?>
  <?php endif; ?>
  <div class="tarjetas-integracion">
  <?php foreach ($cuentas as $c): $pb = $c['pubs']; $rojo = in_array($c['estado_conexion'], ['reautorizar'], true) || $c['ultimo_error']; ?>
    <section class="tarjeta tarjeta-integracion <?= $rojo ? 'integracion-rojo' : ($c['estado_conexion'] === 'conectada' ? 'integracion-ok' : '') ?> <?= $c['activo'] ? '' : 'fila-inactiva' ?>">
      <div class="titulo-fila">
        <h3 class="sin-margen"><?= e($c['alias']) ?></h3>
        <span class="chip chip-mini chip-conexion-<?= e($c['estado_conexion']) ?>"><?= e($ESTADO_CONEXION[$c['estado_conexion']] ?? $c['estado_conexion']) ?></span>
      </div>
      <?php if ($c['nickname']): ?><p class="mov-sub"><?= e($c['nickname']) ?> · <?= e(['items' => 'stock por publicación', 'user_products' => 'stock por User Product', 'multiorigen' => 'stock multiorigen' . ($c['ml_deposito'] ? ' · ' . $c['ml_deposito'] : ' · falta elegir depósito')][$c['modo_stock']] ?? $c['modo_stock']) ?></p><?php endif; ?>
      <dl class="datos-integracion">
        <dt>Token vence</dt><dd><?= $c['token_expira'] ? e(fecha_corta($c['token_expira'])) : '—' ?></dd>
        <dt>Última notificación</dt><dd><?= e($hace($c['ultima_notificacion'])) ?></dd>
        <dt>Ventas de hoy</dt><dd><?= (int)$c['ventas_hoy'] ?></dd>
        <dt>Publicaciones</dt>
        <dd><?= (int)($pb['ligadas'] ?? 0) ?> ligadas
          <?php if ((int)($pb['sin_ligar'] ?? 0)): ?> · <a href="?p=integraciones&amp;tab=sin_ligar&amp;destino=ml<?= (int)$c['id'] ?>" class="rojo"><?= (int)$pb['sin_ligar'] ?> sin ligar</a><?php endif; ?>
          <?php if ((int)($pb['en_full'] ?? 0)): ?> · <?= (int)$pb['en_full'] ?> en Full<?php endif; ?>
          <?php if ((int)($pb['con_error'] ?? 0)): ?> · <span class="rojo"><?= (int)$pb['con_error'] ?> con error al mandar stock</span><?php endif; ?>
        </dd>
        <?php if ((int)($pb['en_full'] ?? 0) || $c['full']): $fu = $c['full']; ?>
          <dt>Full</dt>
          <dd><a href="?p=full&amp;tab=cobertura&amp;solo=0&amp;cuenta=<?= (int)$c['id'] ?>"><?= (int)($fu['piezas'] ?? 0) ?> piezas en Full</a>
            · <?= (int)($fu['transito'] ?? 0) ?> en tránsito
            <?php if (!empty($fu['diferencias'])): ?> · <a href="?p=full&amp;cuenta=<?= (int)$c['id'] ?>&amp;estado=con_diferencias" class="rojo"><?= (int)$fu['diferencias'] ?> envíos con diferencias</a><?php endif; ?>
          </dd>
        <?php endif; ?>
        <dt>Importación</dt>
        <dd><?php $im = $c['importacion']; ?>
          <?php if ($im['en_curso']): ?>En curso (<?= (int)$im['cuenta'] ?> leídas)
          <?php elseif ($im['fin'] !== ''): ?><?= (int)$im['cuenta'] ?> publicaciones · <?= e($hace($im['fin'])) ?>
          <?php else: ?>Nunca<?php endif; ?></dd>
        <dt>Última reconciliación</dt><dd><?= e($hace($c['ultima_reconciliacion'])) ?></dd>
      </dl>
      <?php if ($c['ultimo_error']): ?><p class="aviso aviso-error"><?= e($c['ultimo_error']) ?></p><?php endif; ?>
      <?php if ($c['activo']): ?>
      <div class="fila-form">
        <form method="post" class="en-linea">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_conectar"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <button class="btn btn-chico <?= in_array($c['estado_conexion'], ['sin_conectar', 'reautorizar'], true) ? 'btn-primario' : '' ?>" <?= $requisitos ? 'disabled' : '' ?>><?= $c['estado_conexion'] === 'sin_conectar' ? 'Conectar' : 'Reconectar' ?></button>
        </form>
        <?php if (in_array($c['estado_conexion'], ['conectada', 'pausada'], true)): ?>
          <form method="post" class="en-linea">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_importar"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-chico" <?= $im['en_curso'] ? 'disabled' : '' ?>>Importar publicaciones</button>
          </form>
        <?php endif; ?>
        <?php if ($c['sincronizar_stock']): ?>
          <form method="post" class="en-linea">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="reconciliar"><input type="hidden" name="origen" value="ml"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-chico">Reconciliar ahora</button>
          </form>
        <?php endif; ?>
      </div>
      <?php if (in_array($c['estado_conexion'], ['conectada', 'pausada'], true)): ?>
        <form method="post" class="fila-form" <?= $c['modo_ventas'] === 'sombra' ? 'onsubmit="return confirm(\'¿Pasar esta cuenta a modo real? Las órdenes pagadas crearán su venta solas y ya no hay que capturarlas a mano.\')"' : '' ?>>
          <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_modo_ventas"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <?php if ($c['modo_ventas'] === 'sombra'): ?>
            <span class="chip chip-mini chip-aviso">Ventas en modo sombra</span>
            <input type="hidden" name="modo" value="real"><button class="btn btn-chico">Pasar a modo real</button>
            <a class="mov-sub" href="?p=integraciones&amp;tab=sombra&amp;destino=ml<?= (int)$c['id'] ?>">Ver comparación</a>
          <?php else: ?>
            <span class="chip chip-mini verde">Ventas entran solas</span>
            <input type="hidden" name="modo" value="sombra"><button class="btn btn-chico">Volver a modo sombra</button>
          <?php endif; ?>
        </form>
      <?php endif; ?>
      <?php if ($c['ml_user_id']): ?>
        <details class="json-crudo" <?= $c['depositos'] !== null || ($c['modo_stock'] === 'multiorigen' && !$c['ml_store_id']) ? 'open' : '' ?>><summary>Modo de stock</summary>
          <form method="post" class="fila-form">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_modo"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <label>Cómo se manda el stock
              <select name="modo">
                <?php foreach (MODOS_STOCK_ML as $k => $t): ?><option value="<?= e($k) ?>" <?= $c['modo_stock'] === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
              </select>
            </label>
            <button class="btn btn-chico">Guardar</button>
          </form>
          <form method="post" class="fila-form">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_detectar_modo"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-chico">Volver a detectar</button>
            <span class="mov-sub">Etiquetas en ML: <?= $c['tags_ml'] ? e(str_replace(',', ', ', $c['tags_ml'])) : '—' ?></span>
          </form>
          <?php if ($c['modo_stock'] === 'multiorigen'): ?>
            <p class="mov-sub">Depósito de la bodega: <strong><?= $c['ml_deposito'] ? e($c['ml_deposito']) : 'sin elegir (no se manda stock hasta elegirlo)' ?></strong></p>
            <?php if ($c['depositos']): ?>
              <form method="post" class="fila-form">
                <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_deposito"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <label>Depósito
                  <select name="store_id"><?php foreach ($c['depositos'] as $d): ?><option value="<?= e($d['store_id']) ?>" <?= $d['store_id'] === (string)$c['ml_store_id'] ? 'selected' : '' ?>><?= e($d['nombre']) ?></option><?php endforeach; ?></select>
                </label>
                <button class="btn btn-primario btn-chico">Usar este depósito</button>
              </form>
            <?php else: ?>
              <form method="post" class="fila-form">
                <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_buscar_depositos"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button class="btn btn-chico"><?= $c['ml_deposito'] ? 'Cambiar depósito' : 'Buscar depósitos' ?></button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
          <p class="mov-sub">Se detecta solo al conectar, con las etiquetas que Mercado Libre le pone a la cuenta. En User Products y multiorigen, las publicaciones del mismo producto reciben el mismo stock (el menor que les toque) y se manda una sola vez.</p>
        </details>
      <?php endif; ?>
      <?php endif; ?>
      <form method="post" class="fila-form">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="sincronizar"><input type="hidden" name="origen" value="ml"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <?php if ($c['sincronizar_stock']): ?>
          <span class="chip chip-mini verde">Mandando stock</span>
          <button class="btn btn-chico">Pausar sincronización</button>
        <?php else: ?>
          <input type="hidden" name="encender" value="1">
          <span class="chip chip-mini">Stock sin sincronizar</span>
          <button class="btn btn-chico" <?= $c['sin_ligar_activas'] || $c['estado_conexion'] !== 'conectada' || $c['modo_ventas'] !== 'real' ? 'disabled' : '' ?>>Encender sincronización</button>
        <?php endif; ?>
      </form>
      <?php if (!$c['sincronizar_stock'] && $c['sin_ligar_activas']): ?>
        <p class="mov-sub">Para encenderla faltan <?= (int)$c['sin_ligar_activas'] ?> publicaciones activas por ligar.</p>
      <?php elseif (!$c['sincronizar_stock'] && $c['estado_conexion'] !== 'conectada'): ?>
        <p class="mov-sub">Primero hay que conectar la cuenta con Mercado Libre.</p>
      <?php elseif (!$c['sincronizar_stock'] && $c['modo_ventas'] !== 'real'): ?>
        <p class="mov-sub">Para mandar stock, primero pasa las ventas de esta cuenta a modo real.</p>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
  </div>

  <div class="titulo-fila"><h2>Tiendas WooCommerce</h2><a class="btn btn-chico" href="?p=integraciones&amp;tab=tiendas">Agregar o editar tiendas</a></div>
  <?php if (!$tiendas): ?>
    <?php parcial('vacio', ['titulo' => 'No hay tiendas.', 'texto' => 'Agrégalas en la pestaña Tiendas WooCommerce.']); ?>
  <?php endif; ?>
  <div class="tarjetas-integracion">
  <?php foreach ($tiendas as $t): $pb = $t['pubs']; ?>
    <section class="tarjeta tarjeta-integracion <?= $t['ultimo_error'] ? 'integracion-rojo' : ($t['activo'] ? 'integracion-ok' : '') ?> <?= $t['activo'] ? '' : 'fila-inactiva' ?>">
      <div class="titulo-fila">
        <h3 class="sin-margen"><?= e($t['nombre']) ?></h3>
        <span class="chip chip-mini"><?= $t['activo'] ? 'Activa' : 'Inactiva' ?></span>
      </div>
      <p class="mov-sub"><?= e($t['url_base']) ?> · canal "<?= e($t['canal']) ?>"</p>
      <dl class="datos-integracion">
        <dt>Último webhook</dt><dd><?= e($hace($t['ultimo_webhook'])) ?></dd>
        <dt>Ventas de hoy</dt><dd><?= (int)$t['ventas_hoy'] ?></dd>
        <dt>Productos</dt>
        <dd><?= (int)($pb['ligadas'] ?? 0) ?> ligados
          <?php if ((int)($pb['sin_ligar'] ?? 0)): ?> · <a href="?p=integraciones&amp;tab=sin_ligar&amp;destino=woo<?= (int)$t['id'] ?>" class="rojo"><?= (int)$pb['sin_ligar'] ?> sin ligar</a><?php endif; ?>
          <?php if ((int)($pb['con_error'] ?? 0)): ?> · <span class="rojo"><?= (int)$pb['con_error'] ?> con error</span><?php endif; ?>
        </dd>
        <dt>Importación</dt>
        <dd><?php $im = $t['importacion']; ?>
          <?php if ($im['en_curso']): ?>En curso (<?= (int)$im['cuenta'] ?> leídos)
          <?php elseif ($im['fin'] !== ''): ?><?= (int)$im['cuenta'] ?> productos · <?= e($hace($im['fin'])) ?>
          <?php else: ?>Nunca<?php endif; ?></dd>
        <dt>Última reconciliación</dt><dd><?= e($hace($t['ultima_reconciliacion'])) ?></dd>
      </dl>
      <?php if ($t['ultimo_error']): ?><p class="aviso aviso-error"><?= e($t['ultimo_error']) ?></p><?php endif; ?>
      <?php if ($t['activo']): ?>
      <div class="fila-form">
        <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="tienda_probar"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-chico">Probar conexión</button></form>
        <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="woo_importar"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-chico" <?= $im['en_curso'] ? 'disabled' : '' ?>>Importar productos</button></form>
        <?php if ($t['sincronizar_stock']): ?>
          <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="reconciliar"><input type="hidden" name="origen" value="woo"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-chico">Reconciliar ahora</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <form method="post" class="fila-form">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="sincronizar"><input type="hidden" name="origen" value="woo"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
        <?php if ($t['sincronizar_stock']): ?>
          <span class="chip chip-mini verde">Mandando stock</span>
          <button class="btn btn-chico">Pausar sincronización</button>
        <?php else: ?>
          <input type="hidden" name="encender" value="1">
          <span class="chip chip-mini">Stock sin sincronizar</span>
          <button class="btn btn-chico" <?= $t['sin_ligar_activas'] || !$t['activo'] ? 'disabled' : '' ?>>Encender sincronización</button>
        <?php endif; ?>
      </form>
      <?php if (!$t['sincronizar_stock'] && $t['sin_ligar_activas']): ?>
        <p class="mov-sub">Para encenderla faltan <?= (int)$t['sin_ligar_activas'] ?> productos publicados por ligar.</p>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
  </div>

  <h2>Tareas programadas (cron)</h2>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Tarea</th><th>Última vez</th><th>Estado</th></tr></thead>
    <tbody>
    <?php foreach ($cron as $nombre => $cr): ?>
      <tr>
        <td class="celda-principal"><?= e($cr['texto']) ?><div class="mov-sub mono">cron/<?= e($nombre) ?>.php</div></td>
        <td data-etiqueta="Última vez"><?= $cr['ultimo'] !== '' ? e(fecha_corta($cr['ultimo'])) . ' · ' . e($hace($cr['ultimo'])) : 'Nunca ha corrido' ?></td>
        <td data-etiqueta="Estado"><?= $cr['no_hace_falta'] ? '<span class="chip chip-mini">Sin cuentas conectadas</span>' : ($cr['rojo'] ? '<span class="chip chip-mini chip-rojo">Detenido</span>' : '<span class="chip chip-mini verde">Corriendo</span>') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="sutil">Si una tarea sale "Detenido", revisa que esté programada en hPanel → Avanzado → Cron Jobs (las instrucciones están en el LEEME).
    Las de Mercado Libre se programan cuando se conecte la primera cuenta.</p>

<?php elseif ($tab === 'sin_ligar'): ?>

  <p class="sutil">Publicaciones que no se sabe a qué producto corresponden: no se les manda stock y sus ventas entran "por revisar".
    Las que tienen SKU igual al de un producto se ligan solas; las que coinciden con un código de barras quedan como <strong>sugerencia</strong>.</p>
  <div class="barra-herramientas">
    <form method="get" class="buscador-escaneo" role="search">
      <input type="hidden" name="p" value="integraciones"><input type="hidden" name="tab" value="sin_ligar">
      <?php foreach (['destino', 'estado', 'sugerido'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
        <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
      <?php endforeach; ?>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Id de publicación, SKU o título" autocomplete="off">
    </form>
    <?php parcial('filtros', ['conservar' => ['tab', 'q'], 'filtros' => $filtros]); ?>
  </div>
  <form method="post" id="form-sugeridos">
    <?= campo_csrf() ?>
    <input type="hidden" name="accion" value="ligar_sugeridos">
  </form>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th class="celda-accion"><input type="checkbox" aria-label="Elegir todas las sugeridas" data-todos="ids[]"></th><th>Publicación</th><th>Dónde</th><th>SKU</th><th>Estado</th><th>Sugerencia</th><th></th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'No hay publicaciones sin ligar.', 'texto' => 'Todo lo publicado está ligado a un producto del inventario.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $p): $id = (int)$p['id']; ?>
      <tr class="<?= in_array($p['estado_externo'], ['active', 'publish'], true) ? '' : 'fila-inactiva' ?>">
        <td class="celda-accion"><?php if ($p['sugerido_id']): ?><input type="checkbox" name="ids[]" value="<?= $id ?>" form="form-sugeridos" aria-label="Ligar con la sugerencia"><?php endif; ?></td>
        <td class="celda-principal"><a href="?p=integraciones&amp;ligar=<?= $id ?>" class="fuerte"><?= e($p['titulo'] ?: 'Sin título') ?></a>
          <div class="mov-sub mono"><?= e($p['externo_id']) ?><?= $p['variacion_id'] !== '' ? ' · var. ' . e($p['variacion_id']) : '' ?></div></td>
        <td data-etiqueta="Dónde"><?= e($destino_txt($p)) ?><?= ($p['logistica'] ?? '') === 'fulfillment' ? ' <span class="chip chip-mini">Full</span>' : '' ?></td>
        <td data-etiqueta="SKU" class="mono"><?= $p['sku_externo'] !== null ? e($p['sku_externo']) : '<span class="sutil">Sin SKU</span>' ?></td>
        <td data-etiqueta="Estado"><?= e($p['estado_externo'] ?? '—') ?></td>
        <td data-etiqueta="Sugerencia"><?= $p['sugerido_id'] ? e($p['sugerido_nombre']) . '<div class="mov-sub mono">' . e($p['sugerido_sku']) . '</div>' : '<span class="sutil">—</span>' ?></td>
        <td class="acciones-fila">
          <a class="btn btn-chico" href="?p=integraciones&amp;ligar=<?= $id ?>">Ligar</a>
          <?php if (puede('editar_producto')): ?><a class="btn btn-chico" href="?p=producto&amp;publicacion=<?= $id ?>">Crear producto</a><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="fila-form">
    <button class="btn btn-primario" form="form-sugeridos">Ligar las elegidas con su sugerencia</button>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'eventos'): ?>

  <p class="sutil">Avisos de Mercado Libre y WooCommerce que no se pudieron procesar. Cada uno se reintenta solo (1 min, 5 min, 15 min, 1 h y 6 h);
    después de 6 intentos se detiene y espera que alguien lo revise.</p>
  <div class="barra-herramientas">
    <span></span>
    <?php parcial('filtros', ['conservar' => ['tab'], 'filtros' => $filtros]); ?>
  </div>
  <form method="post" id="form-reintentar"><?= campo_csrf() ?><input type="hidden" name="accion" value="reintentar"></form>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th class="celda-accion"><input type="checkbox" aria-label="Elegir todos" data-todos="ids[]"></th><th>Evento</th><th>Dónde</th><th>Estado</th><th>Error</th><th>Recibido</th><th></th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="7"><?php parcial('vacio', ['titulo' => 'Sin eventos con error.', 'texto' => 'Todo lo que ha llegado se procesó bien.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $ev): $id = (int)$ev['id']; $es_error = $ev['estado'] === 'error'; ?>
      <tr>
        <td class="celda-accion"><?php if ($es_error): ?><input type="checkbox" name="ids[]" value="<?= $id ?>" form="form-reintentar" aria-label="Elegir evento"><?php endif; ?></td>
        <td class="celda-principal"><span class="fuerte"><?= e($ev['tema']) ?></span> <span class="mono"><?= e($ev['recurso']) ?></span>
          <details class="json-crudo"><summary>Ver aviso original</summary><pre><?= e(json_encode(json_decode($ev['cuerpo'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $ev['cuerpo']) ?></pre></details></td>
        <td data-etiqueta="Dónde"><?= e($ev['origen'] === 'ml' ? 'ML · ' . ($ev['cuenta'] ?? '¿?') : 'Página · ' . ($ev['tienda'] ?? '¿?')) ?></td>
        <td data-etiqueta="Estado"><?= $es_error ? '<span class="chip chip-mini chip-rojo">Detenido</span>' : '<span class="chip chip-mini chip-aviso">Reintentando</span>' ?>
          <div class="mov-sub"><?= (int)$ev['intentos'] ?> intentos<?= $es_error ? '' : ' · próximo ' . e(fecha_corta($ev['siguiente_intento'])) ?></div></td>
        <td data-etiqueta="Error"><?= e((string)$ev['error']) ?></td>
        <td data-etiqueta="Recibido"><?= e(fecha_corta($ev['recibido'])) ?></td>
        <td class="acciones-fila"><?php if ($es_error): ?><button class="btn btn-chico" form="form-reintentar" name="id" value="<?= $id ?>" onclick="this.form.querySelectorAll('[name=&quot;ids[]&quot;]').forEach(function(c){c.checked=false});">Reintentar</button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="fila-form"><button class="btn" form="form-reintentar">Reintentar los elegidos</button></div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'diferencias'): ?>

  <p class="sutil">Cada noche se compara lo que dice cada publicación contra lo que debería decir. Si no cuadra, se vuelve a mandar.
    Si la misma publicación no cuadra 3 noches seguidas, probablemente alguien la cambia a mano en la plataforma.</p>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Publicación</th><th>Producto</th><th class="num">Dice la plataforma</th><th class="num">Debería decir</th><th class="num">Noches seguidas</th><th>Revisado</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Sin diferencias.', 'texto' => 'Lo publicado cuadra con el inventario (o la revisión nocturna todavía no ha corrido).']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $d): ?>
      <tr class="<?= (int)$d['diferencias_seguidas'] >= 3 ? 'fila-alerta' : '' ?>">
        <td class="celda-principal"><a href="?p=integraciones&amp;ligar=<?= (int)$d['id'] ?>"><?= e($d['titulo'] ?: $d['externo_id']) ?></a><div class="mov-sub"><?= e($destino_txt($d)) ?> · <span class="mono"><?= e($d['externo_id']) ?></span></div></td>
        <td data-etiqueta="Producto"><a href="?p=producto&amp;id=<?= (int)$d['producto_id'] ?>"><?= e($d['producto']) ?></a><div class="mov-sub mono"><?= e($d['sku']) ?></div></td>
        <td data-etiqueta="Dice la plataforma" class="num"><?= $d['stock_externo'] === null ? '—' : (int)$d['stock_externo'] ?></td>
        <td data-etiqueta="Debería decir" class="num fuerte"><?= $d['deberia'] === null ? 'No se manda' : (int)$d['deberia'] ?></td>
        <td data-etiqueta="Noches seguidas" class="num <?= (int)$d['diferencias_seguidas'] >= 3 ? 'rojo fuerte' : '' ?>"><?= (int)$d['diferencias_seguidas'] ?></td>
        <td data-etiqueta="Revisado"><?= e(fecha_corta($d['revisado'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'revision'): ?>

  <p class="sutil">Ventas que entraron solas pero con algún renglón que no se pudo ligar a un producto. La venta no se pierde: hay que decir qué producto es.</p>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Venta</th><th>Dónde</th><th>Renglones sin producto</th><th>Estado</th><th>Entró</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="5"><?php parcial('vacio', ['titulo' => 'Nada por revisar.', 'texto' => 'Todas las ventas que entraron solas se ligaron a sus productos.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $v): ?>
      <tr>
        <td class="celda-principal"><a href="?p=venta&amp;id=<?= (int)$v['id'] ?>" class="mono fuerte"><?= e($v['folio']) ?></a><div class="mov-sub">Núm. <?= e((string)($v['numero_venta'] ?? '—')) ?><?= $v['ml_pack_id'] ? ' · pack ' . e((string)$v['ml_pack_id']) : '' ?></div></td>
        <td data-etiqueta="Dónde"><?= e($v['origen'] === 'api_ml' ? 'ML · ' . ($v['cuenta'] ?? '¿?') : 'Página · ' . ($v['tienda'] ?? '¿?')) ?></td>
        <td data-etiqueta="Sin producto">
          <?php foreach (array_filter(explode("\n", (string)$v['sin_ligar'])) as $renglon): [$pid_partida, $cant, $sku] = array_pad(explode('|', $renglon, 3), 3, ''); ?>
            <div><span class="mono"><?= (int)$cant ?> × <?= e($sku) ?></span> <a class="btn btn-chico" href="?p=integraciones&amp;partida=<?= (int)$pid_partida ?>">Elegir producto</a></div>
          <?php endforeach; ?>
        </td>
        <td data-etiqueta="Estado"><span class="chip chip-mini chip-estado-<?= e($v['estado']) ?>"><?= e(ESTADOS_VENTA[$v['estado']] ?? $v['estado']) ?></span></td>
        <td data-etiqueta="Entró"><?= e(fecha_corta($v['creado'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'avisos'): ?>

  <p class="sutil">Cosas que pasaron en Mercado Libre o en la página y que alguien tiene que atender. Los urgentes también llegan por correo a los administradores.</p>
  <nav class="chips">
    <a class="chip <?= $ver === 'pendientes' ? 'chip-activo' : '' ?>" href="?p=integraciones&amp;tab=avisos">Por atender</a>
    <a class="chip <?= $ver === 'atendidos' ? 'chip-activo' : '' ?>" href="?p=integraciones&amp;tab=avisos&amp;ver=atendidos">Atendidos</a>
  </nav>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Aviso</th><th>Venta</th><th>Cuándo</th><th></th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="4"><?php parcial('vacio', ['titulo' => $ver === 'atendidos' ? 'Todavía no hay avisos atendidos.' : 'Nada por atender.', 'texto' => 'Aquí aparecen ventas canceladas que ya se armaron, paquetes que salieron sin escanear y cosas así.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $a): ?>
      <tr class="<?= $a['urgente'] && !$a['atendido'] ? 'fila-alerta' : '' ?>">
        <td class="celda-principal"><?= $a['urgente'] ? '<span class="chip chip-mini chip-rojo">Urgente</span> ' : '' ?><span class="fuerte"><?= e(TIPOS_AVISO[$a['tipo']] ?? $a['tipo']) ?></span>
          <div><?= e($a['mensaje']) ?></div>
          <?php if ($a['atendido']): ?><div class="mov-sub">Atendido por <?= e((string)$a['atendido_nombre']) ?> · <?= e(fecha_corta($a['atendido'])) ?><?= $a['nota'] ? ' · ' . e($a['nota']) : '' ?></div><?php endif; ?></td>
        <td data-etiqueta="Venta"><?php if ($a['venta_id']): ?><a href="?p=venta&amp;id=<?= (int)$a['venta_id'] ?>" class="mono"><?= e((string)$a['folio']) ?></a><div class="mov-sub"><?= e(ESTADOS_VENTA[$a['venta_estado']] ?? '') ?></div><?php else: ?>—<?php endif; ?></td>
        <td data-etiqueta="Cuándo"><?= e(fecha_corta($a['creado'])) ?><div class="mov-sub"><?= e($a['cuenta'] ? 'ML · ' . $a['cuenta'] : ($a['tienda'] ? 'Página · ' . $a['tienda'] : '')) ?></div></td>
        <td class="acciones-fila"><?php if (!$a['atendido']): ?>
          <form method="post" class="fila-form">
            <?= campo_csrf() ?><input type="hidden" name="accion" value="aviso_atender"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <input name="nota" maxlength="255" placeholder="Qué se hizo (opcional)" aria-label="Qué se hizo">
            <button class="btn btn-chico">Atendido</button>
          </form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'sombra'): ?>

  <p class="sutil">Mientras una cuenta está en <strong>modo sombra</strong>, las órdenes de Mercado Libre no crean ventas: solo se comparan contra las que la bodega captura a mano.
    Cuando una semana coincida todo, pasa la cuenta a modo real desde el Resumen.</p>
  <?php if ($resumen): ?>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Cuenta (últimos 7 días)</th><th class="num">Órdenes</th><th class="num">Coinciden</th><th class="num">Piezas distintas</th><th class="num">Sin capturar</th><th class="num">Sin ligar</th></tr></thead>
    <tbody>
    <?php foreach ($resumen as $r): ?>
      <tr>
        <td class="celda-principal"><?= e($r['alias']) ?> <span class="chip chip-mini <?= $r['modo_ventas'] === 'real' ? 'verde' : 'chip-aviso' ?>"><?= $r['modo_ventas'] === 'real' ? 'Modo real' : 'Sombra' ?></span></td>
        <td data-etiqueta="Órdenes" class="num"><?= (int)$r['ordenes'] ?></td>
        <td data-etiqueta="Coinciden" class="num verde"><?= (int)$r['coinciden'] ?></td>
        <td data-etiqueta="Piezas distintas" class="num <?= (int)$r['diferentes'] ? 'rojo fuerte' : '' ?>"><?= (int)$r['diferentes'] ?></td>
        <td data-etiqueta="Sin capturar" class="num <?= (int)$r['sin_captura'] ? 'rojo fuerte' : '' ?>"><?= (int)$r['sin_captura'] ?></td>
        <td data-etiqueta="Sin ligar" class="num"><?= (int)$r['con_sin_ligar'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
  <div class="barra-herramientas"><h2 class="sin-margen">Órdenes</h2><?php parcial('filtros', ['conservar' => ['tab'], 'filtros' => $filtros]); ?></div>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva">
    <thead><tr><th>Número</th><th>Qué se vendió</th><th>Capturada a mano</th><th>Fecha</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="4"><?php parcial('vacio', ['titulo' => 'Sin órdenes en modo sombra.', 'texto' => 'Aparecen en cuanto llegue la primera notificación de una cuenta conectada.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $o): $cancelada = $o['estado_externo'] === 'cancelled'; ?>
      <tr class="<?= !$o['venta_id'] && !$cancelada && !$o['es_full'] ? 'fila-alerta' : ($cancelada ? 'fila-inactiva' : '') ?>">
        <td class="celda-principal"><span class="mono fuerte"><?= e($o['numero_venta']) ?></span><div class="mov-sub">ML · <?= e($o['cuenta']) ?><?= $o['es_full'] ? ' · Full' : '' ?><?= $cancelada ? ' · cancelada' : '' ?></div></td>
        <td data-etiqueta="Qué se vendió"><?= e($o['resumen']) ?></td>
        <td data-etiqueta="Capturada a mano"><?php if ($o['venta_id']): ?><a href="?p=venta&amp;id=<?= (int)$o['venta_id'] ?>" class="mono"><?= e((string)$o['folio']) ?></a>
            <?= $o['diferencia'] ? '<div class="rojo">' . e($o['diferencia']) . '</div>' : '<div class="verde">Coincide</div>' ?>
          <?php elseif ($o['es_full']): ?><span class="sutil">Full (no pasa por bodega)</span>
          <?php elseif ($cancelada): ?><span class="sutil">—</span>
          <?php else: ?><span class="rojo fuerte">No se ha capturado</span><?php endif; ?></td>
        <td data-etiqueta="Fecha"><?= e(date('d/m/y', strtotime($o['fecha_venta']))) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>
  <?php if ($sin_orden): ?>
    <h2>Capturadas a mano sin orden en ML</h2>
    <p class="sutil">Ventas de Mercado Libre de los últimos 7 días cuyo número no coincide con ninguna orden: revisa si el número o la cuenta están mal escritos.</p>
    <ul class="resultados-liga">
      <?php foreach ($sin_orden as $v): ?>
        <li><span><a href="?p=venta&amp;id=<?= (int)$v['id'] ?>" class="mono fuerte"><?= e($v['folio']) ?></a> <span class="mov-sub">ML · <?= e($v['cuenta']) ?> · núm. <?= e((string)$v['numero_venta']) ?></span></span>
          <span class="mov-sub"><?= e(date('d/m/y', strtotime($v['fecha_venta']))) ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

<?php elseif ($tab === 'log'): ?>

  <p class="sutil">Cada llamada a Mercado Libre y WooCommerce, sin tokens ni llaves. Se guardan 30 días.</p>
  <div class="barra-herramientas">
    <form method="get" class="buscador-escaneo" role="search">
      <input type="hidden" name="p" value="integraciones"><input type="hidden" name="tab" value="log">
      <?php foreach (['destino', 'resultado'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
        <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
      <?php endforeach; ?>
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Ruta, por ejemplo /orders" autocomplete="off">
    </form>
    <?php parcial('filtros', ['conservar' => ['tab', 'q'], 'filtros' => $filtros]); ?>
  </div>
  <div class="tabla-scroll">
  <table class="tabla tabla-responsiva tabla-log">
    <thead><tr><th>Cuándo</th><th>Dónde</th><th>Llamada</th><th class="num">HTTP</th><th class="num">ms</th><th>Error</th></tr></thead>
    <tbody>
    <?php if (!$pg['filas']): ?>
      <tr class="fila-vacia"><td colspan="6"><?php parcial('vacio', ['titulo' => 'Sin llamadas registradas.', 'texto' => 'Aquí aparecen cuando se conecte la primera cuenta o tienda.']); ?></td></tr>
    <?php endif; ?>
    <?php foreach ($pg['filas'] as $l): $mal = $l['error'] !== null || !$l['http'] || (int)$l['http'] >= 400; ?>
      <tr class="<?= $mal ? 'fila-alerta' : '' ?>">
        <td class="celda-principal"><?= e(fecha_corta($l['creado'])) ?></td>
        <td data-etiqueta="Dónde"><?= e($destino_txt($l)) ?></td>
        <td data-etiqueta="Llamada" class="mono"><?= e($l['metodo']) ?> <?= e($l['ruta']) ?></td>
        <td data-etiqueta="HTTP" class="num <?= $mal ? 'rojo fuerte' : '' ?>"><?= $l['http'] ? (int)$l['http'] : '—' ?></td>
        <td data-etiqueta="ms" class="num"><?= $l['ms'] !== null ? (int)$l['ms'] : '—' ?></td>
        <td data-etiqueta="Error"><?= e((string)$l['error']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php parcial('paginacion', ['pg' => $pg]); ?>

<?php elseif ($tab === 'tiendas'): ?>

  <?php if ($requisitos): ?>
    <div class="aviso aviso-error"><strong>Todavía no se pueden guardar llaves:</strong>
      <ul><?php foreach ($requisitos as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <div class="dos-col">
    <section class="tarjeta">
      <h2><?= $tienda ? 'Editar ' . e($tienda['nombre']) : 'Agregar tienda' ?></h2>
      <form method="post" class="form-apilado" autocomplete="off">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="tienda_guardar">
        <?php if ($tienda): ?><input type="hidden" name="id" value="<?= (int)$tienda['id'] ?>"><?php endif; ?>
        <label>Nombre <input name="nombre" required maxlength="60" value="<?= e($tienda['nombre'] ?? '') ?>" placeholder="Ej. Xtreme Chiwas"></label>
        <label>Dirección de la tienda <input name="url_base" type="url" required maxlength="200" inputmode="url" value="<?= e($tienda['url_base'] ?? '') ?>" placeholder="https://xtremechiwas.com">
          <small class="ayuda">La dirección principal de la tienda, con https.</small></label>
        <?php $ph = $tienda ? 'Déjalo vacío para conservar el guardado' : ''; ?>
        <label>Consumer key <input name="consumer_key" class="mono" maxlength="200" <?= $tienda ? '' : 'required' ?> placeholder="<?= e($ph ?: 'ck_…') ?>" spellcheck="false" autocapitalize="none"></label>
        <label>Consumer secret <input name="consumer_secret" type="password" class="mono" maxlength="200" <?= $tienda ? '' : 'required' ?> placeholder="<?= e($ph ?: 'cs_…') ?>" autocomplete="new-password"></label>
        <label>Secreto del webhook <input name="webhook_secret" type="password" class="mono" maxlength="200" <?= $tienda ? '' : 'required' ?> placeholder="<?= e($ph) ?>" autocomplete="new-password">
          <small class="ayuda">El mismo texto que pongas en "Secret" al crear los webhooks en WooCommerce.</small></label>
        <fieldset class="grupo-opciones">
          <legend>Pedidos que crean venta</legend>
          <?php $sel = explode(',', (string)($tienda['estados_que_crean_venta'] ?? 'processing')); ?>
          <?php foreach (ESTADOS_WOO_VENTA as $k => $t): ?>
            <label class="check"><input type="checkbox" name="estados[]" value="<?= e($k) ?>" <?= in_array($k, $sel, true) ? 'checked' : '' ?>> <?= e($t) ?></label>
          <?php endforeach; ?>
          <small class="ayuda">"Procesando" es un pedido pagado. Marca "En espera" solo si aceptas transferencias y quieres apartar antes de confirmar el pago.</small>
        </fieldset>
        <?php if ($tienda): ?><label class="check"><input type="checkbox" name="activo" value="1" <?= $tienda['activo'] ? 'checked' : '' ?>> Tienda activa</label><?php endif; ?>
        <p class="sutil">Las llaves se guardan cifradas y nunca se vuelven a mostrar.</p>
        <div class="fila-form">
          <button class="btn btn-primario" <?= $requisitos ? 'disabled' : '' ?>>Guardar tienda</button>
          <?php if ($tienda): ?><a class="btn" href="?p=integraciones&amp;tab=tiendas">Agregar otra</a><?php endif; ?>
        </div>
      </form>
    </section>
    <section class="tarjeta">
      <h2>Tiendas</h2>
      <?php if (!$tiendas): ?><p class="sutil">Todavía no hay tiendas.</p><?php endif; ?>
      <?php foreach ($tiendas as $t): ?>
        <div class="renglon-tienda <?= $t['activo'] ? '' : 'fila-inactiva' ?>">
          <div><a href="?p=integraciones&amp;tab=tiendas&amp;tienda=<?= (int)$t['id'] ?>" class="fuerte"><?= e($t['nombre']) ?></a>
            <div class="mov-sub"><?= e($t['url_base']) ?> · canal "<?= e($t['canal']) ?>" · último webhook: <?= e($hace($t['ultimo_webhook'])) ?></div></div>
          <details class="json-crudo"><summary>Webhooks a crear en esta tienda</summary>
            <p class="mov-sub">En WooCommerce → Ajustes → Avanzado → Webhooks, crea tres (Estado: activo, versión de API: WP REST API v3):
              Pedido creado, Pedido actualizado y Pedido eliminado, todos con esta URL:</p>
            <pre class="mono"><?= e($url_app) ?>/integraciones/woo_webhook.php?tienda=<?= (int)$t['id'] ?></pre>
            <p class="mov-sub">Opcional: Producto actualizado, con la misma URL, para que los cambios de SKU se vean sin esperar a la siguiente importación.
              En cada producto que se venda en la tienda, activa "Gestionar inventario" (pestaña Inventario); si no, el stock que mandamos no se aplica.</p></details>
        </div>
      <?php endforeach; ?>
    </section>
  </div>

<?php elseif ($tab === 'api'): ?>

  <p class="sutil">Llaves para que otros sistemas consulten y registren en el inventario con las mismas reglas que las pantallas.
    Cada llave tiene sus permisos, un límite de <?= API_LIMITE_MINUTO ?> peticiones por minuto y todo lo que escribe queda en la bitácora con su nombre.</p>
  <?php if ($llave_nueva): ?>
    <div class="aviso aviso-aviso">
      <strong>Copia la llave ahora: no se vuelve a mostrar.</strong>
      <pre class="mono llave-nueva"><?= e($llave_nueva) ?></pre>
      <p class="mov-sub">Se manda en el encabezado <span class="mono">Authorization: Bearer …</span>, nunca en la dirección. Si se pierde, revócala y crea otra.</p>
    </div>
  <?php endif; ?>
  <div class="dos-col">
    <section class="tarjeta">
      <h2>Nueva llave</h2>
      <form method="post" class="form-apilado" autocomplete="off">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="llave_crear">
        <label>¿Para qué sistema es? <input name="nombre" required maxlength="60" placeholder="Ej. Sistema de facturación"></label>
        <fieldset class="grupo-opciones">
          <legend>Qué puede hacer</legend>
          <?php foreach (PERMISOS_API as $k => [$texto]): ?>
            <label class="check"><input type="checkbox" name="permisos[]" value="<?= e($k) ?>" <?= $k === 'consultar' ? 'checked' : '' ?>> <?= e($texto) ?></label>
          <?php endforeach; ?>
          <small class="ayuda">Dale solo lo que necesita. "Cancelar ventas" actúa como administrador para cancelar.</small>
        </fieldset>
        <div><button class="btn btn-primario">Crear llave</button></div>
      </form>
      <p class="mov-sub">Dirección: <span class="mono"><?= e($url_app) ?>/api.php/productos</span> (o <span class="mono"><?= e($url_app) ?>/api/productos</span>). Las rutas están en el LEEME.</p>
    </section>
    <section class="tarjeta">
      <h2>Llaves</h2>
      <?php if (!$llaves): ?><p class="sutil">Todavía no hay llaves.</p><?php endif; ?>
      <ul class="resultados-liga">
        <?php foreach ($llaves as $l): ?>
          <li class="<?= $l['activa'] ? '' : 'fila-inactiva' ?>">
            <span><span class="fuerte"><?= e($l['nombre']) ?></span> <span class="mono mov-sub"><?= e($l['prefijo']) ?>…</span>
              <span class="mov-sub">· <?= e(implode(', ', array_map(fn($p) => PERMISOS_API[$p][0] ?? $p, explode(',', (string)$l['permisos'])))) ?></span>
              <span class="mov-sub">· creada por <?= e((string)$l['creada_por_nombre']) ?> el <?= e(fecha_corta($l['creada'])) ?>
                · último uso: <?= $l['ultimo_uso'] ? e(fecha_corta($l['ultimo_uso'])) : 'nunca' ?> · <?= (int)$l['uso_dia'] ?> peticiones en 24 h
                <?= $l['activa'] ? '' : ' · revocada el ' . e(fecha_corta((string)$l['revocada'])) ?></span></span>
            <?php if ($l['activa']): ?>
              <form method="post" onsubmit="return confirm('¿Revocar esta llave? El sistema que la usa deja de funcionar de inmediato.')">
                <?= campo_csrf() ?><input type="hidden" name="accion" value="llave_revocar"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                <button class="link-rojo">Revocar</button></form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  </div>

<?php endif; ?>
