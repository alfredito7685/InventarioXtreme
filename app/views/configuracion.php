<?php
/** Configuración (5.12): empresa, logo, apariencia y duración de la sesión. */
$nombres_color = [
    'color_principal' => 'Color de botones',
    'color_texto_principal' => 'Color del texto de los botones',
    'color_fondo' => 'Color de fondo',
];
?>
<h1>Configuración</h1>
<p class="sutil">Datos de la empresa, logo, colores y cuánto dura una sesión. Cada cambio queda en la bitácora.</p>

<div class="config-secciones">
<section class="tarjeta">
  <h2>Empresa</h2>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="empresa">
    <label>Nombre de la empresa <input name="empresa_nombre" value="<?= e($empresa) ?>" maxlength="60" required>
      <span class="sutil">Aparece en la barra de arriba, en la pantalla de entrada y en las notas de venta.</span></label>
    <label>Nombre del sistema <input name="sistema_nombre" value="<?= e($sistema) ?>" maxlength="60" required>
      <span class="sutil">Por ejemplo "Inventario".</span></label>
    <div><button class="btn btn-primario">Guardar</button></div>
  </form>
</section>

<section class="tarjeta">
  <h2>Logo</h2>
  <div class="config-logo">
    <div class="logo-actual">
      <?php if ($logo_actual !== ''): ?><img src="<?= e($logo_actual) ?>" alt="Logo actual">
      <?php else: ?><span class="logo-marca" style="font-size:1.4rem"><?= e(iniciales_empresa()) ?></span><?php endif; ?>
    </div>
    <form method="post" enctype="multipart/form-data" class="form-grid">
      <?= campo_csrf() ?><input type="hidden" name="accion" value="logo">
      <input type="hidden" name="MAX_FILE_SIZE" value="<?= LOGO_MAX_BYTES ?>">
      <label>Cambiar logo <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
        <span class="sutil">PNG, JPG o WEBP de hasta 1 MB. Se usa en la barra, en la entrada y como ícono de la pestaña.</span></label>
      <div><button class="btn btn-primario">Subir logo</button></div>
    </form>
    <?php if ($logo_actual !== ''): ?>
      <form method="post"><?= campo_csrf() ?><input type="hidden" name="accion" value="logo_original">
        <button class="btn">Usar el logo original</button></form>
    <?php endif; ?>
  </div>
</section>

<section class="tarjeta">
  <h2>Apariencia</h2>
  <p class="sutil">Solo cambia los colores del diseño actual. El texto de los botones debe leerse bien (contraste de 4.5:1 o más).</p>
  <form method="post" id="form-apariencia" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="apariencia">
    <div class="colores">
      <?php foreach ($nombres_color as $clave => $txt): ?>
        <div class="color-campo" data-color="<?= $clave ?>">
          <strong><?= e($txt) ?></strong>
          <div class="color-sugeridos" role="group" aria-label="Opciones sugeridas para <?= e(mb_strtolower($txt)) ?>">
            <?php foreach (COLORES_SUGERIDOS[$clave] as $c): ?>
              <button type="button" data-valor="<?= $c ?>" style="background:<?= $c ?>" aria-label="<?= $c ?>" aria-pressed="<?= $colores[$clave] === $c ? 'true' : 'false' ?>"></button>
            <?php endforeach; ?>
          </div>
          <div class="color-entrada">
            <input type="color" value="<?= e($colores[$clave]) ?>" aria-label="<?= e($txt) ?>">
            <input type="text" name="<?= $clave ?>" value="<?= e($colores[$clave]) ?>" pattern="#[0-9A-Fa-f]{6}" maxlength="7" required
                   data-original="<?= e(COLORES_ORIGINALES[$clave]) ?>" data-guardado="<?= e($colores[$clave]) ?>" aria-label="<?= e($txt) ?> en hexadecimal">
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <div>
      <strong>Vista previa</strong>
      <div class="vista-previa" id="vista-previa">
        <span class="vp-boton" id="vp-boton">Registrar venta</span>
        <span>Texto normal sobre el fondo</span>
      </div>
    </div>
    <div class="aviso aviso-error aviso-contraste" id="aviso-contraste" hidden></div>
    <p class="sutil" id="sin-cambios">No has cambiado nada todavía.</p>
    <div class="acciones">
      <button class="btn btn-primario" id="guardar-apariencia" disabled>Guardar apariencia</button>
      <button class="btn" name="accion" value="apariencia_original" formnovalidate>Restablecer originales</button>
    </div>
  </form>
