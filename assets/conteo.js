/* Conteo físico (app/views/conteo.php): cada escaneo suma 1 al producto en el servidor y refresca la tabla.
   El botón ✎ de la tabla fija la cantidad (cajas cerradas o para corregir un escaneo de más).
   Si el código es de varios productos, se pregunta cuál y se recuerda para los siguientes escaneos. */
(function () {
  'use strict';
  var raiz = document.getElementById('conteo-captura');
  if (!raiz) return;
  var $ = function (id) { return document.getElementById(id); };
  var esc = App.esc, api = App.api, beep = Escaner.beep;
  var conteo = raiz.dataset.conteo;
  var inp = $('conteo-codigo'), estado = $('conteo-estado'), resultados = $('conteo-resultados');
  var porCodigo = {};
  var cola = Promise.resolve(); // los escaneos se mandan en orden, uno tras otro

  function mostrar(clase, html) {
    estado.className = 'resultado ' + clase;
    estado.innerHTML = html;
    estado.hidden = false;
  }
  function error(e) {
    beep(false);
    mostrar('res-error', '<div class="res-titulo">✗ ' + esc(e.message || e) + '</div>');
  }
  function ficha(p) {
    return '<strong>' + esc(p.nombre) + '</strong>' + (p.descripcion ? '<div class="mov-sub">' + esc(p.descripcion) + '</div>' : '') +
      '<div class="sutil">' + esc([p.sku ? 'SKU ' + p.sku : '', p.ubicacion || ''].filter(Boolean).join(' · ')) + '</div>';
  }
  function enfocar() { if ($('elegir').hidden) { inp.focus(); inp.select(); } }

  function elegirEnVentana(lista) {
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      $('elegir-titulo').textContent = 'Este código es de varios productos: ¿cuál es?';
      cont.innerHTML = '';
      lista.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = ficha(p);
        b.onclick = function () { $('elegir').hidden = true; resolve(p); };
        cont.appendChild(b);
      });
      $('elegir-cancelar').onclick = function () { $('elegir').hidden = true; resolve(null); };
      $('elegir').hidden = false;
    });
  }

  function refrescarTabla() {
    var url = location.search + '&parcial=1';
    return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : null; })
      .then(function (html) { if (html) $('conteo-tabla').innerHTML = html; }).catch(function () {});
  }

  function contar(p, cantidad, modo) {
    return api('api_conteo', { conteo_id: conteo, producto_id: p.id, cantidad: cantidad, modo: modo }).then(function (j) {
      beep(true);
      mostrar('res-ok', '<div class="res-titulo">' + (modo === 'fijar' ? '✓ Cantidad cambiada' : '+' + cantidad) + '</div>' +
        '<div class="res-producto"><strong>' + esc(p.nombre) + '</strong><div class="res-stock">Contado: <b>' + j.contado + '</b></div></div>');
      return refrescarTabla();
    });
  }

  function procesar(texto) {
    texto = (texto || '').trim();
    if (!texto) return;
    inp.value = '';
    resultados.hidden = true;
    cola = cola.then(function () {
      var paso = porCodigo[texto] ? Promise.resolve([porCodigo[texto]])
        : api('api_buscar&texto=1&codigo=' + encodeURIComponent(texto)).then(function (j) { return j.productos; });
      return paso.then(function (lista) {
        if (!lista.length) { beep(false); mostrar('res-error', '<div class="res-titulo">✗ No se encontró</div><div class="mono">' + esc(texto) + '</div>' +
          '<p>Apártalo y avisa a Compras o a un administrador para darlo de alta.</p>'); return; }
        var exacto = lista.length === 1 ? Promise.resolve(lista[0]) : elegirEnVentana(lista);
        return exacto.then(function (p) {
          if (!p) return;
          if (p.es_kit) { error('Un kit no se cuenta: escanea cada una de sus piezas.'); return; }
          porCodigo[texto] = p;
          return contar(p, 1, 'sumar');
        });
      });
    }).catch(error).then(enfocar);
  }

  inp.addEventListener('escaneo', function (ev) {
    ev.preventDefault();
    procesar(ev.detail.codigo);
  });

  // ✎ en la tabla: escribir la cantidad contada.
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-fijar]');
    if (!b) return;
    var txt = prompt('¿Cuántas piezas de ' + b.dataset.nombre + ' hay en el anaquel?', b.dataset.contado);
    if (txt === null) return enfocar();
    var n = parseInt(txt, 10);
    if (!(n >= 0) || String(n) !== txt.trim()) { alert('Escribe un número entero de 0 en adelante.'); return enfocar(); }
    cola = cola.then(function () {
      return contar({ id: b.dataset.fijar, nombre: b.dataset.nombre }, n, 'fijar');
    }).catch(error).then(enfocar);
  });

  enfocar();
})();
