<?php
/** Decir qué producto es un renglón de venta que entró sin ligar (ML o página). */
$puede_apartar = !$pa['es_full'] && $pa['estado'] === 'pendiente_surtir';
?>
<p><a href="?p=integraciones&amp;tab=revision">← Ventas por revisar</a></p>
<h1>Renglón sin producto</h1>

<section class="tarjeta ficha-publicacion">
  <dl>
    <dt>Venta</dt><dd><a href="?p=venta&amp;id=<?= (int)$pa['venta_id'] ?>" class="mono fuerte"><?= e($pa['folio']) ?></a> · <?= e(ESTADOS_VENTA[$pa['estado']] ?? $pa['estado']) ?><?= $pa['es_full'] ? ' · Full' : '' ?></dd>
    <dt>Cantidad</dt><dd class="fuerte"><?= (int)$pa['cantidad'] ?></dd>
    <dt>SKU que llegó</dt><dd class="mono"><?= $pa['sku_externo'] !== null ? e($pa['sku_externo']) : '<span class="sutil">Sin SKU</span>' ?></dd>
    <?php if ($pa['publicacion_id']): ?><dt>Publicación</dt><dd><?= e($pa['pub_titulo'] ?: $pa['externo_id']) ?> <span class="mono sutil"><?= e((string)$pa['externo_id']) ?></span></dd><?php endif; ?>
  </dl>
  <?php if ($pa['producto_id'] !== null): ?>
    <p class="aviso aviso-ok">Este renglón ya tiene producto.</p>
  <?php elseif (!$pa['es_full'] && $pa['estado'] !== 'pendiente_surtir'): ?>
    <p class="aviso aviso-error">La venta ya no está pendiente de surtir: este renglón ya no se puede resolver aquí.</p>
  <?php else: ?>
    <p class="sutil"><?= $puede_apartar ? 'Al elegir el producto, sus piezas quedan apartadas y la venta se puede surtir (si no le faltan otros renglones).' : 'Venta Full: solo se anota el producto para los reportes; no toca el stock.' ?></p>
  <?php endif; ?>
</section>

<?php if ($pa['producto_id'] === null && ($pa['es_full'] || $pa['estado'] === 'pendiente_surtir')): ?>
<section class="tarjeta">
  <h2>¿Qué producto es?</h2>
  <?php parcial('buscador_escaneo', ['conservar' => ['partida'], 'placeholder' => 'Nombre, SKU o código', 'autofocus' => true]); ?>
  <?php if ($buscado !== '' && !$resultados): ?><p class="sutil">Nada coincide con "<?= e($buscado) ?>".</p><?php endif; ?>
  <ul class="resultados-liga">
    <?php foreach ($resultados as $r): if (!$r['activo']) continue; ?>
      <li>
        <span><span class="fuerte"><?= e($r['nombre']) ?></span> <span class="mov-sub mono"><?= e((string)$r['sku']) ?></span>
          <span class="mov-sub">· disponible <?= disponible_producto($r) ?><?= $r['es_kit'] ? ' · kit' : '' ?></span></span>
        <form method="post">
          <?= campo_csrf() ?><input type="hidden" name="producto_id" value="<?= (int)$r['id'] ?>">
          <?php if ($pa['publicacion_id'] && !$pa['pub_producto']): ?>
            <label class="check mov-sub"><input type="checkbox" name="ligar_publicacion" value="1" checked> Ligar también la publicación</label>
          <?php endif; ?>
          <button class="btn btn-chico btn-primario">Es este</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
