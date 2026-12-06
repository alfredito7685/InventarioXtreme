/* Registrar / editar venta (app/views/venta_form.php).
   - Canal: muestra y vuelve obligatorios cuenta ML, número de venta o teléfono según el canal.
   - Productos: buscador con escaneo; escanear otra vez el mismo producto suma 1.
     Avisa (sin bloquear) si la cantidad rebasa el disponible.
   - El botón se habilita solo cuando todo es válido y dice por qué no. */
(function () {
  'use strict';
  var form = document.getElementById('form-venta');
  if (!form) return;
  var $ = function (id) { return document.getElementById(id); };
  var esc = App.esc, api = App.api, beep = Escaner.beep;
  var buscar = $('venta-buscar'), resultados = $('venta-resultados'), tbody = document.querySelector('#venta-partidas tbody');
  var razon = $('venta-razon'), boton = $('venta-registrar');
  var lineas = {}; // producto_id → { p, tr, input }

  // id_cliente: el mismo envío dos veces regresa la misma venta.
  var idc = $('venta-id-cliente');
  if (idc && !idc.value) idc.value = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : '';

  /* ---------- Canal ---------- */
  function canalElegido() { return form.querySelector('input[name="canal_id"]:checked'); }
  function aplicarCanal() {
    var c = canalElegido();
    var pide = { 'cuenta-ml': c && c.dataset.pideCuentaMl === '1', numero: c && c.dataset.pideNumero === '1', telefono: c && c.dataset.pideTelefono === '1' };
    Object.keys(pide).forEach(function (k) {
      var l = form.querySelector('[data-segun="' + k + '"]');
      l.hidden = !pide[k];
      var campo = l.querySelector('input, select');
      campo.required = pide[k];
    });
    form.querySelectorAll('.canal-opcion').forEach(function (l) { l.classList.toggle('activo', l.querySelector('input').checked); });
    validar();
  }
  form.querySelectorAll('input[name="canal_id"]').forEach(function (r) { r.addEventListener('change', aplicarCanal); });

  /* ---------- Productos ---------- */
  function ficha(p) {
    return '<strong>' + esc(p.nombre) + '</strong>' + (p.descripcion ? '<div class="mov-sub">' + esc(p.descripcion) + '</div>' : '') +
      '<div class="sutil">' + esc(p.sku ? 'SKU ' + p.sku : 'Sin SKU') + (p.es_kit ? ' · Kit' : '') + '</div>';
  }

  function agregar(p, cantidad) {
    var l = lineas[p.id];
    if (l) {
      l.input.value = (parseInt(l.input.value, 10) || 0) + (cantidad || 1);
      revisarLinea(l);
      l.tr.classList.add('resaltar');
      setTimeout(function () { l.tr.classList.remove('resaltar'); }, 600);
      validar();
      return;
    }
    var tr = document.createElement('tr');
    tr.innerHTML = '<td class="celda-principal">' + ficha(p) + '<div class="aviso-linea rojo" hidden></div></td>' +
      '<td data-etiqueta="Disponible" class="num">' + p.disponible + '</td>' +
      '<td data-etiqueta="Cantidad" class="num"><input type="number" min="1" max="10000" step="1" inputmode="numeric" class="campo-cantidad" required></td>' +
      '<td class="der celda-accion"><button type="button" class="link-rojo">Quitar</button></td>';
    var input = tr.querySelector('input');
    input.name = 'partidas[' + p.id + ']';
    input.value = cantidad || 1;
    l = { p: p, tr: tr, input: input };
    lineas[p.id] = l;
    input.addEventListener('input', function () { revisarLinea(l); validar(); });
    tr.querySelector('button').addEventListener('click', function () {
      tr.remove();
      delete lineas[p.id];
      validar();
      buscar.focus();
    });
    tbody.appendChild(tr);
    revisarLinea(l);
    validar();
  }

  // No se bloquea: puede haber piezas que el sistema no conoce. Se resalta.
  function revisarLinea(l) {
    var n = parseInt(l.input.value, 10) || 0;
    var aviso = l.tr.querySelector('.aviso-linea');
    var rebasa = n > l.p.disponible;
    l.tr.classList.toggle('fila-aviso', rebasa);
    aviso.hidden = !rebasa;
    if (rebasa) aviso.textContent = 'Pide ' + n + ' y hay ' + Math.max(0, l.p.disponible) + ' disponibles.';
  }

  function elegirEnVentana(lista) {
    return new Promise(function (resolve) {
      var cont = $('elegir-lista');
      cont.innerHTML = '';
      lista.forEach(function (p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'opcion';
        b.innerHTML = ficha(p) + '<span class="sutil">Disponible: ' + p.disponible + '</span>';
        b.onclick = function () { $('elegir').hidden = true; resolve(p); };
        cont.appendChild(b);
      });
      $('elegir-cancelar').onclick = function () { $('elegir').hidden = true; resolve(null); };
      $('elegir').hidden = false;
    });
  }

  buscar.addEventListener('escaneo', function (ev) {
    ev.preventDefault(); // que el Enter no envíe la venta
    var texto = (ev.detail.codigo || '').trim();
    if (!texto) return;
    buscar.value = '';
    resultados.hidden = true;
    api('api_buscar&texto=1&codigo=' + encodeURIComponent(texto)).then(function (j) {
      var lista = j.productos;
      if (!lista.length) {
        beep(false);
        resultados.innerHTML = '<div class="aviso aviso-error sin-margen">No se encontró "' + esc(texto) + '".</div>';
        resultados.hidden = false;
        return;
      }
      if (lista.length === 1) { beep(true); agregar(lista[0], 1); return; }
      return elegirEnVentana(lista).then(function (p) { if (p) { beep(true); agregar(p, 1); } });
    }).catch(function (e) {
      beep(false);
      resultados.innerHTML = '<div class="aviso aviso-error sin-margen">' + esc(e.message) + '</div>';
      resultados.hidden = false;
    }).then(function () { buscar.focus(); });
  });

  /* ---------- Validación ---------- */
  function validar() {
    var motivo = '';
    var c = canalElegido();
    if (!form.vendedor_id.value) motivo = 'Elige quién hizo la venta.';
    else if (!c) motivo = 'Elige el canal de la venta.';
    else if (c.dataset.pideCuentaMl === '1' && !form.cuenta_ml_id.value) motivo = 'Elige la cuenta de Mercado Libre.';
    else if (c.dataset.pideNumero === '1' && !form.numero_venta.value.trim()) motivo = 'Escribe el número de venta.';
    else if (c.dataset.pideTelefono === '1' && form.telefono.value.replace(/\D/g, '').replace(/^52(\d{10})$/, '$1').length !== 10) motivo = 'El teléfono debe tener 10 dígitos.';
    else if (!Object.keys(lineas).length) motivo = 'Agrega al menos un producto a la venta.';
    else if (Object.keys(lineas).some(function (k) { return !(parseInt(lineas[k].input.value, 10) >= 1); })) motivo = 'Cada producto necesita una cantidad de 1 o más.';
    $('venta-vacia').hidden = Object.keys(lineas).length > 0;
    razon.hidden = !motivo;
    razon.textContent = motivo;
    boton.disabled = !!motivo;
    return !motivo;
  }
  form.addEventListener('input', validar);
  form.addEventListener('change', validar);
  form.addEventListener('submit', function (ev) {
    if (!validar()) { ev.preventDefault(); return; }
    boton.disabled = true; // evita el doble envío (además del id_cliente)
  });

  /* ---------- Inicio ---------- */
  JSON.parse($('venta-productos-iniciales').textContent || '[]').forEach(function (p) { agregar(p, p.cantidad); });
  aplicarCanal();
})();
