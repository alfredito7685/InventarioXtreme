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
    // En celular el resultado queda abajo: se desplaza para que se vea completo (botones incluidos)
    if (window.innerWidth < 760) setTimeout(function () { res.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }, 60);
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
    if (typeof cerrarSug === 'function') cerrarSug();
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
    $('estado-txt').textContent = activo ? 'Listo: escanea con el lector o escribe para buscar' : 'Toca aquí para que el lector escriba en la caja';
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
  var ultimosDeBaja = [];
  function buscar(codigo) {
    return api('api_buscar&codigo=' + encodeURIComponent(codigo)).then(function (j) { ultimosDeBaja = j.dados_de_baja || []; return j.productos; });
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
    if (trabajando && !cola.length) return;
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
    if (ultimosDeBaja.length) {
      var b = ultimosDeBaja[0];
      return error('Este producto está dado de baja',
        '<div class="res-producto"><div><div class="res-nombre">' + esc(nombre(b)) + '</div><span class="mono sutil">' + esc(b.sku) + '</span></div></div>' +
        '<p class="res-nota">No se registró nada. Si debe seguir en el inventario, reactívalo desde su ficha.</p>' +
        '<div class="res-acciones"><a class="btn" href="?p=producto&id=' + b.id + '">Ver producto</a></div>');
    }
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

  function verificar(codigo, idElegido) {
    var usarEsperado = $('usar-esperado').checked;
    if (usarEsperado && !esperado) {
      return buscar(codigo).then(function (lista) {
        if (idElegido) lista = lista.filter(function (x) { return x.id === idElegido; });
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
    return api('api_chequeo', { codigo: codigo, producto_id: idElegido || null, esperado_id: esperado ? esperado.id : null, referencia: ref.value.trim() }).then(function (j) {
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

  /* ---------- Lector USB / Bluetooth o persona escribiendo ----------
     Un lector escribe todo el código en unos milisegundos y da Enter: se registra al momento.
     Una persona escribe más lento: se muestran sugerencias y se pide confirmar antes de mover stock. */
  var teclas = [], pegado = false, relojSug = null, sugs = [], sugActiva = -1, pedidoSug = 0;
  var lista_sug = $('sugerencias');
  function esLector() {
    if (pegado || teclas.length < 3) return false;
    var prom = (teclas[teclas.length - 1] - teclas[0]) / (teclas.length - 1);
    return prom <= 35;
  }
  function reiniciarTeclas() { teclas = []; pegado = false; }
  function cerrarSug() { lista_sug.hidden = true; lista_sug.innerHTML = ''; sugs = []; sugActiva = -1; inp.setAttribute('aria-expanded', 'false'); }
  function resaltar(txt, q) {
    var t = esc(txt), palabras = q.trim().split(/\s+/).filter(Boolean);
    palabras.forEach(function (w) {
      var i = t.toLowerCase().indexOf(esc(w).toLowerCase());
      if (i >= 0) t = t.slice(0, i) + '<mark>' + t.slice(i, i + esc(w).length) + '</mark>' + t.slice(i + esc(w).length);
    });
    return t;
  }
  function pintarSug(q) {
    lista_sug.innerHTML = '';
    if (!sugs.length) {
      lista_sug.innerHTML = '<li class="sug-vacio">No hay productos con «' + esc(q) + '».</li>';
    }
    sugs.forEach(function (p, i) {
      var li = document.createElement('li');
      li.setAttribute('role', 'option');
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'sug' + (i === sugActiva ? ' activa' : '');
      b.innerHTML = '<strong>' + resaltar(nombre(p), q) + '</strong><span class="mono">SKU ' + resaltar(p.sku, q) + '</span>' +
        '<span class="stock' + (p.es_kit ? '' : (p.stock <= 0 ? ' stock-rojo' : (p.stock_min > 0 && p.stock <= p.stock_min ? ' stock-ambar' : ''))) + '">' + (p.es_kit ? 'Kit' : fmt(p.stock)) + '</span>';
      b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
      b.addEventListener('click', function () { elegirManual(p); });
      li.appendChild(b); lista_sug.appendChild(li);
    });
    if (sugs.length) {
      var pie = document.createElement('li');
      pie.className = 'sug-pie';
      pie.innerHTML = '<span><kbd>↑</kbd> <kbd>↓</kbd> elegir</span><span><kbd>Enter</kbd> seleccionar</span><span><kbd>Esc</kbd> cerrar</span>';
      lista_sug.appendChild(pie);
    }
    lista_sug.hidden = false;
    inp.setAttribute('aria-expanded', 'true');
  }
  function pedirSug(q) {
    var n = ++pedidoSug;
    return api('api_sugerir&q=' + encodeURIComponent(q)).then(function (j) {
      if (n !== pedidoSug) return null;
      sugs = j.productos; sugActiva = sugs.length ? 0 : -1;
      return sugs;
    });
  }
  inp.addEventListener('paste', function () { pegado = true; });
  inp.addEventListener('input', function () {
    if (!inp.value) { reiniciarTeclas(); cerrarSug(); return; }
    clearTimeout(relojSug);
    var q = inp.value.trim();
    if (!q) { cerrarSug(); return; }
    // Espera a que se deje de escribir; un lector termina antes y nunca ve sugerencias.
    relojSug = setTimeout(function () {
      if (esLector()) return;
      pedirSug(q).then(function (r) { if (r && inp.value.trim() === q) pintarSug(q); }).catch(function () {});
    }, 180);
  });
  inp.addEventListener('keydown', function (ev) {
    if (ev.key.length === 1) { if (!inp.value) reiniciarTeclas(); teclas.push(performance.now()); return; }
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      if (lista_sug.hidden || !sugs.length) return;
      ev.preventDefault();
      sugActiva = (sugActiva + (ev.key === 'ArrowDown' ? 1 : -1) + sugs.length) % sugs.length;
      lista_sug.querySelectorAll('.sug').forEach(function (b, i) { b.classList.toggle('activa', i === sugActiva); if (i === sugActiva) b.scrollIntoView({ block: 'nearest' }); });
      return;
    }
    if (ev.key === 'Escape') { cerrarSug(); return; }
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    clearTimeout(relojSug);
    var v = inp.value.trim();
    if (!v) return;
    if (esLector()) {
      inp.value = ''; reiniciarTeclas(); cerrarSug();
      encolar(v);
      return;
    }
    // Lo escribió una persona: elige de la lista y confirma antes de mover nada.
    if (!lista_sug.hidden && sugActiva >= 0 && sugs[sugActiva]) { elegirManual(sugs[sugActiva]); return; }
    pedirSug(v).then(function (r) {
      if (!r) return;
      var exactos = r.filter(function (p) { return p.exacto; });
      if (exactos.length === 1) { elegirManual(exactos[0]); return; }
      if (r.length) { pintarSug(v); return; }
      cerrarSug();
      buscar(v).then(function () { noEncontrado(v); });
    }).catch(function (e) { error(e.message); });
  });
  inp.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== inp) cerrarSug(); }, 150); });

  function elegirManual(p) {
    cerrarSug();
    inp.value = ''; reiniciarTeclas();
    if (modo === 'chequeo') {
      verificar(p.sku, p.id).catch(function (e) { error(e.message); }).then(enfocar);
      return;
    }
    if (modo === 'ajuste') {
      trabajando = true;
      pedirConteo(p).catch(function (e) { error(e.message); }).then(function () { trabajando = false; enfocar(); siguiente(); });
      return;
    }
    confirmarMovimiento(p);
  }

  function confirmarMovimiento(p) {
    var n = piezas();
    pendienteAjuste = p;
    var signo = modo === 'salida' ? -1 : 1;
    var titulo = { entrada: '¿Registrar entrada?', salida: '¿Registrar salida?', devolucion: '¿Registrar devolución?' }[modo];
    var cuerpo = '<div class="res-producto"><div><div class="res-nombre">' + esc(nombre(p)) + '</div><span class="mono sutil">' + esc(p.sku) + '</span></div>' +
      (p.es_kit ? '<div class="res-stock"><span class="res-delta neg">Kit</span></div>'
                : '<div class="res-stock"><span class="res-delta ' + (signo < 0 ? 'neg' : 'pos') + '">' + (signo < 0 ? '−' : '+') + fmt(n) + '</span><span>' + fmt(p.stock) + ' →</span><b>' + fmt(p.stock + signo * n) + '</b></div>') +
      '</div>' + (p.es_kit ? '<p class="res-nota">Es un kit: se descuenta cada pieza.</p>' : '') +
      (ref.value.trim() ? '<p class="res-nota">Referencia: <span class="mono">' + esc(ref.value.trim()) + '</span></p>' : '') +
      '<div class="confirmar-mov"><button type="button" class="btn btn-primario btn-grande" id="conf-si">' + titulo.replace('¿', '').replace('?', '') + '</button>' +
      '<button type="button" class="btn btn-grande" id="conf-no">Cancelar</button></div>' +
      '<p class="res-nota">Lo escribiste a mano, por eso te pido confirmar. Con el lector se registra directo.</p>';
    mostrar('res-espera', ICO[modo], titulo, cuerpo);
    var si = $('conf-si'), no = $('conf-no');
    setTimeout(function () { si.focus(); }, 30);
    function fin() { pendienteAjuste = null; document.removeEventListener('keydown', teclasConf, true); }
    function teclasConf(ev) {
      if (ev.key === 'Escape') { ev.preventDefault(); no.click(); return; }
      // Si llega un escaneo (o empiezas a escribir otra cosa), se cancela esta confirmación
      // y lo tecleado va a la caja de código para no perder nada.
      if (ev.key.length === 1 && ev.key !== ' ' && document.activeElement !== inp && !ev.ctrlKey && !ev.metaKey) {
        ev.preventDefault();
        fin(); res.hidden = true; siguiente();
        inp.focus();
        inp.value = ev.key; reiniciarTeclas(); teclas.push(performance.now());
      }
    }
    document.addEventListener('keydown', teclasConf, true);
    no.onclick = function () { fin(); res.hidden = true; enfocar(); siguiente(); };
    si.onclick = function () {
      si.disabled = true; no.disabled = true;
      fin();
      trabajando = true;
      mover(p, n).catch(function (e) { error(e.message); }).then(function () { trabajando = false; enfocar(); siguiente(); });
    };
  }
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

  // Avisa si cierras la página con escaneos todavía en fila
  window.addEventListener('beforeunload', function (ev) {
    if (cola.length || trabajando || pendienteAjuste) { ev.preventDefault(); ev.returnValue = ''; }
  });

  cambiarModo(modo, true);
  pintarRef();
  pintarEstado();
  // La pista del selector necesita medidas reales (después de cargar la fuente)
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(moverPista);
  setTimeout(moverPista, 60);
})();
