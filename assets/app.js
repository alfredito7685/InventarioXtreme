(function () {
  'use strict';
  var raiz = document.documentElement;
  var m = document.querySelector('meta[name="csrf"]');
  window.CSRF = m ? m.content : '';

  /* ---------- Tema claro / oscuro ---------- */
  function temaActual() {
    return raiz.dataset.tema || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'oscuro' : 'claro');
  }
  function pintarTema() {
    var oscuro = temaActual() === 'oscuro';
    document.querySelectorAll('[data-tema-txt]').forEach(function (s) { s.textContent = oscuro ? 'Modo claro' : 'Modo oscuro'; });
    document.querySelectorAll('meta[name="theme-color"]').forEach(function (x) { x.content = oscuro ? '#08080A' : '#F5F5F7'; x.removeAttribute('media'); });
  }
  document.querySelectorAll('[data-tema-toggle]').forEach(function (b) {
    b.addEventListener('click', function () {
      var nuevo = temaActual() === 'oscuro' ? 'claro' : 'oscuro';
      raiz.dataset.tema = nuevo;
      try { localStorage.setItem('tema', nuevo); } catch (e) {}
      pintarTema();
    });
  });
  if (raiz.dataset.tema) pintarTema(); else document.querySelectorAll('[data-tema-txt]').forEach(function (s) { s.textContent = temaActual() === 'oscuro' ? 'Modo claro' : 'Modo oscuro'; });

  /* ---------- Hoja "Más" ---------- */
  var hoja = document.getElementById('mas');
  if (hoja && hoja.showModal) {
    document.querySelectorAll('[data-abrir-mas]').forEach(function (b) {
      b.addEventListener('click', function () { hoja.showModal(); });
    });
    document.querySelectorAll('[data-cerrar-mas]').forEach(function (b) { b.addEventListener('click', function () { hoja.close(); }); });
    hoja.addEventListener('click', function (ev) {
      var r = hoja.getBoundingClientRect();
      if (ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom) hoja.close();
    });
  }

  /* ---------- Diálogo propio (en lugar de confirm/alert) ---------- */
  var dlg = document.getElementById('dialogo');
  window.preguntar = function (o) {
    o = o || {};
    if (!dlg || !dlg.showModal) return Promise.resolve(o.soloAviso ? true : window.confirm((o.titulo || '') + '\n' + (o.texto || '')));
    document.getElementById('dialogo-titulo').textContent = o.titulo || '';
    document.getElementById('dialogo-texto').textContent = o.texto || '';
    var ico = document.getElementById('dialogo-ico');
    ico.className = 'dialogo-ico' + (o.peligro ? ' peligro' : '');
    ico.innerHTML = o.icono === false ? '' : '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h0"/></svg>';
    var si = document.getElementById('dialogo-si'), no = document.getElementById('dialogo-no');
    si.textContent = o.si || 'Aceptar';
    si.className = 'btn ' + (o.peligro ? 'btn-peligro' : 'btn-primario');
    no.textContent = o.no || 'Cancelar';
    no.hidden = !!o.soloAviso;
    dlg.returnValue = '';
    return new Promise(function (resolve) {
      dlg.addEventListener('close', function fin() {
        dlg.removeEventListener('close', fin);
        resolve(dlg.returnValue === 'si');
      });
      dlg.showModal();
      setTimeout(function () { (o.soloAviso || !o.peligro ? si : no).focus(); }, 30);
    });
  };
  window.avisar = function (titulo, texto) { return window.preguntar({ titulo: titulo, texto: texto, soloAviso: true, si: 'Entendido' }); };

  // Formularios que piden confirmación: <form data-confirmar="¿…?">
  document.querySelectorAll('form[data-confirmar]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (f.dataset.ok === '1') return;
      ev.preventDefault();
      window.preguntar({ titulo: f.dataset.confirmar, texto: f.dataset.detalle || '', si: f.dataset.si || 'Sí', peligro: true }).then(function (ok) {
        if (ok) { f.dataset.ok = '1'; f.requestSubmit ? f.requestSubmit() : f.submit(); }
      });
    });
  });

  /* ---------- Insignia de alertas: se actualiza cada minuto ---------- */
  if (document.querySelector('[href="?p=alertas"]')) {
    setInterval(function () {
      fetch('?p=api_alertas', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        document.querySelectorAll('[href="?p=alertas"]').forEach(function (a) {
          var b = a.querySelector('[data-insignia]');
          if (j.abiertas > 0) {
            if (!b) {
              b = document.createElement('span'); b.className = 'insignia'; b.setAttribute('data-insignia', '');
              (a.querySelector('.tab-ico') || a).appendChild(b);
            }
            b.textContent = j.abiertas;
          } else if (b) { b.remove(); }
        });
      }).catch(function () {});
    }, 60000);
  }

  /* ---------- Filtros en vivo: <form data-vivo="id-de-la-zona"> ---------- */
  document.querySelectorAll('form[data-vivo]').forEach(function (f) {
    var zona = document.getElementById(f.dataset.vivo);
    if (!zona) return;
    var reloj = null, pedido = 0;
    function cargar() {
      var params = new URLSearchParams(new FormData(f));
      Array.from(params.keys()).forEach(function (k) { if (params.get(k) === '') params.delete(k); });
      var url = '?' + params.toString(), n = ++pedido;
      zona.style.opacity = '.55';
      fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
        if (n !== pedido) return;
        var nueva = new DOMParser().parseFromString(html, 'text/html').getElementById(f.dataset.vivo);
        if (nueva) { zona.innerHTML = nueva.innerHTML; history.replaceState(null, '', url); }
      }).catch(function () {}).then(function () { if (n === pedido) zona.style.opacity = ''; });
    }
    f.addEventListener('input', function (ev) { clearTimeout(reloj); reloj = setTimeout(cargar, ev.target.type === 'search' ? 250 : 0); });
    f.addEventListener('submit', function (ev) { ev.preventDefault(); clearTimeout(reloj); cargar(); });
  });

  /* ---------- Seleccionar todo ---------- */
  document.querySelectorAll('[data-todos]').forEach(function (c) {
    c.addEventListener('change', function () {
      document.querySelectorAll('input[name="' + c.dataset.todos + '"]').forEach(function (x) { x.checked = c.checked; });
    });
  });

  /* ---------- Filas que abren su producto ---------- */
  document.querySelectorAll('tr[data-href]').forEach(function (tr) {
    tr.addEventListener('click', function (ev) { if (!ev.target.closest('a, button, input')) location.href = tr.dataset.href; });
  });

  /* ---------- Luz que sigue al cursor ---------- */
  if (window.matchMedia('(hover: hover) and (prefers-reduced-motion: no-preference)').matches) {
    document.querySelectorAll('.luz').forEach(function (el) {
      el.addEventListener('pointermove', function (ev) {
        var r = el.getBoundingClientRect();
        el.style.setProperty('--mx', (ev.clientX - r.left) + 'px');
        el.style.setProperty('--my', (ev.clientY - r.top) + 'px');
      });
    });
  }
})();
