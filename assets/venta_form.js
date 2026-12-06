/* Registrar / editar venta (app/views/venta_form.php).
   - Canal: muestra y vuelve obligatorios cuenta ML, número de venta o teléfono según el canal.
   - Productos: buscador con escaneo; escanear otra vez el mismo producto suma 1.
     Avisa (sin bloquear) si la cantidad rebasa el disponible.
   - El botón se habilita solo cuando todo es válido y dice por qué no.
   - Nota de venta (data-nota="1"): cliente (o uno nuevo), precio por producto (propone el del producto)
     y totales en vivo con las mismas cuentas que app/notas.php. */
(function () {
  'use strict';
  var form = document.getElementById('form-venta');
  if (!form) return;
  var $ = function (id) { return document.getElementById(id); };
  var esc = App.esc, api = App.api, beep = Escaner.beep;
  var buscar = $('venta-buscar'), resultados = $('venta-resultados'), tbody = document.querySelector('#venta-partidas tbody');
  var razon = $('venta-razon'), boton = $('venta-registrar');
  var lineas = {}; // producto_id → { p, tr, input, precio }
  var esNota = form.dataset.nota === '1';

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
      (esNota ? '<td data-etiqueta="Precio unitario" class="num"><input inputmode="decimal" maxlength="12" class="campo-dinero campo-precio" placeholder="0.00" required></td>' +
                '<td data-etiqueta="Importe" class="num importe">$0.00</td>' : '') +
      '<td class="der celda-accion"><button type="button" class="link-rojo">Quitar</button></td>';
    var input = tr.querySelector('.campo-cantidad');
    input.name = 'partidas[' + p.id + ']';
    input.value = cantidad || 1;
    l = { p: p, tr: tr, input: input, precio: tr.querySelector('.campo-precio') };
    if (l.precio) {
      l.precio.name = 'precios[' + p.id + ']';
      l.precio.value = p.precio !== null && p.precio !== undefined ? Number(p.precio).toFixed(2) : '';
      l.precio.addEventListener('input', function () { totales(); validar(); });
    }
    lineas[p.id] = l;
    input.addEventListener('input', function () { revisarLinea(l); totales(); validar(); });
    tr.querySelector('button').addEventListener('click', function () {
      tr.remove();
      delete lineas[p.id];
      totales();
      validar();
      buscar.focus();
    });
    tbody.appendChild(tr);
    revisarLinea(l);
    totales();
    validar();
  }

  /* ---------- Nota de venta: cliente y totales ---------- */
  function importe(txt) {
    var t = String(txt || '').replace(/[,$\s]/g, '');
    if (t === '') return 0;
    return /^\d{1,7}(\.\d{1,2})?$/.test(t) ? parseFloat(t) : NaN;
  }
  function dinero(n) { return '$' + (isNaN(n) ? 0 : n).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  var r2 = function (n) { return Math.round(n * 100) / 100; };
  function totales() {
    if (!esNota) return;
    var subtotal = 0;
    Object.keys(lineas).forEach(function (k) {
      var l = lineas[k];
      var imp = (parseInt(l.input.value, 10) || 0) * (importe(l.precio.value) || 0);
      l.tr.querySelector('.importe').textContent = dinero(imp);
      subtotal += imp;
    });
    var desc = importe(form.descuento.value) || 0, envio = importe(form.costo_envio.value) || 0, anticipo = importe(form.anticipo.value) || 0;
    var tasa = parseFloat(form.iva_tasa.value) || 0;
    var iva = r2((subtotal - desc) * tasa / 100), total = r2(subtotal - desc + iva + envio);
    var t = { subtotal: subtotal, descuento: desc, iva: iva, envio: envio, total: total, anticipo: anticipo, saldo: r2(total - anticipo) };
    Object.keys(t).forEach(function (k) { var dd = document.querySelector('#nota-resumen [data-t="' + k + '"]'); if (dd) dd.textContent = (k === 'descuento' || k === 'anticipo' ? '− ' : '') + dinero(t[k]); });
    return t;
  }
  var selCliente = $('nota-cliente');
  function aplicarCliente() {
    if (!selCliente) return;
    var nuevo = selCliente.value === 'nuevo';
    var caja = $('nota-cliente-nuevo');
    caja.hidden = !nuevo;
    caja.querySelector('[name="cliente[nombre]"]').required = nuevo;
    var op = selCliente.options[selCliente.selectedIndex];
    var hay = op && op.dataset.vendido;
    $('nota-direcciones').hidden = !hay;
    if (hay) { $('nota-vendido').textContent = op.dataset.vendido; $('nota-enviar').textContent = op.dataset.enviar; }
    // WhatsApp pide teléfono: si está vacío, se llena con el del cliente.
    if (hay && op.dataset.telefono && form.telefono && !form.telefono.value.trim()) form.telefono.value = op.dataset.telefono;
    validar();
  }
  if (selCliente) selCliente.addEventListener('change', aplicarCliente);
  if (esNota) form.querySelectorAll('[data-total]').forEach(function (c) { c.addEventListener('input', totales); c.addEventListener('change', totales); });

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
  // En la nota, si el teléfono va vacío el servidor usa el del cliente nuevo.
  function telefonoVenta() {
    var t = form.telefono.value.trim();
    if (!t && esNota && selCliente && selCliente.value === 'nuevo') t = form['cliente[telefono]'].value.trim();
    return t;
  }
  function validar() {
    var motivo = '';
    var c = canalElegido();
    var t = esNota ? totales() : null;
    if (esNota && !selCliente.value) motivo = 'Elige el cliente.';
    else if (esNota && selCliente.value === 'nuevo' && !form['cliente[nombre]'].value.trim()) motivo = 'Escribe el nombre del cliente nuevo.';
    else if (!form.vendedor_id.value) motivo = 'Elige quién hizo la venta.';
    else if (esNota && !form.linea_venta_id.value) motivo = 'Elige el teléfono donde se vendió.';
    else if (!c) motivo = 'Elige el canal de la venta.';
    else if (c.dataset.pideCuentaMl === '1' && !form.cuenta_ml_id.value) motivo = 'Elige la cuenta de Mercado Libre.';
    else if (c.dataset.pideNumero === '1' && !form.numero_venta.value.trim()) motivo = 'Escribe el número de venta.';
    else if (c.dataset.pideTelefono === '1' && telefonoVenta().replace(/\D/g, '').replace(/^52(\d{10})$/, '$1').length !== 10) motivo = 'El teléfono debe tener 10 dígitos.';
    else if (!Object.keys(lineas).length) motivo = 'Agrega al menos un producto a la venta.';
    else if (Object.keys(lineas).some(function (k) { return !(parseInt(lineas[k].input.value, 10) >= 1); })) motivo = 'Cada producto necesita una cantidad de 1 o más.';
    else if (esNota && Object.keys(lineas).some(function (k) { var v = lineas[k].precio.value.trim(); return v === '' || isNaN(importe(v)); })) motivo = 'Escribe el precio de cada producto (como 1250.50).';
    else if (esNota && ['costo_envio', 'descuento', 'anticipo'].some(function (n) { return isNaN(importe(form[n].value)); })) motivo = 'Revisa envío, descuento y anticipo: escribe importes como 1250.50.';
    else if (esNota && t.descuento > t.subtotal) motivo = 'El descuento no puede ser mayor que el subtotal.';
    else if (esNota && t.anticipo > t.total + 0.001) motivo = 'El anticipo no puede ser mayor que el total.';
    else if (esNota && form.anticipo.type !== 'hidden' && t.anticipo > 0 && !form.cuenta_pago_id.value) motivo = 'Elige la tarjeta donde se recibió el pago.';
    else if (esNota && form.anticipo.type !== 'hidden' && form.es_apartado.checked && !(t.anticipo > 0)) motivo = 'Un apartado necesita un anticipo: escribe cuánto dejó.';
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
  aplicarCliente();
})();