</section>

<section class="tarjeta">
  <h2>Sesiones</h2>
  <p class="sutil">En bodega los turnos son largos: si la sesión se cierra muy pronto, habrá que volver a entrar a media jornada.</p>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="sesiones">
    <label>Cerrar tras estos minutos sin usar la pantalla <input type="number" name="sesion_inactividad_min" min="5" max="1440" value="<?= (int)$inactividad ?>" required>
      <span class="sutil">720 = 12 horas, que es como funciona hoy.</span></label>
    <label>Cerrar a estas horas de haber entrado, aunque se use <input type="number" name="sesion_max_horas" min="0" max="72" value="<?= (int)$max_horas ?>" required>
      <span class="sutil">0 = sin máximo.</span></label>
    <div><button class="btn btn-primario">Guardar</button></div>
  </form>
</section>

<section class="tarjeta">
  <h2>Mercado Libre Full</h2>
  <p class="sutil">Sirven para avisar a tiempo y para armar los envíos sugeridos.</p>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="full">
    <label>Días que tarda un envío en estar disponible en Full <input type="number" name="dias_reabasto_full" min="1" max="60" value="<?= (int)$reabasto_full ?>" required inputmode="numeric">
      <span class="sutil">Desde que sale de bodega hasta que ML lo pone a la venta.</span></label>
    <label>Días de venta que debe cubrir cada envío <input type="number" name="dias_objetivo_full" min="1" max="180" value="<?= (int)$objetivo_full ?>" required inputmode="numeric"></label>
    <div><button class="btn btn-primario">Guardar</button></div>
  </form>
</section>

<section class="tarjeta">
  <h2>Velocidad con Mercado Libre</h2>
  <p class="sutil">Mercado Libre cuenta el límite por aplicación; este número es para toda la app, no por cuenta.</p>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="ml_velocidad">
    <label>Llamadas por segundo a Mercado Libre <input type="number" name="ml_llamadas_por_segundo" min="1" max="20" value="<?= (int)$ml_por_segundo ?>" required inputmode="numeric">
      <span class="sutil">De 1 a 20 (5 por defecto). Si en Integraciones aparecen muchos "más despacio" (429), bájalo.</span></label>
    <div><button class="btn btn-primario">Guardar</button></div>
  </form>
</section>

<section class="tarjeta">
  <h2>Nota de venta</h2>
  <p class="sutil">Lo que se imprime en el encabezado y el pie de cada nota de venta, junto con el nombre y el logo de la empresa.</p>
  <form method="post" class="form-grid">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="nota">
    <label>Dirección <input name="empresa_direccion" value="<?= e($datos_nota['direccion']) ?>" maxlength="255" placeholder="Calle, número, colonia, ciudad, C.P."></label>
    <label>Teléfono <input name="empresa_telefono" value="<?= e($datos_nota['telefono']) ?>" maxlength="40" inputmode="tel"></label>
    <label>RFC <input name="empresa_rfc" value="<?= e($datos_nota['rfc']) ?>" maxlength="13"></label>
    <label>Leyenda al pie <textarea name="nota_leyenda" maxlength="255" rows="3" placeholder="Ej. Revise su mercancía al recibirla. Devoluciones con 10 % de cargo."><?= e($datos_nota['leyenda']) ?></textarea>
      <span class="sutil">Políticas de devolución, garantía o datos para pagar.</span></label>
    <div><button class="btn btn-primario">Guardar</button></div>
  </form>
</section>
</div>
<script src="assets/configuracion.js?v=1" defer></script>
