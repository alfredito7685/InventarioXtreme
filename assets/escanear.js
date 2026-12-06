/* Pantalla Escanear (entrada, salida, devolución, corrección y chequeo).
   Usa el módulo Escaner (escaner.js) para el lector y la cámara, y App.api (app.js) para el servidor. */
(function () {
  'use strict';
  var raiz = document.getElementById('escaner');
  if (!raiz) return;

  var info = JSON.parse(document.getElementById('modos-info').textContent);
  var puedeCrear = raiz.dataset.puedeCrear === '1';
  var puedeDeshacer = raiz.dataset.puedeDeshacer === '1';
  var $ = function (id) { return document.getElementById(id); };
  var inp = $('codigo'), cant = $('cantidad'), ref = $('referencia'), res = $('resultado');
  var modo = document.querySelector('.modo.activo').dataset.modo;
  var esperado = null;      // producto esperado en chequeo
  var ocupado = false;
  var pendienteAjuste = null;
  var beep = Escaner.beep, esc = App.esc, api = App.api;

  var escaner = Escaner.montar(inp, {
    onCodigo: procesar,
    boton: $('btn-camara'),
    aceptaLectura: function () { return !pendienteAjuste && !ocupado; },
    puedeEnfocar: function () { return !pendienteAjuste && $('elegir').hidden; },
    mantenerFoco: true
  });

  /* ---------- Utilidades ---------- */
  // id_cliente de cada envío: si la señal falla y se reenvía, el servidor no lo duplica.
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = new Uint8Array(16);
    crypto.getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return (x + 0x100).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }
  function nombre(p) { return (p.marca ? p.marca + ' ' : '') + (p.nombre || ''); }
  function sku(p) { return p.sku ? 'SKU ' + p.sku : 'sin SKU'; }
  function mostrar(clase, html) {
    res.className = 'resultado ' + clase;
    res.innerHTML = html;
    res.hidden = false;
  }
  function enfocar() { if (!pendienteAjuste) { inp.focus(); inp.select(); } }

  /* ---------- Modo ---------- */
  function cambiarModo(m) {
    modo = m;
    document.querySelectorAll('.modo').forEach(function (b) { b.classList.toggle('activo', b.dataset.modo === m); });
    $('modo-ayuda').textContent = info[m][1];
    var esAjuste = m === 'ajuste', esCheq = m === 'chequeo';
    $('lbl-cantidad').hidden = esAjuste || esCheq;
    $('lbl-mantener').hidden = esAjuste || esCheq;
    $('lbl-esperado').hidden = !esCheq;
    $('esperado-box').hidden = !(esCheq && $('usar-esperado').checked);
    pendienteAjuste = null;
    res.hidden = true;
    enfocar();
  }
  document.querySelectorAll('.modo').forEach(function (b) {
    b.addEventListener('click', function () { cambiarModo(b.dataset.modo); });
  });
  $('usar-esperado').addEventListener('change', function () {
    esperado = null;
    $('esperado-txt').textContent = 'escanea primero el producto que debe ir';
    $('esperado-box').hidden = !this.checked;
    enfocar();
  });
  $('esperado-limpiar').addEventListener('click', function () {
    esperado = null;
    $('esperado-txt').textContent = 'escanea primero el producto que debe ir';
    enfocar();
  });

  function buscar(codigo) {
    return api('api_buscar&codigo=' + encodeURIComponent(codigo)).then(function (j) { return j.productos; });
  }

  /* ---------- Elegir entre varios productos ---------- */
  function elegir(lista) {
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      cont.innerHTML = '';
      lista.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = '<strong>' + esc(nombre(p)) + '</strong><span class="mono">' + esc(sku(p)) + '</span><span>Stock ' + (p.es_kit ? '—' : p.stock) + '</span>';
        b.onclick = function () { $('elegir').hidden = true; resolve(p); };
        cont.appendChild(b);
      });
      $('elegir-cancelar').onclick = function () { $('elegir').hidden = true; resolve(null); };
      $('elegir').hidden = false;
    });
  }

  /* ---------- Flujo de un escaneo ---------- */
  function procesar(codigo) {
    codigo = (codigo || '').trim();
    if (!codigo || ocupado) return;
    ocupado = true;
    inp.value = '';
    mostrar('res-espera', 'Buscando <span class="mono">' + esc(codigo) + '</span>…');

    var paso;
    if (modo === 'chequeo') paso = chequeo(codigo);
    else paso = buscar(codigo).then(function (lista) {
      if (!lista.length) return noEncontrado(codigo);
      return (lista.length === 1 ? Promise.resolve(lista[0]) : elegir(lista)).then(function (p) {
        if (!p) { res.hidden = true; return; }
        if (modo === 'ajuste') return pedirConteo(p);
        return mover(p, parseInt(cant.value, 10) || 1);
      });
    });
    paso.catch(function (e) {
      beep(false);
      mostrar('res-error', '<div class="res-titulo">✗ ' + esc(e.message) + '</div>');
    }).then(function () { ocupado = false; enfocar(); });
  }

  function noEncontrado(codigo) {
    beep(false);
    mostrar('res-error',
      '<div class="res-titulo">✗ Código no encontrado</div><div class="mono">' + esc(codigo) + '</div>' +
      (puedeCrear ? '<p><a class="btn" href="?p=producto&codigo=' + encodeURIComponent(codigo) + '" target="_blank">Crear producto con este código</a></p>'
                  : '<p>Avisa a Compras o a un administrador para darlo de alta.</p>'));
  }

  function mover(p, cantidad, extra) {
    var datos = { tipo: modo, producto_id: p.id, cantidad: cantidad, referencia: ref.value, id_cliente: uuid() };
    if (extra) Object.keys(extra).forEach(function (k) { datos[k] = extra[k]; });
    return api('api_mover', datos).then(function (j) {
      beep(true);
      var html = '<div class="res-titulo">✓ ' + (modo === 'ajuste' ? 'Conteo registrado' : esc(info[modo][0]) + ' registrada') + '</div>';
      j.movimientos.forEach(function (m) {
        var pp = m.producto;
        var bajo = pp.stock <= 0 ? ' <span class="chip chip-rojo">Agotado</span>'
          : (pp.stock_min > 0 && pp.stock <= pp.stock_min ? ' <span class="chip chip-aviso">En mínimo</span>' : '');
        html += '<div class="res-producto"><strong>' + esc(nombre(pp)) + '</strong> <span class="mono">' + esc(pp.sku) + '</span>' +
          '<div class="res-stock">' + (m.cantidad > 0 ? '+' : '') + m.cantidad + ' · stock ' + m.stock_antes + ' → <b>' + m.stock_despues + '</b>' + bajo + '</div></div>';
        agregarReciente(m, pp);
      });
      if (p.es_kit) html += '<div class="sutil">Kit ' + esc(p.nombre) + ': se descontó cada pieza.</div>';
      mostrar('res-ok', html);
      if (!$('mantener').checked) cant.value = 1;
    });
  }

  function pedirConteo(p) {
    if (p.es_kit) throw new Error('Un kit no se cuenta: cuenta cada pieza por separado.');
    beep(true);
    pendienteAjuste = p;
    mostrar('res-espera',
      '<div class="res-producto"><strong>' + esc(nombre(p)) + '</strong> <span class="mono">' + esc(p.sku) + '</span>' +
      '<div class="res-stock">El sistema dice: <b>' + p.stock + '</b></div></div>' +
      '<form id="form-conteo" class="fila-form"><label>¿Cuántas contaste? <input id="conteo" type="number" min="0" inputmode="numeric" required></label>' +
      '<label id="lbl-motivo-conteo" hidden>Motivo de la diferencia <input id="motivo-conteo" maxlength="255" placeholder="Ej. conteo cíclico, merma, error de captura"></label>' +
      '<button class="btn btn-primario">Guardar conteo</button> <button type="button" class="btn" id="cancelar-conteo">Cancelar</button></form>');
    var c = $('conteo'), mot = $('motivo-conteo');
    // Con diferencia, la corrección necesita motivo (sin diferencia se guarda como conteo).
    c.addEventListener('input', function () {
      var n = parseInt(c.value, 10);
      $('lbl-motivo-conteo').hidden = isNaN(n) || n === p.stock;
    });
    setTimeout(function () { c.focus(); }, 30);
    $('cancelar-conteo').onclick = function () { pendienteAjuste = null; res.hidden = true; enfocar(); };
    $('form-conteo').onsubmit = function (ev) {
      ev.preventDefault();
      var n = parseInt(c.value, 10);
      if (isNaN(n) || n < 0) return;
      if (n !== p.stock && !mot.value.trim()) { $('lbl-motivo-conteo').hidden = false; mot.focus(); return; }
      var prod = pendienteAjuste;
      pendienteAjuste = null;
      mover(prod, n, { motivo: n !== p.stock ? mot.value.trim() : '' }).catch(function (e) {
        beep(false);
        mostrar('res-error', '<div class="res-titulo">✗ ' + esc(e.message) + '</div>');
      }).then(enfocar);
    };
  }

  function chequeo(codigo) {
    var usarEsperado = $('usar-esperado').checked;
    if (usarEsperado && !esperado) {
      return buscar(codigo).then(function (lista) {
        if (!lista.length) return noEncontrado(codigo);
        return (lista.length === 1 ? Promise.resolve(lista[0]) : elegir(lista)).then(function (p) {
          if (!p) { res.hidden = true; return; }
          esperado = p;
          $('esperado-txt').textContent = nombre(p) + ' · ' + sku(p);
          beep(true);
          mostrar('res-espera', '<div class="res-titulo">Ahora escanea el producto que vas a revisar</div>');
        });
      });
    }
    return api('api_chequeo', { codigo: codigo, esperado_id: esperado ? esperado.id : null, referencia: ref.value }).then(function (j) {
      var lista = j.productos;
      if (j.resultado === 'no_encontrado') {
        beep(false);
        mostrar('res-error', '<div class="res-titulo">✗ NO — código no registrado</div><div class="mono">' + esc(codigo) + '</div>');
        agregarReciente({ tipo: 'chequeo', cantidad: '', stock_despues: '' }, { sku: codigo, marca: '', nombre: 'No encontrado' }, 'no');
        return;
      }
      if (j.resultado === 'no_coincide') {
        beep(false);
        mostrar('res-error', '<div class="res-titulo">✗ NO es el producto esperado</div>' +
          '<div>Escaneaste: <strong>' + esc(nombre(lista[0])) + '</strong> <span class="mono">' + esc(lista[0].sku) + '</span></div>' +
          '<div>Debía ser: <strong>' + esc(nombre(j.esperado)) + '</strong> <span class="mono">' + esc(j.esperado.sku) + '</span></div>');
        agregarReciente({ tipo: 'chequeo', cantidad: '', stock_despues: '' }, lista[0], 'no');
        return;
      }
      beep(true);
      var p = j.esperado || lista[0];
      var varios = !j.esperado && lista.length > 1
        ? '<div class="sutil">Este código también es de: ' + lista.slice(1).map(function (x) { return esc(x.sku); }).join(', ') + '</div>' : '';
      mostrar('res-ok', '<div class="res-titulo">✓ CORRECTO</div><div class="res-producto"><strong>' + esc(nombre(p)) + '</strong> <span class="mono">' + esc(p.sku) + '</span>' +
        '<div class="res-stock">Stock: ' + (p.es_kit ? '—' : p.stock) + '</div></div>' + varios);
      agregarReciente({ tipo: 'chequeo', cantidad: '', stock_despues: p.es_kit ? '' : p.stock }, p, 'ok');
    });
  }

  /* ---------- Lista de recientes con Deshacer ---------- */
  var nombresTipo = { entrada: 'Entrada', salida: 'Salida', devolucion: 'Devolución', ajuste: 'Corrección', chequeo: 'Chequeo' };
  function agregarReciente(m, p, chequeoRes) {
    var tb = document.querySelector('#recientes tbody');
    var tr = document.createElement('tr');
    var hora = new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    var tipo = nombresTipo[m.tipo] + (chequeoRes ? (chequeoRes === 'ok' ? ' ✓' : ' ✗') : '');
    var cantTxt = m.cantidad === '' ? '' : (m.cantidad > 0 ? '+' : '') + m.cantidad;
    tr.innerHTML = '<td>' + hora + '</td><td>' + esc(tipo) + '</td><td>' + esc(nombre(p)) + ' <span class="mono sutil">' + esc(p.sku) + '</span></td>' +
      '<td class="num">' + esc(cantTxt) + '</td><td class="num">' + esc(m.stock_despues) + '</td><td class="der"></td>';
    if (chequeoRes === 'no') tr.className = 'fila-rojo';
    if (m.id && puedeDeshacer) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'link'; b.textContent = 'Deshacer';
      b.onclick = function () {
        if (!confirm('¿Deshacer este movimiento?')) return;
        b.disabled = true;
        api('api_deshacer', { id: m.id }).then(function (j) {
          tr.classList.add('tachado');
          b.replaceWith(document.createTextNode('Deshecho · stock ' + j.stock));
        }).catch(function (e) { alert(e.message); b.disabled = false; }).then(enfocar);
      };
      tr.lastChild.appendChild(b);
    }
    tb.insertBefore(tr, tb.firstChild);
    while (tb.children.length > 100) tb.removeChild(tb.lastChild);
  }

  cambiarModo(modo);
  escaner.enfocar();
})();
