<?php
/** Ficha de una publicación externa: ligar a mano (con escaneo), colchón, tope y si se sincroniza. */
$donde = $pub['origen'] === 'ml' ? 'Mercado Libre · ' . ($pub['cuenta'] ?? '¿?') : 'Página · ' . ($pub['tienda'] ?? '¿?');
$es_full = ($pub['logistica'] ?? '') === 'fulfillment';
?>
<p><a href="?p=integraciones&amp;tab=sin_ligar">← Publicaciones sin ligar</a></p>
<h1><?= e($pub['titulo'] ?: 'Publicación sin título') ?></h1>

<div class="dos-col">
  <section class="tarjeta ficha-publicacion">
    <h2>Publicación</h2>
    <dl>
      <dt>Dónde</dt><dd><?= e($donde) ?></dd>
      <dt>Id</dt><dd class="mono"><?= e($pub['externo_id']) ?><?= $pub['variacion_id'] !== '' ? ' · variación ' . e($pub['variacion_id']) : '' ?></dd>
      <dt>SKU</dt><dd class="mono"><?= $pub['sku_externo'] !== null ? e($pub['sku_externo']) : '<span class="sutil">Sin SKU</span>' ?></dd>
      <dt>Estado</dt><dd><?= e($pub['estado_externo'] ?? '—') ?><?= $es_full ? ' · <span class="chip chip-mini">Full</span>' : '' ?></dd>
      <dt>Último stock mandado</dt><dd><?= $pub['ultimo_enviado'] === null ? 'Nunca' : (int)$pub['ultimo_enviado'] . ' · ' . e(fecha_corta($pub['ultimo_envio'])) ?></dd>
      <dt>Se publicaría ahora</dt><dd class="fuerte"><?= $publicado === null ? 'No se manda' . ($es_full ? ' (Full: el stock lo lleva Mercado Libre)' : '') : $publicado . ' piezas' ?></dd>
      <?php if ($pub['error']): ?><dt>Error</dt><dd class="rojo"><?= e($pub['error']) ?></dd><?php endif; ?>
    </dl>

    <?php if ($producto): ?>
      <h3>Ligada con</h3>
      <p><a href="?p=producto&amp;id=<?= (int)$producto['id'] ?>" class="fuerte"><?= e($producto['nombre']) ?></a>
        <span class="mono sutil"><?= e((string)$producto['sku']) ?></span>
        <br><span class="mov-sub">Existencia <?= (int)$producto['stock'] ?> · apartado <?= (int)$producto['reservado'] ?> · colchón global <?= (int)$producto['colchon_global'] ?></span></p>
      <form method="post" class="fila-form" onsubmit="return confirm('¿Desligar esta publicación? Deja de recibir stock y sus ventas entran por revisar.')">
        <?= campo_csrf() ?><input type="hidden" name="accion" value="desligar">
        <button class="btn btn-chico">Desligar</button>
      </form>
      <?php if ($otras): ?>
        <h3>Otras publicaciones de este producto</h3>
        <ul class="resultados-liga">
          <?php foreach ($otras as $o): ?>
            <li><span><a href="?p=integraciones&amp;ligar=<?= (int)$o['id'] ?>"><?= e($o['titulo'] ?: $o['externo_id']) ?></a>
              <span class="mov-sub"><?= e($o['origen'] === 'ml' ? 'ML · ' . $o['cuenta'] : 'Página · ' . $o['tienda']) ?></span></span>
              <span class="num"><?= $o['ultimo_enviado'] === null ? '—' : (int)$o['ultimo_enviado'] ?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="tarjeta">
    <h2><?= $producto ? 'Cambiar el producto' : 'Ligar con un producto' ?></h2>
    <?php if ($sugerido && !$producto): ?>
      <div class="aviso aviso-aviso">
        Sugerencia por código de barras: <strong><?= e($sugerido['nombre']) ?></strong> <span class="mono"><?= e((string)$sugerido['sku']) ?></span>
        <form method="post" class="fila-form">
          <?= campo_csrf() ?><input type="hidden" name="accion" value="ligar"><input type="hidden" name="producto_id" value="<?= (int)$sugerido['id'] ?>">
          <button class="btn btn-primario">Ligar con la sugerencia</button>
        </form>
      </div>
    <?php endif; ?>
    <p class="sutil">Busca por nombre, SKU o escanea el código de barras del producto.</p>
    <?php parcial('buscador_escaneo', ['conservar' => ['ligar'], 'placeholder' => 'Nombre, SKU o código', 'autofocus' => !$producto]); ?>
    <?php if ($buscado !== ''): ?>
      <?php if (!$resultados): ?>
        <p class="sutil">Nada coincide con "<?= e($buscado) ?>".<?php if (puede('editar_producto') && !$producto): ?> <a href="?p=producto&amp;publicacion=<?= (int)$pub['id'] ?>">Crear el producto con el SKU de la publicación</a>.<?php endif; ?></p>
      <?php endif; ?>
      <ul class="resultados-liga">
        <?php foreach ($resultados as $r): if (!$r['activo']) continue; ?>
          <li>
            <span><span class="fuerte"><?= e($r['nombre']) ?></span>
              <span class="mov-sub mono"><?= e((string)$r['sku']) ?></span>
              <span class="mov-sub">· existencia <?= (int)$r['stock'] ?><?= $r['es_kit'] ? ' · kit' : '' ?></span></span>
            <?php if ((int)$r['id'] === (int)($producto['id'] ?? 0)): ?>
              <span class="chip chip-mini verde">Ligada</span>
            <?php else: ?>
              <form method="post">
                <?= campo_csrf() ?><input type="hidden" name="accion" value="ligar"><input type="hidden" name="producto_id" value="<?= (int)$r['id'] ?>">
                <button class="btn btn-chico btn-primario">Ligar con este</button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php elseif (puede('editar_producto') && !$producto): ?>
      <p class="sutil">¿No existe en el inventario? <a href="?p=producto&amp;publicacion=<?= (int)$pub['id'] ?>">Crear el producto con el SKU de la publicación</a>.</p>
    <?php endif; ?>
  </section>
</div>

<section class="tarjeta">
  <h2>Cuánto se publica aquí</h2>
  <form method="post" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="ajustes">
    <label>Colchón de esta publicación
      <input name="colchon" type="number" min="0" max="100000" inputmode="numeric" value="<?= (int)$pub['colchon'] ?>">
    </label>
    <label>Máximo a publicar <span class="sutil">(vacío = sin tope)</span>
      <input name="tope" type="number" min="0" max="100000" inputmode="numeric" value="<?= $pub['tope'] === null ? '' : (int)$pub['tope'] ?>">
    </label>
    <label class="check"><input type="checkbox" name="sincroniza" value="1" <?= (int)$pub['sincroniza'] ? 'checked' : '' ?> <?= $es_full ? 'disabled' : '' ?>> Mandarle stock</label>
    <button class="btn">Guardar</button>
  </form>
  <p class="sutil">Se publica: existencia − apartado − colchón global del producto − colchón de esta publicación, sin pasar del máximo.
    En los kits, cuántos kits completos alcanzan con las piezas.</p>
</section>
