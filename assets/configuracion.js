/* Configuración → Apariencia: vista previa en vivo con variables CSS y revisión de contraste (WCAG 4.5:1). */
(function () {
  'use strict';
  var form = document.getElementById('form-apariencia');
  if (!form) return;
  var HEX = /^#[0-9a-f]{6}$/i;
  var TINTA = '#1f2328';
  var aviso = document.getElementById('aviso-contraste');
  var sinCambios = document.getElementById('sin-cambios');
  var guardar = document.getElementById('guardar-apariencia');
  var vp = document.getElementById('vista-previa');
  var vpBoton = document.getElementById('vp-boton');

  function lum(hex) {
    return [1, 3, 5].map(function (i) {
      var s = parseInt(hex.substr(i, 2), 16) / 255;
      return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
    }).reduce(function (a, v, i) { return a + v * [0.2126, 0.7152, 0.0722][i]; }, 0);
  }
  function contraste(a, b) {
    var l1 = lum(a), l2 = lum(b);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
  }
  function campo(clave) { return form.querySelector('input[name="' + clave + '"]'); }

  function actualizar() {
    var v = {};
    var validos = true, cambiado = false;
    ['color_principal', 'color_texto_principal', 'color_fondo'].forEach(function (k) {
      var c = campo(k);
      var val = c.value.trim();
      v[k] = val;
      var ok = HEX.test(val);
      c.setCustomValidity(ok ? '' : 'Escribe el color como #RRGGBB');
      if (!ok) validos = false;
      if (val.toLowerCase() !== c.dataset.guardado.toLowerCase()) cambiado = true;
      var caja = c.closest('[data-color]');
      if (ok) caja.querySelector('input[type=color]').value = val.toLowerCase();
      caja.querySelectorAll('[data-valor]').forEach(function (b) {
        b.setAttribute('aria-pressed', String(b.dataset.valor.toLowerCase() === val.toLowerCase()));
      });
    });
    var problemas = [];
    if (validos) {
      // Vista previa: solo dentro del recuadro, para no cambiar la pantalla mientras se decide.
      vp.style.background = v.color_fondo;
      vpBoton.style.background = v.color_principal;
      vpBoton.style.color = v.color_texto_principal;
      var c1 = contraste(v.color_texto_principal, v.color_principal);
      var c2 = contraste(TINTA, v.color_fondo);
      if (c1 < 4.5) problemas.push('El texto de los botones no se leería bien (contraste ' + c1.toFixed(1) + ':1; mínimo 4.5:1).');
      if (c2 < 4.5) problemas.push('Con ese fondo el texto no se leería bien (contraste ' + c2.toFixed(1) + ':1; mínimo 4.5:1).');
    }
    aviso.hidden = !problemas.length;
    aviso.textContent = problemas.join(' ');
    sinCambios.hidden = cambiado;
    guardar.disabled = !cambiado || !validos || problemas.length > 0;
  }

  form.addEventListener('input', function (ev) {
    var t = ev.target;
    if (t.type === 'color') {
      t.closest('[data-color]').querySelector('input[type=text]').value = t.value;
    }
    actualizar();
  });
  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-valor]');
    if (!b) return;
    b.closest('[data-color]').querySelector('input[type=text]').value = b.dataset.valor;
    actualizar();
  });
  form.addEventListener('submit', function (ev) {
    var boton = ev.submitter;
    if (boton && boton.value === 'apariencia_original' && !confirm('¿Regresar a los colores originales?')) ev.preventDefault();
  });
  actualizar();
})();
