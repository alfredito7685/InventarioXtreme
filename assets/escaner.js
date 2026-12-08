/* Pantalla de escaneo: lectores USB/Bluetooth (escriben el código + Enter) y cámara.
   Los escaneos entran a una fila y se procesan uno por uno: ninguno se pierde aunque
   el lector vaya más rápido que el servidor. */
(function () {
  'use strict';
  var raiz = document.getElementById('escaner');
  if (!raiz) return;

  var info = JSON.parse(document.getElementById('modos-info').textContent);
  var ICO = JSON.parse(document.getElementById('iconos').textContent);
  var puedeCrear = raiz.dataset.puedeCrear === '1';
  var puedeDeshacer = raiz.dataset.puedeDeshacer === '1';
  var $ = function (id) { return document.getElementById(id); };
  var inp = $('codigo'), cant = $('cantidad'), ref = $('referencia'), res = $('resultado');
  var modo = raiz.dataset.modo;
  var esperado = null;          // producto esperado al verificar
  var cola = [];                // escaneos pendientes
  var trabajando = false;
  var pendienteAjuste = null;   // producto esperando su conteo
  var eligiendo = false;
  var CONFIRMAR_DESDE = 50;     // piezas por escaneo que piden confirmación
  var nombresTipo = { entrada: 'Entrada', salida: 'Salida', devolucion: 'Devolución', ajuste: 'Conteo', chequeo: 'Verificación' };
  var colorTipo = { entrada: 'var(--m-entrada)', salida: 'var(--m-salida)', devolucion: 'var(--m-devolucion)', ajuste: 'var(--m-ajuste)', chequeo: 'var(--m-chequeo)' };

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
  function fmt(n) { return Number(n).toLocaleString('es-MX'); }
  function mostrar(clase, icono, titulo, cuerpo) {
    res.className = 'resultado ' + clase;
    res.innerHTML = '<span class="res-insignia">' + (icono || '') + '</span>' +
      '<div class="res-titulo">' + titulo + '</div><div class="res-cuerpo">' + (cuerpo || '') + '</div>';
    res.hidden = false;
    // Reinicia la animación de entrada en cada resultado
    res.style.animation = 'none'; void res.offsetWidth; res.style.animation = '';
  }
  function error(msg, cuerpo) {
    beep(false);
    mostrar('res-error', ICO.x, esc(msg), cuerpo || '');
  }
  function enfocar() {
    if (pendienteAjuste || eligiendo) return;
    if (document.activeElement === ref || document.activeElement === cant) return;
    inp.focus({ preventScroll: true }); inp.select();
  }
  function piezas() { var n = parseInt(cant.value, 10); return isNaN(n) || n < 1 ? 1 : n; }

  /* ---------- Modo ---------- */
  var pista = raiz.querySelector('.modos-pista');
  function moverPista() {
    var b = raiz.querySelector('.modo.activo');
    if (!b || !pista) return;
    pista.style.width = b.offsetWidth + 'px';
    pista.style.transform = 'translateX(' + b.offsetLeft + 'px)';
  }
  function cambiarModo(m, inicial) {
    modo = m;
    raiz.dataset.modo = m;
    document.querySelectorAll('.modo').forEach(function (b) {
      var act = b.dataset.modo === m;
      b.classList.toggle('activo', act);
      b.setAttribute('aria-selected', act ? 'true' : 'false');
    });
    moverPista();
    $('modo-ayuda').textContent = info[m][1];
    var esAjuste = m === 'ajuste', esCheq = m === 'chequeo';
    $('lbl-cantidad').hidden = esAjuste || esCheq;
    $('lbl-mantener').hidden = esAjuste || esCheq;
    $('lbl-esperado').hidden = !esCheq;
    $('esperado-box').hidden = !(esCheq && $('usar-esperado').checked);
    if (!inicial) {
      // La referencia es de un pedido: al cambiar de modo se limpia para no mezclar.
      ref.value = ''; pintarRef();
      cant.value = 1;
    }
    pendienteAjuste = null;
    res.hidden = true;
    enfocar();
  }
  document.querySelectorAll('.modo').forEach(function (b) {
    b.addEventListener('click', function () { cambiarModo(b.dataset.modo); });
  });
  window.addEventListener('resize', moverPista);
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

  /* ---------- Piezas por escaneo ---------- */
  $('cant-menos').addEventListener('click', function () { cant.value = Math.max(1, piezas() - 1); });
  $('cant-mas').addEventListener('click', function () { cant.value = Math.min(9999, piezas() + 1); });
  cant.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    var v = cant.value.replace(/\D/g, '');
    // Un número largo aquí es un código que el lector escribió en el campo equivocado.
    if (v.length >= 6) {
      cant.value = 1;
      encolar(v);
      inp.focus();
      return;
    }
    enfocar();
  });
  cant.addEventListener('blur', function () {
    if (cant.value.replace(/\D/g, '').length >= 6) cant.value = 1;
  });

  /* ---------- Referencia visible ---------- */
  function pintarRef() {
    var v = ref.value.trim();
    $('ref-activa-box').hidden = !v;
    $('ref-activa-txt').textContent = v;
  }
  ref.addEventListener('input', pintarRef);
  ref.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); inp.focus(); } });
  $('ref-quitar').addEventListener('click', function () { ref.value = ''; pintarRef(); enfocar(); });

  /* ---------- Estado del lector ---------- */
  var estado = $('estado-lector');
  function pintarEstado() {
    var activo = document.activeElement === inp;
    estado.classList.toggle('dormido', !activo);
    $('estado-txt').textContent = activo ? 'Listo para escanear' : 'Toca aquí para que el lector escriba en la caja';
    var n = cola.length + (trabajando ? 1 : 0);
    $('cola').hidden = n < 2;
    $('cola').textContent = n + ' en fila';
  }
  inp.addEventListener('focus', pintarEstado);
  inp.addEventListener('blur', function () { setTimeout(pintarEstado, 50); });
  estado.addEventListener('click', function () { inp.focus(); });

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
      return r.json().catch(function () { throw new Error('La sesión se cerró o el servidor no respondió. Recarga la página.'); })
        .then(function (j) {
          if (!r.ok) { var e = new Error(j.error || 'Error ' + r.status); e.datos = j; e.status = r.status; throw e; }
          return j;
        });
    }, function () { throw new Error('Sin conexión con el servidor. Revisa el internet e intenta otra vez.'); });
  }
  function buscar(codigo) {
    return api('api_buscar&codigo=' + encodeURIComponent(codigo)).then(function (j) { return j.productos; });
  }

  /* ---------- Elegir entre varios productos ---------- */
  function elegir(lista) {
    eligiendo = true;
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      cont.innerHTML = '';
      function fin(p) { $('elegir').hidden = true; eligiendo = false; resolve(p); }
      lista.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = '<strong>' + esc(nombre(p)) + '</strong><span class="mono">SKU ' + esc(p.sku) + '</span>' +
          '<span class="opcion-stock stock">' + (p.es_kit ? 'Kit' : fmt(p.stock)) + '</span>';
        b.onclick = function () { fin(p); };
        cont.appendChild(b);
      });
      $('elegir-cancelar').onclick = function () { fin(null); };
      $('elegir').hidden = false;
      var primero = cont.querySelector('button'); if (primero) primero.focus();
    });
  }

  /* ---------- Fila de escaneos ---------- */
  function encolar(codigo) {
    codigo = (codigo || '').trim();
    if (!codigo) return;
    cola.push(codigo);
    pintarEstado();
    if (!trabajando) siguiente();
  }
  function siguiente() {
    if (!cola.length || pendienteAjuste || eligiendo) { trabajando = false; pintarEstado(); return; }
    trabajando = true;
    pintarEstado();
    var codigo = cola.shift();
    procesar(codigo).catch(function (e) {
      error(e.message);
    }).then(function () {
      trabajando = false;
      enfocar();
      siguiente();
    });
  }

  function procesar(codigo) {
    if (res.hidden || !res.classList.contains('res-espera')) {
      mostrar('res-espera', ICO.buscar, 'Buscando…', '<span class="mono">' + esc(codigo) + '</span>');
    }
    if (modo === 'chequeo') return verificar(codigo);
    return buscar(codigo).then(function (lista) {
      if (!lista.length) return noEncontrado(codigo);
      return (lista.length === 1 ? Promise.resolve(lista[0]) : elegir(lista)).then(function (p) {
        if (!p) { res.hidden = true; return; }
        if (modo === 'ajuste') return pedirConteo(p);
        return mover(p, piezas());
      });
    });
  }

  function noEncontrado(codigo) {
    error('Código no registrado',
      '<div class="res-producto"><span class="mono">' + esc(codigo) + '</span></div>' +
      (puedeCrear ? '<div class="res-acciones"><a class="btn btn-primario" href="?p=producto&codigo=' + encodeURIComponent(codigo) + '" target="_blank" rel="noopener">Crear producto con este código</a></div>'
                  : '<p class="res-nota">Avisa a Compras o a un administrador para darlo de alta.</p>'));
  }

  function mover(p, cantidad, extra) {
    var pregunta = Promise.resolve(true);
    if (modo !== 'ajuste' && cantidad >= CONFIRMAR_DESDE && !(extra && extra.confirmado)) {
      pregunta = window.preguntar({
        titulo: '¿' + info[modo][0] + ' de ' + fmt(cantidad) + ' piezas?',
        texto: nombre(p) + ' (SKU ' + p.sku + '). Revisa que la cantidad sea correcta.',
        si: 'Sí, ' + fmt(cantidad) + ' piezas'
      });
    }
    return pregunta.then(function (ok) {
      if (!ok) { res.hidden = true; return; }
      var datos = { tipo: modo, producto_id: p.id, cantidad: cantidad, referencia: ref.value.trim() };
      if (extra && extra.sinStock) datos.confirmar_sin_stock = '1';
      return api('api_mover', datos).then(function (j) { exito(p, j); }, function (e) {
        if (e.status === 409 && e.datos && e.datos.confirmar) {
          beep(false);
          var f = e.datos.faltantes || [];
          var txt = f.map(function (x) { return x.sku + ': hay ' + fmt(x.stock) + ' y salen ' + fmt(x.salen); }).join('. ');
          return window.preguntar({
            titulo: 'No alcanza el stock',
            texto: txt + '. Si sigues, el stock quedará en negativo y se avisará para revisar el conteo.',
            si: 'Sacar de todos modos', no: 'Cancelar', peligro: true
          }).then(function (seguir) {
            if (!seguir) { error('Salida cancelada', '<p class="res-nota">No se registró nada.</p>'); return; }
            return mover(p, cantidad, { sinStock: true, confirmado: true });
          });
        }
        throw e;
      });
    });
  }

  function exito(p, j) {
    beep(true);
    var titulo = modo === 'ajuste' ? 'Conteo guardado' : info[modo][0] + ' registrada';
    var html = '';
    j.movimientos.forEach(function (m) {
      var pp = m.producto;
      var estadoStock = pp.stock <= 0 ? ' <span class="chip chip-mini chip-rojo">' + (pp.stock < 0 ? 'Negativo' : 'Agotado') + '</span>'
        : (pp.stock_min > 0 && pp.stock <= pp.stock_min ? ' <span class="chip chip-mini chip-aviso">En mínimo</span>' : '');
      var d = m.cantidad > 0 ? 'pos' : (m.cantidad < 0 ? 'neg' : 'cero');
      html += '<div class="res-producto"><div><div class="res-nombre">' + esc(nombre(pp)) + '</div><span class="mono sutil">' + esc(pp.sku) + '</span>' + estadoStock + '</div>' +
        '<div class="res-stock"><span class="res-delta ' + d + '">' + (m.cantidad > 0 ? '+' : '') + fmt(m.cantidad) + '</span>' +
        '<span>' + fmt(m.stock_antes) + ' →</span><b>' + fmt(m.stock_despues) + '</b></div></div>';
    });
    if (p.es_kit) html += '<p class="res-nota">Kit ' + esc(p.sku) + ': se descontó cada pieza.</p>';
    mostrar('res-ok', ICO.ok, esc(titulo), html);
    agregarReciente(modo, p, j.movimientos);
    if (!$('mantener').checked) cant.value = 1;
  }

  function pedirConteo(p) {
    if (p.es_kit) throw new Error('Un kit no se cuenta: cuenta cada pieza por separado.');
    beep(true);
    pendienteAjuste = p;
    mostrar('res-espera', ICO.ajuste, esc(nombre(p)),
      '<span class="mono sutil">' + esc(p.sku) + '</span> · <span class="sutil">El sistema dice ' + fmt(p.stock) + '</span>' +
      '<form id="form-conteo" class="form-conteo"><label>¿Cuántas contaste? <input id="conteo" type="number" min="0" max="99999" inputmode="numeric" required></label>' +
      '<button class="btn btn-primario btn-grande">Guardar conteo</button> <button type="button" class="btn btn-grande" id="cancelar-conteo">Cancelar</button></form>');
    var c = $('conteo');
    setTimeout(function () { c.focus(); }, 30);
    return new Promise(function (resolve) {
      $('cancelar-conteo').onclick = function () { pendienteAjuste = null; res.hidden = true; resolve(); };
      $('form-conteo').onsubmit = function (ev) {
        ev.preventDefault();
        var n = parseInt(c.value, 10);
        if (isNaN(n) || n < 0) return;
        var prod = pendienteAjuste;
        pendienteAjuste = null;
        mover(prod, n).catch(function (e) { error(e.message); }).then(resolve);
      };
    });
  }

  function verificar(codigo) {
    var usarEsperado = $('usar-esperado').checked;
    if (usarEsperado && !esperado) {
      return buscar(codigo).then(function (lista) {
        if (!lista.length) return noEncontrado(codigo);
        return (lista.length === 1 ? Promise.resolve(lista[0]) : elegir(lista)).then(function (p) {
          if (!p) { res.hidden = true; return; }
          esperado = p;
          $('esperado-txt').textContent = nombre(p) + ' · SKU ' + p.sku;
          beep(true);
          mostrar('res-espera', ICO.chequeo, 'Ahora escanea el producto que vas a empacar', '<span class="sutil">Debe ser: ' + esc(nombre(p)) + '</span>');
        });
      });
    }
    return api('api_chequeo', { codigo: codigo, esperado_id: esperado ? esperado.id : null, referencia: ref.value.trim() }).then(function (j) {
      var lista = j.productos;
      if (j.resultado === 'no_encontrado') {
        error('Código no registrado', '<div class="res-producto"><span class="mono">' + esc(codigo) + '</span></div>');
        agregarReciente('chequeo', { sku: codigo, marca: '', modelo: 'Código no registrado' }, null, 'no');
        return;
      }
      if (j.resultado === 'no_coincide') {
        error('No es el producto del pedido',
          '<div class="res-producto"><div><span class="sutil">Escaneaste</span><div class="res-nombre">' + esc(nombre(lista[0])) + '</div><span class="mono sutil">' + esc(lista[0].sku) + '</span></div></div>' +
          '<div class="res-producto"><div><span class="sutil">Debía ser</span><div class="res-nombre">' + esc(nombre(j.esperado)) + '</div><span class="mono sutil">' + esc(j.esperado.sku) + '</span></div></div>');
        agregarReciente('chequeo', lista[0], null, 'no');
        return;
      }
      beep(true);
      var p = j.esperado || lista[0];
      var varios = !j.esperado && lista.length > 1
        ? '<p class="res-nota">Este código también es de: ' + lista.slice(1).map(function (x) { return esc(x.sku); }).join(', ') + '</p>' : '';
      mostrar('res-ok', ICO.ok, 'Correcto',
        '<div class="res-producto"><div><div class="res-nombre">' + esc(nombre(p)) + '</div><span class="mono sutil">' + esc(p.sku) + '</span></div>' +
        '<div class="res-stock"><span>Stock</span><b>' + (p.es_kit ? '—' : fmt(p.stock)) + '</b></div></div>' + varios);
      agregarReciente('chequeo', p, null, 'ok');
    });
  }

  /* ---------- Lista de escaneos con Deshacer ---------- */
  var lista = $('recientes'), total = 0;
  function agregarReciente(tipo, p, movs, cheq) {
    total++;
    $('vacio-recientes').hidden = true;
    $('cuenta-recientes').textContent = total + (total === 1 ? ' escaneo' : ' escaneos');
    var li = document.createElement('li');
    li.className = 'reciente' + (cheq === 'no' ? ' fila-no' : '');
    li.style.setProperty('--c', colorTipo[tipo]);
    var hora = new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
    var etiqueta = nombresTipo[tipo] + (cheq ? (cheq === 'ok' ? ' correcta' : ' con error') : '');
    var esKit = p.es_kit && movs && movs.length > 1;
    var detalle = esKit ? movs.length + ' piezas: ' + movs.map(function (m) { return m.producto.sku + ' ' + (m.cantidad > 0 ? '+' : '') + m.cantidad; }).join(', ') : esc(p.sku);
    var num = '';
    if (movs && movs.length === 1) {
      var m = movs[0];
      num = '<b class="' + (m.cantidad < 0 ? 'cant-neg' : 'cant-pos') + '">' + (m.cantidad > 0 ? '+' : '') + fmt(m.cantidad) + '</b><span class="sutil">quedan ' + fmt(m.stock_despues) + '</span>';
    } else if (esKit) {
      num = '<b>Kit</b>';
    } else if (cheq === 'ok' && !p.es_kit) {
      num = '<span class="sutil">stock ' + fmt(p.stock) + '</span>';
    }
    li.innerHTML = '<span class="reciente-ico">' + (cheq === 'no' ? ICO.x : (esKit ? ICO.kit : ICO[tipo])) + '</span>' +
      '<span class="reciente-txt"><strong>' + esc(nombre(p)) + '</strong><span class="sutil">' + hora + ' · ' + esc(etiqueta) + ' · <span class="mono">' + (esKit ? esc(detalle) : detalle) + '</span></span></span>' +
      '<span class="reciente-num">' + num + '</span><span class="reciente-acc"></span>';
    if (movs && movs.length && puedeDeshacer) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'btn btn-chico';
      b.innerHTML = ICO.deshacer + '<span>Deshacer</span>';
      b.onclick = function () { deshacer(li, b, p, movs); };
      li.querySelector('.reciente-acc').appendChild(b);
    }
    lista.insertBefore(li, lista.firstChild);
    while (lista.children.length > 100) lista.removeChild(lista.lastChild);
  }

  function deshacer(li, b, p, movs) {
    var kit = movs.length > 1;
    window.preguntar({
      titulo: kit ? '¿Deshacer el kit completo?' : '¿Deshacer este movimiento?',
      texto: kit ? 'Se regresan las ' + movs.length + ' piezas de ' + nombre(p) + '.' : nombre(p) + ': se registra el movimiento contrario y el stock regresa a como estaba.',
      si: 'Deshacer', peligro: true
    }).then(function (ok) {
      if (!ok) { enfocar(); return; }
      b.disabled = true;
      var hechos = 0, ultimo = null;
      movs.reduce(function (cadena, m) {
        return cadena.then(function () { return api('api_deshacer', { id: m.id }).then(function (j) { hechos++; ultimo = j; }); });
      }, Promise.resolve()).then(function () {
        li.classList.add('tachado');
        b.replaceWith(document.createTextNode(kit ? 'Kit deshecho' : 'Deshecho · quedan ' + fmt(ultimo.stock)));
      }).catch(function (e) {
        b.disabled = false;
        if (hechos) { li.classList.add('tachado'); b.replaceWith(document.createTextNode(hechos + ' de ' + movs.length + ' deshechas')); }
        window.avisar('No se pudo deshacer', e.message);
      }).then(enfocar);
    });
  }

  /* ---------- Lector USB / Bluetooth y teclado ---------- */
  inp.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); var v = inp.value; inp.value = ''; encolar(v); }
  });
  // Si se pierde el foco por un clic en zona vacía, regresa a la caja de código
  document.addEventListener('click', function (ev) {
    if (pendienteAjuste || eligiendo) return;
    if (document.querySelector('dialog[open]')) return;
    if (ev.target.closest('input, select, textarea, button, a, label, video, .tabbar, .barra')) return;
    enfocar();
  });

  /* ---------- Cámara ---------- */
  var stream = null, lectorZX = null, detector = null, ultimo = { c: '', t: 0 }, corriendo = false;
  function leido(codigo) {
    var ahora = Date.now();
    if (codigo === ultimo.c && ahora - ultimo.t < 2500) return; // evita leer dos veces el mismo
    ultimo = { c: codigo, t: ahora };
    if (pendienteAjuste || eligiendo) return;
    encolar(codigo);
  }
  function abrirCamara() {
    $('camara').hidden = false;
    var video = $('video');
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      cerrarCamara();
      window.avisar('La cámara no está disponible', 'Este navegador no permite usar la cámara. La app debe abrirse con https.');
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
      cerrarCamara();
      window.avisar('No se pudo cargar el lector de cámara', 'Recarga la página e intenta otra vez.');
    }
  }
  function errorCamara(e) {
    cerrarCamara();
    window.avisar('No se pudo abrir la cámara', (e && e.message ? e.message : String(e)) + '. Revisa el permiso de cámara del navegador.');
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

  cambiarModo(modo, true);
  pintarRef();
  pintarEstado();
  // La pista del selector necesita medidas reales (después de cargar la fuente)
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(moverPista);
  setTimeout(moverPista, 60);
})();
