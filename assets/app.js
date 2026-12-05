(function () {
  'use strict';
  var m = document.querySelector('meta[name="csrf"]');
  window.CSRF = m ? m.content : '';

  // Actualiza el número de alertas cada minuto
  var badge = document.querySelector('.menu a[href="?p=alertas"]');
  if (badge) {
    setInterval(function () {
      fetch('?p=api_alertas', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        var b = document.getElementById('badge-alertas');
        if (j.abiertas > 0) {
          if (!b) { b = document.createElement('span'); b.className = 'chip-rojo'; b.id = 'badge-alertas'; badge.appendChild(document.createTextNode(' ')); badge.appendChild(b); }
          b.textContent = j.abiertas;
        } else if (b) { b.remove(); }
      }).catch(function () {});
    }, 60000);
  }

  // Seleccionar todo en tablas con casillas
  document.querySelectorAll('[data-todos]').forEach(function (c) {
    c.addEventListener('change', function () {
      document.querySelectorAll('input[name="' + c.dataset.todos + '"]').forEach(function (x) { x.checked = c.checked; });
    });
  });
})();
