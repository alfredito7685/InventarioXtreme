/* Formulario de producto (alta y edición):
   - "Agregar nueva…" en línea, marca, color y tipo (una marca nueva queda dentro de la línea elegida)
   - Línea filtra el select de Marca (con "Sin línea", solo las marcas sin línea)
   - Piso filtra el select de Anaquel o sección
   - "Otros códigos" como chips (Enter para agregar)
   - Escaneo con lector o cámara en los campos de código
   - Aviso en vivo si un código o SKU ya lo tiene otro producto */
(function () {
  'use strict';
  var esc = App.esc;

  /* ---------- Agregar nueva… ---------- */
  document.querySelectorAll('select[data-catalogo]').forEach(function (sel) {
    var anterior = sel.value;
    sel.addEventListener('focus', function () { anterior = sel.value; });
    sel.addEventListener('change', function () {
      if (sel.value !== '__nueva') { anterior = sel.value; return; }
      var etiqueta = sel.closest('label') ? sel.closest('label').firstChild.textContent.trim() : 'valor';
      var valor = window.prompt('Nuevo valor para ' + etiqueta.toLowerCase() + ':');
      if (!valor || !valor.trim()) { sel.value = anterior; return; }
      sel.disabled = true;
      var datos = { grupo: sel.dataset.catalogo, valor: valor.trim() };
      var selLinea = sel.form && sel.form.querySelector('select[data-catalogo="linea"]');
      if (sel.dataset.catalogo === 'marca' && selLinea && /^\d+$/.test(selLinea.value)) datos.padre = selLinea.value;
      App.api('api_catalogo', datos).then(function (j) {
        var op = sel.querySelector('option[value="' + j.id + '"]');
        if (!op) {
          op = document.createElement('option');
          op.value = j.id;
          op.textContent = j.valor;
          if (sel.dataset.catalogo === 'marca') op.dataset.linea = String(j.padre_id || 0);
          sel.insertBefore(op, sel.querySelector('option[value="__nueva"]'));
        }
        sel.value = String(j.id);
        anterior = sel.value;
        sel.dispatchEvent(new Event('change'));
      }).catch(function (e) {
        alert(e.message);
        sel.value = anterior;
      }).then(function () { sel.disabled = false; });
    });
  });

  /* ---------- Línea → Marca ---------- */
  document.querySelectorAll('select[data-catalogo="linea"]').forEach(function (lin) {
    var marca = lin.form && lin.form.querySelector('select[data-catalogo="marca"]');
    if (!marca) return;
    function filtrar() {
      var l = /^\d+$/.test(lin.value) ? lin.value : '0';
      Array.prototype.forEach.call(marca.options, function (op) {
        if (!op.value || op.value === '__nueva') return;
        var ver = op.dataset.linea === l;
        op.hidden = !ver; op.disabled = !ver && !op.selected;
      });
      var actual = marca.options[marca.selectedIndex];
      if (actual && actual.value && actual.dataset.linea !== l) marca.value = '';
    }
    // Al abrir: si la marca tiene línea, se elige la línea.
    var elegida = marca.options[marca.selectedIndex];
    if (elegida && elegida.value && elegida.dataset.linea && elegida.dataset.linea !== '0' && !lin.value) lin.value = elegida.dataset.linea;
    lin.addEventListener('change', function () { if (lin.value !== '__nueva') filtrar(); });
    marca.addEventListener('change', function () {
      var op = marca.options[marca.selectedIndex];
      if (op && op.value && op.value !== '__nueva' && op.dataset.linea && op.dataset.linea !== '0' && lin.value !== op.dataset.linea) { lin.value = op.dataset.linea; filtrar(); }
    });
    filtrar();
  });

  /* ---------- Piso → Anaquel o sección ---------- */
  document.querySelectorAll('[data-ubicacion]').forEach(function (caja) {
    var piso = caja.querySelector('select[data-piso]');
    var ubic = caja.querySelector('select[name="ubicacion_id"]');
    if (!piso || !ubic) return;
    function filtrar() {
      var p = piso.value;
      Array.prototype.forEach.call(ubic.options, function (op) {
        if (!op.value) return;
        var mostrar = !p || op.dataset.piso === p;
        op.hidden = !mostrar;
        op.disabled = !mostrar;
      });
      var actual = ubic.options[ubic.selectedIndex];
      if (actual && actual.disabled) ubic.value = '';
    }
    piso.addEventListener('change', function () {
      filtrar();
      // Si el piso solo tiene una sección, se elige sola.
      var visibles = Array.prototype.filter.call(ubic.options, function (op) { return op.value && !op.disabled; });
      if (piso.value && visibles.length === 1) ubic.value = visibles[0].value;
    });
    ubic.addEventListener('change', function () {
      var op = ubic.options[ubic.selectedIndex];
      if (op && op.value && op.dataset.piso && piso.value !== op.dataset.piso) { piso.value = op.dataset.piso; filtrar(); }
    });
    filtrar();
  });

  /* ---------- Aviso en vivo: ¿el código ya lo tiene otro producto? ---------- */
  var form = document.getElementById('form-producto') || document.getElementById('form-codigo');
  var ignorar = form ? form.dataset.ignorar || '0' : '0';
  var lblCompartir = document.getElementById('lbl-compartir');
  var conflictos = {};
  function actualizarCompartir() {
    if (!lblCompartir) return;
    var hay = Object.keys(conflictos).some(function (k) { return conflictos[k]; });
    if (hay) lblCompartir.hidden = false;
  }
  function revisar(input, valor) {
    var aviso = document.querySelector('[data-aviso-de="' + input.id + '"]');
    valor = (valor == null ? input.value : valor).trim();
    if (!aviso) return;
    if (!valor) { aviso.hidden = true; conflictos[input.id] = false; return; }
    App.api('api_codigo_libre&codigo=' + encodeURIComponent(valor) + '&ignorar=' + encodeURIComponent(ignorar)).then(function (j) {
      if (j.libre) { aviso.hidden = true; conflictos[input.id] = false; return; }
      var quienes = j.duenos.map(function (d) {
        return '<a href="?p=producto&amp;id=' + d.id + '" target="_blank">' + esc(d.nombre) + '</a>' + (d.como === 'sku' ? ' (como SKU)' : '');
      }).join(', ');
      aviso.innerHTML = '⚠ El código <span class="mono">' + esc(valor) + '</span> ya lo tiene ' + quienes + '.';
      aviso.hidden = false;
      conflictos[input.id] = true;
      actualizarCompartir();
    }).catch(function () {});
  }
  document.querySelectorAll('[data-revisar-codigo]').forEach(function (inp) {
    inp.addEventListener('change', function () { revisar(inp); });
    if (inp.value.trim()) revisar(inp);
  });

  /* ---------- Código de barras: lector + cámara ---------- */
  function siguienteCampo(inp) {
    var campos = Array.prototype.filter.call(inp.form.elements, function (el) {
      return !el.disabled && el.type !== 'hidden' && (el.tagName === 'INPUT' || el.tagName === 'SELECT');
    });
    var i = campos.indexOf(inp);
    if (i >= 0 && campos[i + 1]) campos[i + 1].focus();
  }
  var upc = document.getElementById('upc');
  if (upc) {
    // Con el lector (código + Enter) no se envía el formulario: se revisa el código y se pasa al siguiente campo.
    Escaner.montar(upc, {
      onCodigo: function (c) { upc.value = c; revisar(upc, c); siguienteCampo(upc); },
      boton: document.getElementById('upc-camara')
    });
    upc.addEventListener('input', function () { if (lblInterno) lblInterno.hidden = !!upc.value.trim(); });
  }

  /* ---------- Otros códigos como chips ---------- */
  var otro = document.getElementById('otro-codigo');
  var chips = document.getElementById('chips-otros');
  var lblInterno = document.getElementById('lbl-interno');
  function codigosActuales() {
    return Array.prototype.map.call(chips.querySelectorAll('input[name="otros[]"]'), function (i) { return i.value; });
  }
  function agregarChip(c) {
    c = (c || '').trim();
    if (!c) return;
    if (codigosActuales().indexOf(c) >= 0 || (upc && upc.value.trim() === c)) { Escaner.beep(false); return; }
    var s = document.createElement('span');
    s.className = 'chip chip-codigo';
    s.innerHTML = '<span class="mono"></span><input type="hidden" name="otros[]"><button type="button" class="chip-quitar">×</button>';
    s.querySelector('.mono').textContent = c;
    s.querySelector('input').value = c;
    s.querySelector('button').setAttribute('aria-label', 'Quitar ' + c);
    chips.appendChild(s);
    Escaner.beep(true);
    revisar(otro, c);
    if (lblInterno) lblInterno.hidden = true;
  }
  if (otro && chips) {
    Escaner.montar(otro, {
      onCodigo: function (c) { agregarChip(c); otro.value = ''; otro.focus(); },
      boton: document.getElementById('otro-camara')
    });
    chips.addEventListener('click', function (ev) {
      var b = ev.target.closest('.chip-quitar');
      if (b) b.closest('.chip-codigo').remove();
    });
  }

  /* ---------- Agregar código en la ficha del producto ---------- */
  var nuevo = document.getElementById('nuevo-codigo');
  if (nuevo) {
    Escaner.montar(nuevo, {
      // Con el lector se agrega directo; si otro producto ya lo tiene, el servidor lo rechaza y lo explica.
      onCodigo: function (c) {
        nuevo.value = c;
        if (nuevo.form.requestSubmit) nuevo.form.requestSubmit(); else nuevo.form.submit();
      },
      boton: document.getElementById('nuevo-codigo-camara')
    });
  }

  /* ---------- Generar código interno: solo tiene sentido si no hay ningún código ---------- */
  var sku = document.getElementById('sku');
  function revisarInterno() {
    if (!lblInterno) return;
    var hay = (upc && upc.value.trim()) || (sku && sku.value.trim()) || (chips && codigosActuales().length);
    lblInterno.hidden = !!hay;
  }
  if (sku) sku.addEventListener('input', revisarInterno);
  revisarInterno();
})();
