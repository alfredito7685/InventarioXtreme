/* Pantalla de escaneo: funciona con lectores USB/Bluetooth (escriben el código + Enter)
   y con la cámara del celular o la computadora. */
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

  /* ---------- Sonidos ---------- */
  var ctx = null;
  function beep(ok) {
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      var o = ctx.createOscillator(), g = ctx.createGain();
      o.type = ok ? 'sine' : 'square';
      o.frequency.value = ok ? 1250 : 220;
      g.gain.value = 0.12;
      o.connect(g); g.connect(ctx.destination);
      o.start(); o.stop(ctx.currentTime + (ok ? 0.12 : 0.45));
    } catch (e) {}
    if (!ok && navigator.vibrate) navigator.vibrate([120, 60, 120]);
  }

  /* ---------- Utilidades ---------- */
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function nombre(p) { return (p.marca ? p.marca + ' ' : '') + p.modelo; }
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

  /* ---------- Llamadas al servidor ---------- */
  function api(pagina, datos) {
    var opciones = { credentials: 'same-origin', headers: { 'X-CSRF': window.CSRF } };
    var url = '?p=' + pagina;
    if (datos) {
      var fd = new FormData();
      Object.keys(datos).forEach(function (k) { if (datos[k] != null) fd.append(k, datos[k]); });
      opciones.method = 'POST';
      opciones.body = fd;
    }
    return fetch(url, opciones).then(function (r) {
      return r.json().catch(function () { throw new Error('Respuesta inválida del servidor (¿se cerró la sesión?)'); })
        .then(function (j) { if (!r.ok) throw new Error(j.error || 'Error ' + r.status); return j; });
    });
  }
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
        b.innerHTML = '<strong>' + esc(nombre(p)) + '</strong><span class="mono">SKU ' + esc(p.sku) + '</span><span>Stock ' + (p.es_kit ? '—' : p.stock) + '</span>';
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
    var datos = { tipo: modo, producto_id: p.id, cantidad: cantidad, referencia: ref.value };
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
      if (p.es_kit) html += '<div class="sutil">Kit ' + esc(p.sku) + ': se descontó cada pieza.</div>';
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
      '<button class="btn btn-primario">Guardar conteo</button> <button type="button" class="btn" id="cancelar-conteo">Cancelar</button></form>');
    var c = $('conteo');
    setTimeout(function () { c.focus(); }, 30);
    $('cancelar-conteo').onclick = function () { pendienteAjuste = null; res.hidden = true; enfocar(); };
    $('form-conteo').onsubmit = function (ev) {
      ev.preventDefault();
      var n = parseInt(c.value, 10);
      if (isNaN(n) || n < 0) return;
      var prod = pendienteAjuste;
      pendienteAjuste = null;
      mover(prod, n).catch(function (e) {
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
          $('esperado-txt').textContent = nombre(p) + ' · SKU ' + p.sku;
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
        agregarReciente({ tipo: 'chequeo', cantidad: '', stock_despues: '' }, { sku: codigo, marca: '', modelo: 'No encontrado' }, 'no');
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
  var nombresTipo = { entrada: 'Entrada', salida: 'Salida', devolucion: 'Devolución', ajuste: 'Ajuste', chequeo: 'Chequeo' };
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

  /* ---------- Lector USB / Bluetooth y teclado ---------- */
  inp.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); procesar(inp.value); }
  });
  // Si se pierde el foco por un clic en zona vacía, regresa a la caja de código
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (pendienteAjuste || !$('elegir').hidden) return;
    if (t.closest('input, select, textarea, button, a, label, video')) return;
    enfocar();
  });

  /* ---------- Cámara ---------- */
  var stream = null, lectorZX = null, detector = null, ultimo = { c: '', t: 0 }, corriendo = false;
  function leido(codigo) {
    var ahora = Date.now();
    if (codigo === ultimo.c && ahora - ultimo.t < 2500) return; // evita leer dos veces el mismo
    ultimo = { c: codigo, t: ahora };
    if (pendienteAjuste || ocupado) return;
    procesar(codigo);
  }
  function abrirCamara() {
    $('camara').hidden = false;
    var video = $('video');
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      alert('Este navegador no permite usar la cámara. La app debe abrirse con https.');
      cerrarCamara();
      return;
    }
    var formatos = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code'];
    var usarNativo = false;
    if ('BarcodeDetector' in window) {
      try { detector = new window.BarcodeDetector({ formats: formatos }); usarNativo = true; } catch (e) { usarNativo = false; }
    }
    if (usarNativo) {
      navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } }, audio: false })
        .then(function (s) {
          stream = s; video.srcObject = s; return video.play();
        }).then(function () {
          corriendo = true;
          (function ciclo() {
            if (!corriendo) return;
            detector.detect(video).then(function (r) {
              if (r && r.length) leido(r[0].rawValue);
            }).catch(function () {}).then(function () { if (corriendo) setTimeout(ciclo, 180); });
          })();
        }).catch(errorCamara);
    } else if (window.ZXing) {
      var hints = new Map();
      var F = ZXing.BarcodeFormat;
      hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE]);
      hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
      lectorZX = new ZXing.BrowserMultiFormatReader(hints, 300);
      corriendo = true;
      lectorZX.decodeFromConstraints({ video: { facingMode: { ideal: 'environment' } }, audio: false }, video, function (r) {
        if (r && corriendo) leido(r.getText());
      }).catch(errorCamara);
    } else {
      alert('No se pudo cargar el lector de cámara.');
      cerrarCamara();
    }
  }
  function errorCamara(e) {
    alert('No se pudo abrir la cámara: ' + (e && e.message ? e.message : e) + '\nRevisa el permiso de cámara del navegador.');
    cerrarCamara();
  }
  function cerrarCamara() {
    corriendo = false;
    if (lectorZX) { try { lectorZX.reset(); } catch (e) {} lectorZX = null; }
    if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
    $('camara').hidden = true;
    enfocar();
  }
  $('btn-camara').addEventListener('click', abrirCamara);
  $('cerrar-camara').addEventListener('click', cerrarCamara);

  cambiarModo(modo);
})();
