/* Gráficas del panel (app/views/inicio.php), en SVG con JS puro.
   - Movimiento del periodo: dos líneas (vendidas y entraron), un solo eje, con cruz y detalle al pasar
     el cursor o tocar.
   - Ventas por canal: dona con detalle al pasar el cursor; la leyenda con nombres y números va al lado.
   Colores: paleta categórica validada (orden fijo), definida en app.css (.serie-N / --serie-N). */
(function () {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg';
  function el(tag, attrs, padre) {
    var n = document.createElementNS(NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (padre) padre.appendChild(n);
    return n;
  }
  function datos(caja) {
    var s = caja.querySelector('script[type="application/json"]');
    return s ? JSON.parse(s.textContent) : [];
  }
  function tooltip(caja) {
    var t = document.createElement('div');
    t.className = 'grafica-tooltip';
    t.hidden = true;
    caja.appendChild(t);
    return t;
  }
  // Escala "bonita" para el eje: 0 hasta un múltiplo redondo.
  function maximoBonito(v) {
    if (v <= 4) return 4;
    var p = Math.pow(10, Math.floor(Math.log10(v)));
    var m = [1, 2, 2.5, 5, 10].find(function (x) { return x * p >= v; });
    return m * p;
  }

  /* ---------- Líneas ---------- */
  var caja = document.getElementById('grafica-movimiento');
  if (caja) {
    var serie = datos(caja);
    var W = 720, H = 240, M = { t: 12, r: 12, b: 28, l: 40 };
    var svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'grafica-svg' }, caja);
    var max = maximoBonito(Math.max.apply(null, serie.map(function (p) { return Math.max(p.vendidas, p.entraron); }).concat([1])));
    var n = serie.length;
    var x = function (i) { return M.l + (n <= 1 ? 0 : i * (W - M.l - M.r) / (n - 1)); };
    var y = function (v) { return H - M.b - v * (H - M.t - M.b) / max; };

    // Rejilla y eje (recesivos)
    for (var k = 0; k <= 4; k++) {
      var v = max * k / 4, yy = y(v);
      el('line', { x1: M.l, x2: W - M.r, y1: yy, y2: yy, class: 'rejilla' }, svg);
      var tx = el('text', { x: M.l - 6, y: yy + 4, class: 'eje', 'text-anchor': 'end' }, svg);
      tx.textContent = Math.round(v);
    }
    var cada = Math.max(1, Math.ceil(n / 8));
    serie.forEach(function (p, i) {
      if (i % cada !== 0 && i !== n - 1) return;
      var t = el('text', { x: x(i), y: H - 8, class: 'eje', 'text-anchor': i === 0 ? 'start' : (i === n - 1 ? 'end' : 'middle') }, svg);
      t.textContent = p.etiqueta;
    });

    ['vendidas', 'entraron'].forEach(function (clave, s) {
      var d = serie.map(function (p, i) { return (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(p[clave]).toFixed(1); }).join(' ');
      el('path', { d: d, class: 'linea serie-' + (s + 1), fill: 'none' }, svg);
    });

    // Cruz y detalle
    var cruz = el('line', { y1: M.t, y2: H - M.b, class: 'cruz', visibility: 'hidden' }, svg);
    var puntos = [1, 2].map(function (s) { return el('circle', { r: 4, class: 'punto serie-' + s, visibility: 'hidden' }, svg); });
    var tip = tooltip(caja);
    function mostrar(ev) {
      var r = svg.getBoundingClientRect();
      var cx = (ev.clientX - r.left) * W / r.width;
      var i = Math.max(0, Math.min(n - 1, Math.round((cx - M.l) / ((W - M.l - M.r) / Math.max(1, n - 1)))));
      var p = serie[i];
      cruz.setAttribute('x1', x(i)); cruz.setAttribute('x2', x(i)); cruz.setAttribute('visibility', 'visible');
      [p.vendidas, p.entraron].forEach(function (val, s) {
        puntos[s].setAttribute('cx', x(i)); puntos[s].setAttribute('cy', y(val)); puntos[s].setAttribute('visibility', 'visible');
      });
      tip.innerHTML = '<strong>' + App.esc(p.etiqueta) + '</strong><br><i class="muestra serie-1"></i> Vendidas: ' + p.vendidas +
        '<br><i class="muestra serie-2"></i> Entraron: ' + p.entraron;
      tip.hidden = false;
      var px = x(i) * r.width / W;
      tip.style.left = Math.min(Math.max(0, px - tip.offsetWidth / 2), r.width - tip.offsetWidth) + 'px';
    }
    function ocultar() {
      tip.hidden = true;
      cruz.setAttribute('visibility', 'hidden');
      puntos.forEach(function (c) { c.setAttribute('visibility', 'hidden'); });
    }
    svg.addEventListener('pointermove', mostrar);
    svg.addEventListener('pointerdown', mostrar);
    svg.addEventListener('pointerleave', ocultar);
    if (!serie.some(function (p) { return p.vendidas || p.entraron; })) {
      var vacio = document.createElement('p');
      vacio.className = 'sutil grafica-vacia';
      vacio.textContent = 'Sin ventas ni entradas en este periodo.';
      caja.appendChild(vacio);
    }
  }

  /* ---------- Dona ---------- */
  var dona = document.getElementById('grafica-canales');
  if (dona) {
    var canales = datos(dona);
    // Más de 8 canales: del 9.º en adelante se juntan en "Otros" (nunca se inventa otro color).
    if (canales.length > 8) {
      var otros = canales.slice(8).reduce(function (a, c) { a.piezas += c.piezas; a.ventas += c.ventas; return a; }, { nombre: 'Otros', piezas: 0, ventas: 0 });
      canales = canales.slice(0, 8).concat([otros]);
    }
    var total = canales.reduce(function (a, c) { return a + c.piezas; }, 0);
    var S = 160, R = 70, r0 = 44;
    var svg2 = el('svg', { viewBox: '0 0 ' + S + ' ' + S, class: 'dona-svg' }, dona);
    var tip2 = tooltip(dona);
    var ang = -Math.PI / 2;
    canales.forEach(function (c, i) {
      if (!c.piezas) return;
      var a = c.piezas / total * Math.PI * 2;
      var a2 = ang + a;
      var path;
      if (a >= Math.PI * 2 - 1e-6) {
        path = el('circle', { cx: S / 2, cy: S / 2, r: (R + r0) / 2, fill: 'none', 'stroke-width': R - r0, class: 'dona-anillo serie-' + (i + 1) }, svg2);
      } else {
        var p = function (rad, t) { return [S / 2 + rad * Math.cos(t), S / 2 + rad * Math.sin(t)]; };
        var g = a > Math.PI ? 1 : 0;
        var e1 = p(R, ang), e2 = p(R, a2), i1 = p(r0, a2), i2 = p(r0, ang);
        path = el('path', { d: 'M' + e1 + ' A' + R + ' ' + R + ' 0 ' + g + ' 1 ' + e2 + ' L' + i1 + ' A' + r0 + ' ' + r0 + ' 0 ' + g + ' 0 ' + i2 + ' Z',
          class: 'dona-seg serie-' + (i + 1) }, svg2);
      }
      path.addEventListener('pointerenter', function () {
        tip2.innerHTML = '<strong>' + App.esc(c.nombre) + '</strong><br>' + c.piezas + ' pz · ' + c.ventas + (c.ventas === 1 ? ' venta' : ' ventas') +
          ' · ' + Math.round(c.piezas * 100 / total) + '%';
        tip2.hidden = false;
      });
      path.addEventListener('pointerleave', function () { tip2.hidden = true; });
      ang = a2;
    });
    var centro = el('text', { x: S / 2, y: S / 2 + 2, 'text-anchor': 'middle', class: 'dona-total' }, svg2);
    centro.textContent = total;
    var sub = el('text', { x: S / 2, y: S / 2 + 18, 'text-anchor': 'middle', class: 'eje' }, svg2);
    sub.textContent = 'piezas';
  }
})();
