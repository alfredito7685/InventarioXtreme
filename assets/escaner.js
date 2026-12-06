/* Escaner: módulo reutilizable para cualquier pantalla.
   - Lector USB/Bluetooth en modo teclado (escribe el código + Enter).
   - Cámara: lector nativo del navegador (BarcodeDetector) o ZXing, que se carga solo cuando hace falta.
   Uso:
     var e = Escaner.montar(input, {
       onCodigo: function (codigo) { ... },       // obligatorio
       boton: elementoBotonCamara,                // opcional
       aceptaLectura: function () { return true; }, // opcional: false = ignora lecturas de cámara
       puedeEnfocar: function () { return true; },  // opcional: false = no regresa el foco
       mantenerFoco: true                          // opcional: un clic en zona vacía regresa el foco al campo
     });
     e.enfocar(); e.abrirCamara(); e.cerrarCamara();
   Los buscadores con [data-escaner-camara] se montan solos (ver _buscador_escaneo.php). */
(function () {
  'use strict';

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

  /* ---------- ZXing bajo demanda ---------- */
  var zxingCargando = null;
  function cargarZXing() {
    if (window.ZXing) return Promise.resolve();
    if (!zxingCargando) {
      zxingCargando = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = 'assets/vendor/zxing.min.js';
        s.onload = function () { resolve(); };
        s.onerror = function () { zxingCargando = null; reject(new Error('No se pudo cargar el lector de cámara.')); };
        document.head.appendChild(s);
      });
    }
    return zxingCargando;
  }

  /* ---------- Cámara (una sola para toda la página) ---------- */
  var cam = { el: null, video: null, stream: null, lectorZX: null, corriendo: false, alLeer: null, alCerrar: null, ultimo: { c: '', t: 0 } };
  var FORMATOS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code'];

  function crearVentana() {
    if (cam.el) return;
    var d = document.createElement('div');
    d.className = 'camara';
    d.hidden = true;
    d.innerHTML = '<video playsinline muted></video><div class="camara-guia"></div><button type="button" class="btn">Cerrar cámara</button>';
    document.body.appendChild(d);
    cam.el = d;
    cam.video = d.querySelector('video');
    d.querySelector('button').addEventListener('click', cerrarCamara);
  }

  function leido(codigo) {
    var ahora = Date.now();
    if (codigo === cam.ultimo.c && ahora - cam.ultimo.t < 2500) return; // evita leer dos veces el mismo
    cam.ultimo = { c: codigo, t: ahora };
    if (cam.alLeer) cam.alLeer(codigo);
  }

  function errorCamara(e) {
    alert('No se pudo abrir la cámara: ' + (e && e.message ? e.message : e) + '\nRevisa el permiso de cámara del navegador.');
    cerrarCamara();
  }

  function abrirCamara(alLeer, alCerrar) {
    crearVentana();
    if (cam.corriendo) cerrarCamara();
    cam.alLeer = alLeer;
    cam.alCerrar = alCerrar || null;
    cam.ultimo = { c: '', t: 0 };
    cam.el.hidden = false;
    var video = cam.video;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      alert('Este navegador no permite usar la cámara. La app debe abrirse con https.');
      cerrarCamara();
      return;
    }
    var detector = null;
    if ('BarcodeDetector' in window) {
      try { detector = new window.BarcodeDetector({ formats: FORMATOS }); } catch (e) { detector = null; }
    }
    if (detector) {
      navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } }, audio: false })
        .then(function (s) {
          cam.stream = s; video.srcObject = s; return video.play();
        }).then(function () {
          cam.corriendo = true;
          (function ciclo() {
            if (!cam.corriendo) return;
            detector.detect(video).then(function (r) {
              if (r && r.length && cam.corriendo) leido(r[0].rawValue);
            }).catch(function () {}).then(function () { if (cam.corriendo) setTimeout(ciclo, 180); });
          })();
        }).catch(errorCamara);
      return;
    }
    cargarZXing().then(function () {
      if (cam.el.hidden) return; // la cerraron mientras cargaba
      var hints = new Map();
      var F = ZXing.BarcodeFormat;
      hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE]);
      hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
      cam.lectorZX = new ZXing.BrowserMultiFormatReader(hints, 300);
      cam.corriendo = true;
      return cam.lectorZX.decodeFromConstraints({ video: { facingMode: { ideal: 'environment' } }, audio: false }, video, function (r) {
        if (r && cam.corriendo) leido(r.getText());
      });
    }).catch(errorCamara);
  }

  function cerrarCamara() {
    cam.corriendo = false;
    if (cam.lectorZX) { try { cam.lectorZX.reset(); } catch (e) {} cam.lectorZX = null; }
    if (cam.stream) { cam.stream.getTracks().forEach(function (t) { t.stop(); }); cam.stream = null; }
    if (cam.el) cam.el.hidden = true;
    var cb = cam.alCerrar;
    cam.alLeer = null;
    cam.alCerrar = null;
    if (cb) cb();
  }

  function camaraAbierta() { return !!(cam.el && !cam.el.hidden); }

  /* ---------- Montar sobre un campo ---------- */
  function montar(input, op) {
    op = op || {};
    var acepta = op.aceptaLectura || function () { return true; };
    var puedeEnfocar = op.puedeEnfocar || function () { return true; };
    function enfocar() { if (puedeEnfocar()) { input.focus(); input.select(); } }
    function entregar(codigo) {
      codigo = (codigo || '').trim();
      if (codigo) op.onCodigo(codigo);
    }
    // Lector HID y teclado: el lector escribe el código y manda Enter.
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); entregar(input.value); }
    });
    function abrir() {
      abrirCamara(function (c) { if (acepta()) entregar(c); }, enfocar);
    }
    if (op.boton) op.boton.addEventListener('click', abrir);
    if (op.mantenerFoco) {
      document.addEventListener('click', function (ev) {
        if (!puedeEnfocar() || camaraAbierta()) return;
        if (ev.target.closest('input, select, textarea, button, a, label, video, summary, details')) return;
        enfocar();
      });
    }
    return { enfocar: enfocar, abrirCamara: abrir, cerrarCamara: cerrarCamara };
  }

  /* ---------- Buscadores con escaneo (_buscador_escaneo.php) ---------- */
  // Al leer con la cámara: pone el código en el campo y dispara 'escaneo'.
  // Si la pantalla no cancela el evento (preventDefault), se envía el formulario.
  function montarBuscadores() {
    document.querySelectorAll('[data-escaner-camara]').forEach(function (b) {
      var input = document.getElementById(b.getAttribute('data-escaner-camara'));
      if (!input || input.dataset.escanerMontado) return;
      input.dataset.escanerMontado = '1';
      b.addEventListener('click', function () {
        abrirCamara(function (codigo) {
          cerrarCamara();
          input.value = codigo;
          var ev = new CustomEvent('escaneo', { detail: { codigo: codigo }, cancelable: true });
          if (input.dispatchEvent(ev) && input.form) {
            if (input.form.requestSubmit) input.form.requestSubmit(); else input.form.submit();
          }
        });
      });
      // Con lector HID el Enter envía el formulario normalmente; la pantalla puede interceptarlo con 'escaneo'.
      input.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter') return;
        var e2 = new CustomEvent('escaneo', { detail: { codigo: input.value.trim() }, cancelable: true });
        if (!input.dispatchEvent(e2)) ev.preventDefault();
      });
    });
  }

  window.Escaner = {
    beep: beep,
    montar: montar,
    abrirCamara: abrirCamara,
    cerrarCamara: cerrarCamara,
    montarBuscadores: montarBuscadores
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', montarBuscadores);
  else montarBuscadores();
})();
