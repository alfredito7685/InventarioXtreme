/* Validación en puerta (app/views/venta_validar.php).
   Cada escaneo va al servidor (api_venta_escanear), que guarda el avance: si se corta, se sigue
   desde otro celular. Un producto que no va en la venta suena, vibra y NO suma. */
(function () {
  'use strict';
  var raiz = document.getElementById('validar');
  if (!raiz) return;
  var $ = function (id) { return document.getElementById(id); };
  var esc = App.esc, api = App.api, beep = Escaner.beep;
  var ventaId = raiz.dataset.venta;
  var inp = $('val-codigo'), estado = $('val-estado');
  var cola = Promise.resolve(); // los escaneos se procesan en orden, uno a la vez

  function mostrar(clase, html) {
    estado.className = 'resultado ' + clase;
    estado.innerHTML = html;
  }
  function vibrar() { if (navigator.vibrate) navigator.vibrate([180, 80, 180]); }

  function pintarTotales() {
    var req = 0, esc2 = 0;
    document.querySelectorAll('#val-tabla tbody tr').forEach(function (tr) {
      var r = +tr.dataset.requeridas, e = +tr.dataset.escaneadas;
      req += r; esc2 += e;
      tr.querySelector('.val-n').textContent = e;
      tr.classList.toggle('fila-completa', e >= r);
    });
    $('val-cuenta').textContent = esc2 + ' de ' + req;
    $('val-barra').style.width = (req ? Math.round(esc2 * 100 / req) : 0) + '%';
    $('val-confirmar').hidden = !(req > 0 && esc2 >= req);
  }

  function elegir(opciones) {
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      cont.innerHTML = '';
      opciones.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = '<strong>' + esc(p.nombre) + '</strong>' + (p.descripcion ? '<span class="sutil">' + esc(p.descripcion) + '</span>' : '');
        b.onclick = function () { $('elegir').hidden = true; resolve(p.id); };
        cont.appendChild(b);
      });
      $('elegir-cancelar').onclick = function () { $('elegir').hidden = true; resolve(null); };
      $('elegir').hidden = false;
    });
  }

  function enviar(codigo, productoId) {
    return api('api_venta_escanear', { id: ventaId, codigo: codigo, producto_id: productoId || '' }).then(function (j) {
      switch (j.resultado) {
        case 'ok':
          beep(true);
          var tr = document.querySelector('#val-tabla tr[data-producto="' + j.producto_id + '"]');
          if (tr) tr.dataset.escaneadas = j.escaneadas;
          pintarTotales();
          mostrar('res-ok', '<div class="res-titulo">✓ ' + esc(j.producto) + '</div><div class="res-stock">' + j.escaneadas + ' de ' + j.requeridas + '</div>' +
            (j.completa ? '<p><strong>Venta completa.</strong> Ya puedes confirmar la salida.</p>' : ''));
          return;
        case 'elegir':
          return elegir(j.opciones).then(function (id) { if (id) return enviar(codigo, id); });
        case 'no_va':
          beep(false); vibrar();
          mostrar('res-error', '<div class="res-titulo">✗ Este producto no va en la venta</div><div>' + esc(j.producto || '') + '</div><p>No se sumó. Regrésalo a su lugar.</p>');
          return;
        case 'completa':
          beep(false); vibrar();
          mostrar('res-error', '<div class="res-titulo">✗ Ya se escanearon todas las piezas de este producto</div><div>' + esc(j.producto || '') + '</div>');
          return;
        default:
          beep(false); vibrar();
          mostrar('res-error', '<div class="res-titulo">✗ Código no registrado</div><div class="mono">' + esc(codigo) + '</div>');
      }
    });
  }

  inp.addEventListener('escaneo', function (ev) {
    ev.preventDefault();
    var codigo = (ev.detail.codigo || '').trim();
    inp.value = '';
    if (!codigo) return;
    cola = cola.then(function () { return enviar(codigo); }).catch(function (e) {
      beep(false);
      mostrar('res-error', '<div class="res-titulo">✗ ' + esc(e.message) + '</div><p>Vuelve a escanear esa pieza.</p>');
    }).then(function () { inp.focus(); });
  });

  // Si otra persona escanea la misma venta desde otro celular, el avance se actualiza solo.
  setInterval(function () {
    if (document.hidden) return;
    api('api_venta_avance&id=' + ventaId).then(function (j) {
      if (j.estado !== 'pendiente_surtir') { location.href = '?p=venta&id=' + ventaId; return; }
      j.avance.forEach(function (a) {
        var tr = document.querySelector('#val-tabla tr[data-producto="' + a.producto_id + '"]');
        if (tr) { tr.dataset.escaneadas = a.escaneadas; tr.dataset.requeridas = a.requeridas; }
      });
      pintarTotales();
    }).catch(function () {});
  }, 15000);

  pintarTotales();
  inp.focus();
})();
