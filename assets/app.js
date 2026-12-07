(function () {
  'use strict';
  var m = document.querySelector('meta[name="csrf"]');
  window.CSRF = m ? m.content : '';

  // Utilidades compartidas por todas las pantallas.
  window.App = {
    // Escapa texto para meterlo en HTML.
    esc: function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; },
    // Llama a ?p=<pagina>. Con datos hace POST (con CSRF); sin datos, GET. Regresa el JSON o lanza el error del servidor.
    api: function (pagina, datos) {
      var opciones = { credentials: 'same-origin', headers: { 'X-CSRF': window.CSRF } };
      if (datos) {
        var fd = new FormData();
        Object.keys(datos).forEach(function (k) { if (datos[k] != null) fd.append(k, datos[k]); });
        opciones.method = 'POST';
        opciones.body = fd;
      }
      return fetch('?p=' + pagina, opciones).then(function (r) {
        return r.json().catch(function () { throw new Error('Respuesta inválida del servidor (¿se cerró la sesión?)'); })
          .then(function (j) {
            if (j.sesion === 'cerrada') { location.href = '?p=login'; throw new Error(j.error || 'Tu sesión se cerró.'); }
            if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; });
      });
    }
  };

  // Cada 20 s: contadores del menú (alertas, por resurtir, ventas por validar) y si la sesión sigue abierta.
  // Este fetch no cuenta como uso de la pantalla. Si la sesión se cerró (desde Seguridad o por tiempo), va a la entrada.
  function revisarSesion() {
    if (document.hidden) return;
    fetch('?p=api_contadores', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (j.sesion === 'cerrada') { location.href = '?p=login'; return; }
      document.querySelectorAll('[data-contador]').forEach(function (b) {
        var n = j[b.dataset.contador];
        if (n == null) return;
        // Solo se muestra si hay algo pendiente (nunca un 0).
        b.textContent = n > 99 ? '99+' : (n > 0 ? n : '');
        b.hidden = !(n > 0);
      });
    }).catch(function () {});
  }
  // Menús desplegables de arriba (campanita, actividad): se cierran al tocar fuera o al abrir otro.
  document.addEventListener('click', function (ev) {
    document.querySelectorAll('details.desplegable[open]').forEach(function (d) {
      if (!d.contains(ev.target)) d.removeAttribute('open');
    });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') document.querySelectorAll('details.desplegable[open]').forEach(function (d) { d.removeAttribute('open'); });
  });
  if (document.body.hasAttribute('data-con-sesion')) {
    setInterval(revisarSesion, 20000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) revisarSesion(); });
  }

  // Seleccionar todo en tablas con casillas
  document.querySelectorAll('[data-todos]').forEach(function (c) {
    c.addEventListener('change', function () {
      document.querySelectorAll('input[name="' + c.dataset.todos + '"]').forEach(function (x) { x.checked = c.checked; });
    });
  });

  // Renglones que abren una ficha (tr[data-href]); los clics en ligas, botones o formularios se respetan.
  document.addEventListener('click', function (ev) {
    var tr = ev.target.closest('tr[data-href]');
    if (!tr || ev.target.closest('a, button, input, select, label, form')) return;
    location.href = tr.getAttribute('data-href');
  });

  // Botón "Deshacer" de la tabla de movimientos (_tabla_movimientos.php)
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-deshacer]');
    if (!b) return;
    if (!confirm('¿Deshacer este movimiento? Se registra el movimiento contrario.')) return;
    b.disabled = true;
    App.api('api_deshacer', { id: b.dataset.deshacer }).then(function () { location.reload(); })
      .catch(function (e) { alert(e.message); b.disabled = false; });
  });
})();
