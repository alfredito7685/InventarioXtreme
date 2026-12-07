/* Entradas, Devoluciones y Dañados (app/views/movimientos.php).
   Escanear o buscar → producto → cantidad y datos → registrar.
   Entradas tiene además el modo "pieza por pieza": cada escaneo suma 1 y los escaneos del mismo
   producto dentro de 3 segundos se juntan en un solo movimiento.
   Cada envío lleva un id_cliente (UUID): si llega dos veces, el servidor no lo duplica. */
(function () {
  'use strict';
  var raiz = document.getElementById('captura');
  if (!raiz) return;

  var $ = function (id) { return document.getElementById(id); };
  var esc = App.esc, api = App.api, beep = Escaner.beep;
  var pantalla = raiz.dataset.pantalla;
  var puedeCrear = raiz.dataset.puedeCrear === '1';
  var inp = $('cap-codigo'), resultados = $('cap-resultados'), form = $('cap-form'), estado = $('cap-estado');
  var cant = $('cap-cantidad'), ref = $('cap-referencia'), mantener = $('cap-mantener'), btnRegistrar = $('cap-registrar');
  var cajaPieza = $('cap-pieza');
  // Entradas: orden de compra y costo (opcionales).
  var ordenSel = $('cap-orden'), ordenInfo = $('cap-orden-info'), costo = $('cap-costo');

  var modo = 'cantidad';      // 'cantidad' | 'pieza' (solo Entradas)
  var elegido = null;         // producto del formulario
  var idEnvio = null;         // id_cliente del envío del formulario; se renueva al registrar con éxito
  var enviando = false;
  var grupo = null;           // pieza por pieza: { p, n, id, timer }
  var porCodigo = {};         // pieza por pieza: variante elegida para un código compartido

  var TITULOS = { entradas: 'Entrada registrada', devoluciones: 'Devolución registrada', danados: 'Dañado registrado' };
  var TIPOS = { entrada: 'Entrada', devolucion: 'Devolución', danado: 'Dañado', salida: 'Salida', ajuste: 'Ajuste' };

  /* ---------- Utilidades ---------- */
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = new Uint8Array(16);
    crypto.getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return (x + 0x100).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }
  function signo(n) { return n > 0 ? '+' + n : (n < 0 ? '−' + Math.abs(n) : '0'); }
  function ficha(p) {
    var datos = [p.sku ? 'SKU ' + p.sku : 'Sin SKU'];
    if (p.ubicacion) datos.push(p.ubicacion);
    datos.push(p.es_kit ? 'Kit' : 'Existencia: ' + p.stock);
    return '<strong>' + esc(p.nombre) + '</strong>' +
      (p.descripcion ? '<div class="mov-sub">' + esc(p.descripcion) + '</div>' : '') +
      '<div class="sutil">' + esc(datos.join(' · ')) + '</div>';
  }
  function mostrar(clase, html) {
    estado.className = 'resultado ' + clase;
    estado.innerHTML = html;
    estado.hidden = false;
  }
  function error(e) {
    beep(false);
    mostrar('res-error', '<div class="res-titulo">✗ ' + esc(e.message || e) + '</div>');
  }
  function enfocar() {
    if (!$('elegir').hidden) return;
    if (modo === 'cantidad' && !form.hidden) { cant.focus(); cant.select(); }
    else { inp.focus(); inp.select(); }
  }
  function buscar(texto) {
    // Código exacto primero; si no hay, busca por nombre, marca, SKU o parte del código.
    return api('api_buscar&texto=1&codigo=' + encodeURIComponent(texto)).then(function (j) { return j.productos; });
  }

  /* ---------- Elegir entre varios (código compartido) ---------- */
  function elegirEnVentana(lista, titulo) {
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      $('elegir-titulo').textContent = titulo || 'Este código es de varios productos: ¿cuál es?';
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

  /* ---------- Escaneo o búsqueda ---------- */
  inp.addEventListener('escaneo', function (ev) {
    ev.preventDefault();
    procesar(ev.detail.codigo);
  });

  function procesar(texto) {
    texto = (texto || '').trim();
    if (!texto) return;
    inp.value = '';
    if (modo === 'pieza') return piezaEscaneada(texto);
    resultados.hidden = true;
    mostrar('res-espera', 'Buscando <span class="mono">' + esc(texto) + '</span>…');
    buscar(texto).then(function (lista) {
      estado.hidden = true;
      if (!lista.length) return noEncontrado(texto);
      if (lista.length === 1) return elegir(lista[0], true);
      mostrarLista(lista, texto);
    }).catch(error).then(enfocar);
  }

  function mostrarLista(lista, texto) {
    resultados.innerHTML = '<p class="sutil">Resultados para "' + esc(texto) + '": elige uno.</p>';
    lista.forEach(function (p) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'opcion';
      b.innerHTML = ficha(p);
      b.onclick = function () { elegir(p, false); };
      resultados.appendChild(b);
    });
    resultados.hidden = false;
  }

  function noEncontrado(texto) {
    beep(false);
    var pareceCodigo = /^\S{4,}$/.test(texto);
    var html = '<div class="res-titulo">✗ No se encontró</div><div class="mono">' + esc(texto) + '</div>';
    if (pareceCodigo && puedeCrear) {
      html += '<p><a class="btn btn-primario" href="?p=producto&codigo=' + encodeURIComponent(texto) + '&volver=' + pantalla + '">Dar de alta producto nuevo</a></p>' +
        '<p class="sutil">Al guardarlo regresas aquí con el producto listo para registrar.</p>';
    } else if (pareceCodigo) {
      html += '<p>Avisa a Compras o a un administrador para darlo de alta.</p>';
    } else {
      html += '<p>Prueba con otra palabra, el SKU o escanea el código.</p>';
    }
    mostrar('res-error', html);
  }

  function elegir(p, sonar) {
    resultados.hidden = true;
    if (p.es_kit && pantalla === 'entradas') return mostrarKit(p);
    elegido = p;
    idEnvio = uuid();
    var avisos = '';
    if (p.es_kit) avisos = '<div class="aviso aviso-aviso sin-margen">Es un kit: se aplica a cada una de sus piezas.</div>';
    else if (pantalla === 'danados' && p.stock <= 0) avisos = '<div class="aviso aviso-error sin-margen">No tiene existencia: no se puede registrar como dañado.</div>';
    $('cap-producto').innerHTML = ficha(p) + avisos;
    if (pantalla === 'danados' && !p.es_kit) cant.max = Math.max(1, p.stock); else cant.removeAttribute('max');
    form.hidden = false;
    if (sonar) beep(true);
    cant.focus();
    cant.select();
  }

  // Un kit no tiene existencia propia: la entrada se hace a cada pieza.
  function mostrarKit(kit) {
    beep(false);
    elegido = null;
    form.hidden = true;
    api('api_piezas_kit&id=' + kit.id).then(function (j) {
      resultados.innerHTML = '<div class="aviso aviso-aviso"><strong>' + esc(kit.nombre) + '</strong> es un kit y no recibe entradas: ' +
        'no tiene existencia propia. Registra la entrada de cada pieza:</div>';
      if (!j.piezas.length) resultados.innerHTML += '<p class="sutil">Este kit no tiene piezas registradas.</p>';
      j.piezas.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = ficha(p) + '<span class="sutil">' + p.por_kit + ' por kit</span>';
        b.onclick = function () { elegir(p, false); };
        resultados.appendChild(b);
      });
      resultados.hidden = false;
    }).catch(error);
  }

  /* ---------- Formulario ---------- */
  function datosExtra(datos) {
    var motivoActivo = pantalla === 'danados' || (pantalla === 'devoluciones' && estadoDevolucion() === 'danado');
    if (pantalla === 'devoluciones') datos.estado = estadoDevolucion();
    if (!motivoActivo) return true;
    var caja = pantalla === 'danados' ? form : $('cap-motivo-devolucion');
    var sel = caja.querySelector('[data-cap="motivo"]'), det = caja.querySelector('[data-cap="detalle"]');
    if (!sel.value) { error('Elige el motivo del dañado.'); var b1 = caja.querySelector('.motivo-botones [data-valor]'); if (b1) b1.focus(); return false; }
    if (sel.value === 'OTRO' && !det.value.trim()) { error('Escribe qué le pasó a la pieza.'); det.focus(); return false; }
    datos.motivo = sel.value;
    datos.detalle = det.value.trim();
    return true;
  }
  function estadoDevolucion() {
    var r = form.querySelector('input[name="estado"]:checked');
    return r ? r.value : 'bueno';
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (!elegido || enviando) return;
    var n = parseInt(cant.value, 10);
    if (!(n >= 1)) { error('La cantidad debe ser 1 o más.'); cant.focus(); return; }
    var datos = { pantalla: pantalla, producto_id: elegido.id, cantidad: n, referencia: ref ? ref.value.trim() : '', id_cliente: idEnvio };
    datosEntrada(datos);
    if (!datosExtra(datos)) return;
    enviando = true;
    btnRegistrar.disabled = true;
    enviar(datos).then(function (ok) { if (ok) limpiarFormulario(); })
      .then(function () { enviando = false; btnRegistrar.disabled = false; enfocar(); });
  });

  $('cap-cancelar').addEventListener('click', function () {
    elegido = null;
    form.hidden = true;
    enfocar();
  });

  function limpiarFormulario() {
    elegido = null;
    idEnvio = null;
    form.hidden = true;
    if (!mantener || !mantener.checked) cant.value = 1;
    // En Entradas la referencia (factura) se queda: suele aplicar a varios productos seguidos.
    if (pantalla !== 'entradas' && ref) ref.value = '';
    // El costo es de cada producto.
    if (costo) costo.value = '';
    if (ventaInfo) ventaInfo.hidden = true;
    form.querySelectorAll('[data-cap="motivo"]').forEach(function (s) { s.value = ''; s.dispatchEvent(new Event('change')); });
    form.querySelectorAll('[data-cap="detalle"]').forEach(function (s) { s.value = ''; });
    var bueno = form.querySelector('input[name="estado"][value="bueno"]');
    if (bueno) { bueno.checked = true; cambiarEstado(); }
  }

  // Envía al servidor. Regresa true si quedó registrado.
  function enviar(datos) {
    return api('api_registrar', datos).then(function (j) {
      beep(true);
      var html = '<div class="res-titulo">✓ ' + TITULOS[pantalla] + '</div>';
      if (j.repetido) html += '<p class="sutil">Ya estaba registrado: no se duplicó.</p>';
      j.movimientos.forEach(function (m) {
        var p = m.producto || {};
        html += '<div class="res-producto"><strong>' + esc(p.nombre) + '</strong>' +
          '<div class="res-stock">' + esc(TIPOS[m.tipo] || m.tipo) + ' ' + signo(m.cantidad) + ' · quedaron <b>' + m.stock_despues + '</b></div></div>';
      });
      mostrar('res-ok', html);
      refrescarTabla();
      if (datos.orden_compra_id) mostrarOrden();
      return true;
    }).catch(function (e) { error(e); return false; });
  }

  /* ---------- Entradas: orden de compra y costo ---------- */
  // Con orden, el costo sale de la orden; sin orden se manda el que se capturó.
  function datosEntrada(datos) {
    if (pantalla !== 'entradas') return;
    if (ordenSel && ordenSel.value) { datos.orden_compra_id = ordenSel.value; return; }
    if (costo && costo.value.trim()) datos.costo = costo.value.trim();
  }
  // Muestra lo que falta por llegar de la orden elegida.
  function mostrarOrden() {
    if (!ordenSel) return;
    var id = ordenSel.value;
    var conOrden = !!id;
    if ($('cap-costo-campo')) $('cap-costo-campo').hidden = conOrden;
    if (!conOrden) { ordenInfo.hidden = true; return; }
    api('api_orden_compra&id=' + encodeURIComponent(id)).then(function (j) {
      if (ordenSel.value !== id) return;
      var faltan = j.partidas.filter(function (x) { return x.recibido < x.pedido; });
      ordenInfo.innerHTML = '<strong>' + esc(j.orden.folio) + '</strong> · ' + esc(j.orden.estado) +
        (faltan.length ? '<div class="sutil">Falta por llegar:</div><ul>' + faltan.map(function (x) {
          return '<li>' + esc(x.nombre) + ': ' + (x.pedido - x.recibido) + ' de ' + x.pedido + '</li>';
        }).join('') + '</ul>' : '<div>✓ Ya llegó todo lo de esta orden.</div>') +
        '<div class="sutil">Lo que no venga en la orden, regístralo sin orden de compra.</div>';
      ordenInfo.hidden = false;
    }).catch(function () { ordenInfo.hidden = true; });
  }
  if (ordenSel) {
    ordenSel.addEventListener('change', function () { mostrarOrden(); enfocar(); });
    mostrarOrden();
  }

  /* ---------- Devoluciones: venta de origen ---------- */
  // Al escribir el folio o número de venta, muestra qué salió y cuánto se puede devolver.
  var ventaInfo = $('cap-venta-info');
  if (ventaInfo && ref) {
    var ultimaRef = null;
    var revisarVenta = function () {
      var r = ref.value.trim();
      if (r === ultimaRef) return;
      ultimaRef = r;
      if (!r) { ventaInfo.hidden = true; return; }
      api('api_venta_referencia&ref=' + encodeURIComponent(r)).then(function (j) {
        if (ref.value.trim() !== r) return;
        if (!j.venta) {
          ventaInfo.innerHTML = '<span class="sutil">No es una venta del sistema: se guarda como referencia.</span>';
        } else {
          var v = j.venta;
          ventaInfo.innerHTML = '<strong>Venta ' + esc(v.folio) + '</strong> · ' + esc(v.estado) + ' · ' + esc(v.fecha) + '<div class="sutil">' + esc(v.canal) + '</div>' +
            (j.piezas.length ? '<ul>' + j.piezas.map(function (x) {
              return '<li>' + esc(x.nombre) + ': salieron ' + x.salio + (x.devuelto ? ', regresaron ' + x.devuelto : '') + '</li>';
            }).join('') + '</ul>' : '<div class="rojo">De esta venta todavía no ha salido nada.</div>');
        }
        ventaInfo.hidden = false;
      }).catch(function () {});
    };
    ref.addEventListener('change', revisarVenta);
    ref.addEventListener('blur', revisarVenta);
  }

  /* ---------- Devoluciones: estado y motivo ---------- */
  function cambiarEstado() {
    var caja = $('cap-motivo-devolucion');
    if (caja) caja.hidden = estadoDevolucion() !== 'danado';
  }
  form.querySelectorAll('input[name="estado"]').forEach(function (r) { r.addEventListener('change', cambiarEstado); });
  // Motivo con botones grandes: cada botón llena el <select> escondido (que es el que se valida y se manda).
  form.querySelectorAll('.motivo-botones').forEach(function (grupo) {
    var sel = grupo.parentNode.querySelector('[data-cap="motivo"]');
    function pintar() {
      grupo.querySelectorAll('[data-valor]').forEach(function (b) {
        var si = b.dataset.valor === sel.value;
        b.classList.toggle('activo', si);
        b.setAttribute('aria-pressed', si ? 'true' : 'false');
      });
    }
    grupo.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-valor]');
      if (!b) return;
      sel.value = b.dataset.valor;
      sel.dispatchEvent(new Event('change'));
    });
    sel.addEventListener('change', pintar);
    pintar();
  });
  // "OTRO" pide escribir el detalle.
  form.querySelectorAll('[data-cap="motivo"]').forEach(function (sel) {
    sel.addEventListener('change', function () {
      var grupoMotivo = sel.closest('.campos-motivo');
      var ayuda = grupoMotivo.querySelector('[data-cap="detalle-ayuda"]');
      var det = grupoMotivo.querySelector('[data-cap="detalle"]');
      var otro = sel.value === 'OTRO';
      ayuda.textContent = otro ? '(obligatorio)' : '(opcional)';
      if (otro) det.focus();
    });
  });

  /* ---------- Pieza por pieza (Entradas) ---------- */
  document.querySelectorAll('[data-modo-captura]').forEach(function (b) {
    b.addEventListener('click', function () { cambiarModo(b.dataset.modoCaptura); });
  });
  function cambiarModo(m) {
    if (m === modo) return;
    cerrarGrupo();
    modo = m;
    document.querySelectorAll('[data-modo-captura]').forEach(function (b) { b.classList.toggle('activo', b.dataset.modoCaptura === m); });
    $('cap-modo-ayuda').textContent = m === 'pieza'
      ? 'Cada escaneo suma 1 pieza. Los escaneos seguidos del mismo producto se juntan en una sola entrada.'
      : 'Escanea o busca el producto, escribe cuántas piezas llegaron y registra.';
    elegido = null;
    form.hidden = true;
    resultados.hidden = true;
    estado.hidden = true;
    // La referencia se sigue usando en pieza por pieza: se muestra fuera del formulario.
    if (ref) (m === 'pieza' ? raiz.insertBefore(ref.closest('label'), cajaPieza) : form.querySelector('.cap-campos').appendChild(ref.closest('label')));
    enfocar();
  }

  function piezaEscaneada(codigo) {
    var paso = porCodigo[codigo] ? Promise.resolve([porCodigo[codigo]]) : buscar(codigo);
    paso.then(function (lista) {
      if (!lista.length) return noEncontrado(codigo);
      return (lista.length === 1 ? Promise.resolve(lista[0]) : elegirEnVentana(lista)).then(function (p) {
        if (!p) return;
        if (p.es_kit) return error('Un kit no recibe entradas: escanea cada una de sus piezas.');
        porCodigo[codigo] = p;
        sumarPieza(p);
      });
    }).catch(error).then(enfocar);
  }

  function sumarPieza(p) {
    if (grupo && grupo.p.id !== p.id) cerrarGrupo();
    if (!grupo) grupo = { p: p, n: 0, id: uuid(), timer: null };
    grupo.n++;
    beep(true);
    clearTimeout(grupo.timer);
    grupo.timer = setTimeout(cerrarGrupo, 3000);
    cajaPieza.innerHTML = '<div class="cap-pieza-cuenta">+' + grupo.n + '</div><div>' + ficha(p) +
      '<div class="sutil">Se registra 3 segundos después del último escaneo.</div></div>' +
      '<button type="button" class="btn" id="cap-pieza-ya">Registrar ya</button>';
    cajaPieza.hidden = false;
    $('cap-pieza-ya').onclick = function () { cerrarGrupo(); enfocar(); };
  }

  function cerrarGrupo() {
    if (!grupo) return;
    var g = grupo;
    grupo = null;
    clearTimeout(g.timer);
    cajaPieza.hidden = true;
    var datos = { pantalla: pantalla, producto_id: g.p.id, cantidad: g.n, referencia: ref ? ref.value.trim() : '', id_cliente: g.id };
    datosEntrada(datos);
    enviar(datos).then(function (ok) {
      if (ok) return;
      // No se registró: se ofrece reintentar con el mismo id_cliente (no se duplica si sí había llegado).
      estado.insertAdjacentHTML('beforeend', '<p>No se registraron <b>' + g.n + '</b> piezas de ' + esc(g.p.nombre) + '.</p>' +
        '<button type="button" class="btn btn-primario" id="cap-reintentar">Reintentar</button>');
      $('cap-reintentar').onclick = function () { enviar(datos).then(enfocar); };
    });
  }

  // Si se cierra la página con piezas juntándose, se mandan de todos modos.
  window.addEventListener('pagehide', function () {
    if (!grupo || !navigator.sendBeacon) return;
    var fd = new FormData();
    var d = { csrf: window.CSRF, pantalla: pantalla, producto_id: grupo.p.id, cantidad: grupo.n, referencia: ref ? ref.value.trim() : '', id_cliente: grupo.id };
    datosEntrada(d);
    Object.keys(d).forEach(function (k) { fd.append(k, d[k]); });
    navigator.sendBeacon('?p=api_registrar', fd);
    grupo = null;
  });

  /* ---------- Tabla ---------- */
  function refrescarTabla() {
    var url = location.search + (location.search ? '&' : '?') + 'parcial=1';
    fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : null; })
      .then(function (html) { if (html) $('tabla-movs').innerHTML = html; }).catch(function () {});
  }

  // "Recuperar" un dañado: entrada de las piezas reparadas o cambiadas.
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-recuperar]');
    if (!b) return;
    var max = parseInt(b.dataset.max, 10) || 1;
    var txt = prompt('¿Cuántas piezas se recuperaron (reparadas o cambiadas)? Máximo ' + max + '.', String(max));
    if (txt === null) return;
    var n = parseInt(txt, 10);
    if (!(n >= 1 && n <= max)) { alert('Escribe un número del 1 al ' + max + '.'); return; }
    b.disabled = true;
    api('api_recuperar', { id: b.dataset.recuperar, cantidad: n, id_cliente: uuid() }).then(function (j) {
      beep(true);
      var m = j.movimientos[0];
      mostrar('res-ok', '<div class="res-titulo">✓ Recuperado</div><div class="res-producto"><strong>' + esc(m.producto ? m.producto.nombre : '') + '</strong>' +
        '<div class="res-stock">Entrada ' + signo(m.cantidad) + ' · quedaron <b>' + m.stock_despues + '</b></div></div>');
      refrescarTabla();
    }).catch(function (e) { error(e); b.disabled = false; });
  });

  /* ---------- Inicio ---------- */
  var json = $('cap-elegido');
  if (json) {
    elegir(JSON.parse(json.textContent), false);
    // Que recargar la página no vuelva a elegir el producto.
    if (history.replaceState) history.replaceState(null, '', location.href.replace(/([?&])producto=\d+&?/, '$1').replace(/[?&]$/, ''));
  } else {
    enfocar();
  }
})();
