/* Gráfica de Reportes (app/views/reportes.php): barras agrupadas "Vendidas" y "Entraron" por día (por hora en Hoy,
   por mes en Año). Un solo eje; barras delgadas con la punta redondeada y 2 px de separación; detalle al pasar el
   cursor o tocar. Colores: serie-1 y serie-2 de la paleta validada (app.css). */
(function () {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  var caja = document.getElementById('grafica-barras');
  if (!caja) return;
  function el(tag, attrs, padre) {
    var n = document.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (padre) padre.appendChild(n);
    return n;
  }
  function maximoBonito(v) {
    if (v <= 4) return 4;
    var p = Math.pow(10, Math.floor(Math.log10(v)));
    var m = [1, 2, 2.5, 5, 10].find(function (x) { return x * p >= v; });
    return m * p;
  }
  // Barra con las esquinas de arriba redondeadas y la base recta sobre el eje.
  function barra(x, y, w, h) {
    var r = Math.min(4, w / 2, h);
    return 'M' + x + ' ' + (y + h) + 'V' + (y + r) + 'Q' + x + ' ' + y + ' ' + (x + r) + ' ' + y +
      'H' + (x + w - r) + 'Q' + (x + w) + ' ' + y + ' ' + (x + w) + ' ' + (y + r) + 'V' + (y + h) + 'Z';
  }

  var s = caja.querySelector('script[type="application/json"]');
  var serie = s ? JSON.parse(s.textContent) : [];
  var n = serie.length;
  var W = 760, H = 250, M = { t: 10, r: 8, b: 26, l: 38 };
  var svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'grafica-svg' }, caja);
  var max = maximoBonito(Math.max.apply(null, serie.map(function (p) { return Math.max(p.vendidas, p.entraron); }).concat([1])));
  var paso = (W - M.l - M.r) / Math.max(1, n);
  var y = function (v) { return H - M.b - v * (H - M.t - M.b) / max; };
  var ancho = Math.max(2, Math.min(14, (paso - 6) / 2));

  for (var k = 0; k <= 4; k++) {
    var v = max * k / 4, yy = y(v);
    el('line', { x1: M.l, x2: W - M.r, y1: yy, y2: yy, class: 'rejilla' }, svg);
    var tx = el('text', { x: M.l - 6, y: yy + 4, class: 'eje', 'text-anchor': 'end' }, svg);
    tx.textContent = Math.round(v);
  }
  var cada = Math.max(1, Math.ceil(n / 10));
  var resaltado = el('rect', { y: M.t, height: H - M.t - M.b, width: paso, class: 'barra-fondo', visibility: 'hidden' }, svg);
  serie.forEach(function (p, i) {
    var cx = M.l + paso * i + paso / 2;
    [['vendidas', 1, -1], ['entraron', 2, 1]].forEach(function (d) {
      var val = p[d[0]];
      if (!val) return;
      var bx = d[2] < 0 ? cx - 1 - ancho : cx + 1; // 2 px entre las dos barras
      el('path', { d: barra(bx, y(val), ancho, H - M.b - y(val)), class: 'barra serie-' + d[1] }, svg);
    });
    if (i % cada === 0 || i === n - 1) {
      var t = el('text', { x: cx, y: H - 8, class: 'eje', 'text-anchor': 'middle' }, svg);
      t.textContent = p.etiqueta;
    }
  });

  var tip = document.createElement('div');
  tip.className = 'grafica-tooltip';
  tip.hidden = true;
  caja.appendChild(tip);
  function mostrar(ev) {
    var r = svg.getBoundingClientRect();
    var px = (ev.clientX - r.left) * W / r.width;
    var i = Math.max(0, Math.min(n - 1, Math.floor((px - M.l) / paso)));
    var p = serie[i];
    if (!p) return;
    resaltado.setAttribute('x', M.l + paso * i);
    resaltado.setAttribute('visibility', 'visible');
    tip.innerHTML = '<strong>' + App.esc(p.etiqueta) + '</strong><br><i class="muestra serie-1"></i> Vendidas: ' + p.vendidas +
      '<br><i class="muestra serie-2"></i> Entraron: ' + p.entraron;
    tip.hidden = false;
    var x = (M.l + paso * i + paso / 2) * r.width / W;
    tip.style.left = Math.min(Math.max(0, x - tip.offsetWidth / 2), r.width - tip.offsetWidth) + 'px';
  }
  svg.addEventListener('pointermove', mostrar);
  svg.addEventListener('pointerdown', mostrar);
  svg.addEventListener('pointerleave', function () { tip.hidden = true; resaltado.setAttribute('visibility', 'hidden'); });
  if (!serie.some(function (p) { return p.vendidas || p.entraron; })) {
    var vacio = document.createElement('p');
    vacio.className = 'sutil grafica-vacia';
    vacio.textContent = 'Sin ventas ni entradas en este periodo.';
    caja.appendChild(vacio);
  }
})();
