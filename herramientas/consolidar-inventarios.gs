/**
 * Consolidar inventarios de Xtremechiwas en una sola hoja para importarlos a la app.
 *
 * Cómo usarlo (una sola vez, o cada vez que quieras volver a juntar todo):
 *  1. Abre la hoja "Indice Inventarios XtremeChiwas".
 *  2. Extensiones → Apps Script. Borra lo que haya, pega este archivo completo y guarda.
 *  3. Elige la función "consolidar" y dale Ejecutar. Acepta los permisos (solo lee tus hojas).
 *  4. Si son muchos archivos, el script se pausa solo y se reanuda en 1 minuto hasta terminar.
 *     Verás el avance en la pestaña REPORTE.
 *  5. Al final tendrás estas pestañas nuevas en el índice:
 *     - CONSOLIDADO: un renglón por SKU (Marca, Modelo, SKU, UPC, Stock, Stock minimo + de dónde salió).
 *     - DUPLICADOS: SKUs que aparecen en más de una hoja. Revísalos antes de importar.
 *     - SIN_CODIGO: renglones con modelo pero sin SKU ni UPC. No se importan hasta darles código.
 *     - REPORTE: qué archivos y pestañas se leyeron, cuáles se saltaron y por qué.
 *  6. Descarga CONSOLIDADO como CSV (Archivo → Descargar → .csv) y súbelo en la app, en Importar.
 *
 * El script NO modifica ninguna de tus hojas de inventario: solo las lee.
 */

// Pestañas que no son inventario (copias, plantillas, configuración). Se saltan y quedan en REPORTE.
var PESTANAS_A_SALTAR = /anterior|copia|template|plantilla|config|barcode|pasar al|^hoja \d+$|^sheet\d*$/i;
var MAX_MINUTOS = 4.5;

var ENCABEZADOS = {
  sku: ['sku', 'clave'],
  upc: ['upc', 'codigo de barras', 'codigo barras', 'cod barras', 'ean', 'barcode'],
  modelo: ['modelo', 'model', 'descripcion', 'producto'],
  marca: ['marca', 'brand'],
  fabricante: ['fabricante'],
  stock: ['cantidad', 'unid', 'unidades', 'existencia', 'existencias', 'stock', 'piezas'],
  minimo: ['minimo exis', 'minimo', 'minimo existencias', 'minimo exitencias', 'stock minimo', 'min']
};

function normalizar(t) {
  return String(t == null ? '' : t)
    .toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[:.]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

/** Devuelve el mapa de columnas si el renglón parece un encabezado de inventario, o null. */
function detectarEncabezado(fila) {
  var mapa = {};
  for (var i = 0; i < fila.length; i++) {
    var h = normalizar(fila[i]);
    if (!h) continue;
    for (var campo in ENCABEZADOS) {
      if (ENCABEZADOS[campo].indexOf(h) >= 0) {
        if (campo === 'minimo') { (mapa.minimo = mapa.minimo || []).push(i); }
        else if (mapa[campo] === undefined) mapa[campo] = i;
      }
    }
  }
  var fuertes = ['upc', 'modelo', 'stock'].filter(function (c) { return mapa[c] !== undefined; }).length;
  if ((mapa.sku !== undefined && fuertes >= 1) || (mapa.upc !== undefined && mapa.modelo !== undefined)) return mapa;
  return null;
}

function limpiarSku(v) {
  return String(v == null ? '' : v).replace(/^[\s\/]+|[\s\/]+$/g, '').replace(/\s+/g, ' ').trim();
}

function limpiarUpc(v) {
  var s = String(v == null ? '' : v).trim();
  if (/^[\d\s\-]+$/.test(s)) {
    s = s.replace(/\D/g, '');
    if (s.length === 11) s = '0' + s;
  }
  return s;
}

function esGenerico(nombre) {
  return /^(hoja|sheet|inventario|todo|general)/i.test(String(nombre).trim());
}

/**
 * Lee todos los renglones de una pestaña. Una misma pestaña puede tener varios bloques
 * con su propio encabezado (por ejemplo GAMO: miras, pistolas, rifles).
 */
function leerPestana(valores, nombreArchivo, nombrePestana) {
  var salida = [], mapa = null;
  for (var r = 0; r < valores.length; r++) {
    var fila = valores[r];
    var enc = detectarEncabezado(fila);
    if (enc) { mapa = enc; continue; }
    if (!mapa) continue;
    var val = function (c) { return mapa[c] === undefined ? '' : fila[mapa[c]]; };
    var sku = limpiarSku(val('sku'));
    var upc = limpiarUpc(val('upc'));
    var modelo = String(val('modelo') || '').replace(/\s+/g, ' ').trim();
    if (!sku && !upc && !modelo) continue;            // renglón vacío o título de sección
    if (!sku && !upc && fila.filter(String).length <= 1) continue;
    var marca = String(val('marca') || '').trim() || String(val('fabricante') || '').trim() ||
      (esGenerico(nombrePestana) ? '' : nombrePestana) || nombreArchivo.replace(/inventario/i, '').trim();
    var minimo = '';
    (mapa.minimo || []).some(function (i) {
      var v = String(fila[i] == null ? '' : fila[i]).trim();
      if (v !== '') { minimo = v; return true; }
      return false;
    });
    var stock = String(val('stock') == null ? '' : val('stock')).trim();
    var avisos = [];
    if (stock !== '' && isNaN(Number(stock.replace(/,/g, '')))) avisos.push('stock no es número: "' + stock + '"');
    if (minimo !== '' && isNaN(Number(minimo))) { avisos.push('mínimo no es número: "' + minimo + '"'); minimo = ''; }
    salida.push({
      marca: marca.toUpperCase(), modelo: modelo, sku: sku, upc: upc, stock: stock, minimo: minimo,
      archivo: nombreArchivo, pestana: nombrePestana, fila: r + 1, aviso: avisos.join('; ')
    });
  }
  return salida;
}

/* ------------------------------------------------------------------ */

function hoja_(ss, nombre, encabezados) {
  var h = ss.getSheetByName(nombre);
  if (!h) h = ss.insertSheet(nombre);
  if (encabezados && h.getLastRow() === 0) {
    h.appendRow(encabezados);
    h.getRange(1, 1, 1, encabezados.length).setFontWeight('bold');
    h.setFrozenRows(1);
  }
  return h;
}

function listaDeArchivos_(ss) {
  var indice = ss.getSheetByName('Indice Inventarios XtremeChiwas') || ss.getSheets()[0];
  var v = indice.getDataRange().getValues();
  var rt = indice.getDataRange().getRichTextValues();
  var colUrl = -1, colUrl2 = -1, colNombre = -1, filaEnc = -1;
  for (var r = 0; r < v.length && filaEnc < 0; r++) {
    for (var c = 0; c < v[r].length; c++) {
      var h = normalizar(v[r][c]);
      if (h === 'url') colUrl = c;
      if (h === 'url anterior') colUrl2 = c;
      if (h === 'enlace') colNombre = c;
    }
    if (colUrl >= 0 || colNombre >= 0) filaEnc = r;
  }
  var archivos = [];
  for (var i = filaEnc + 1; i < v.length; i++) {
    var nombre = String(v[i][colNombre] || '').trim();
    if (!nombre) continue;
    var url = (colUrl >= 0 && v[i][colUrl]) || (colUrl2 >= 0 && v[i][colUrl2]) || '';
    if (!url && colNombre >= 0 && rt[i][colNombre]) url = rt[i][colNombre].getLinkUrl() || '';
    archivos.push({ nombre: nombre, url: String(url).trim() });
  }
  return archivos;
}

function consolidar() {
  var inicio = Date.now();
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var props = PropertiesService.getDocumentProperties();
  var siguiente = Number(props.getProperty('consolidar_siguiente') || 0);

  if (siguiente === 0) {
    ['CONSOLIDADO', 'DUPLICADOS', 'SIN_CODIGO', 'REPORTE'].forEach(function (n) {
      var h = ss.getSheetByName(n); if (h) ss.deleteSheet(h);
    });
  }
  var cols = ['Marca', 'Modelo', 'SKU', 'UPC', 'Stock', 'Stock minimo', 'Archivo', 'Pestaña', 'Fila', 'Aviso'];
  var hCons = hoja_(ss, 'CONSOLIDADO', cols);
  var hDup = hoja_(ss, 'DUPLICADOS', cols.concat(['Primero en']));
  var hSin = hoja_(ss, 'SIN_CODIGO', cols);
  var hRep = hoja_(ss, 'REPORTE', ['Archivo', 'Pestaña', 'Resultado', 'Renglones']);

  // SKUs ya escritos (para continuar después de una pausa)
  var vistos = {};
  if (hCons.getLastRow() > 1) {
    hCons.getRange(2, 3, hCons.getLastRow() - 1, 7).getValues().forEach(function (x) {
      vistos[String(x[0]).toLowerCase()] = x[4] + ' / ' + x[5];
    });
  }

  var archivos = listaDeArchivos_(ss);
  for (var a = siguiente; a < archivos.length; a++) {
    if ((Date.now() - inicio) / 60000 > MAX_MINUTOS) {
      props.setProperty('consolidar_siguiente', String(a));
      programarContinuacion_();
      hRep.appendRow(['—', '—', 'Pausa: continúa sola en 1 minuto (archivo ' + (a + 1) + ' de ' + archivos.length + ')', '']);
      return;
    }
    var arch = archivos[a];
    if (!arch.url) { hRep.appendRow([arch.nombre, '', 'Sin enlace en el índice', 0]); continue; }
    var libro;
    try { libro = SpreadsheetApp.openByUrl(arch.url); }
    catch (e) { hRep.appendRow([arch.nombre, '', 'No se pudo abrir: ' + e.message, 0]); continue; }

    libro.getSheets().forEach(function (pest) {
      var nombre = pest.getName();
      if (PESTANAS_A_SALTAR.test(nombre)) { hRep.appendRow([arch.nombre, nombre, 'Saltada (copia, plantilla o configuración)', 0]); return; }
      if (pest.getLastRow() === 0) { hRep.appendRow([arch.nombre, nombre, 'Vacía', 0]); return; }
      var valores = pest.getRange(1, 1, pest.getLastRow(), pest.getLastColumn()).getDisplayValues();
      var filas = leerPestana(valores, arch.nombre, nombre);
      var cons = [], dup = [], sin = [];
      filas.forEach(function (f) {
        var fila = [f.marca, f.modelo, f.sku, f.upc, f.stock, f.minimo, f.archivo, f.pestana, f.fila, f.aviso];
        var clave = (f.sku || f.upc).toLowerCase();
        if (!clave) { sin.push(fila); return; }
        if (vistos[clave]) { dup.push(fila.concat([vistos[clave]])); return; }
        vistos[clave] = f.archivo + ' / ' + f.pestana;
        cons.push(fila);
      });
      if (cons.length) hCons.getRange(hCons.getLastRow() + 1, 1, cons.length, cols.length).setValues(cons);
      if (dup.length) hDup.getRange(hDup.getLastRow() + 1, 1, dup.length, cols.length + 1).setValues(dup);
      if (sin.length) hSin.getRange(hSin.getLastRow() + 1, 1, sin.length, cols.length).setValues(sin);
      hRep.appendRow([arch.nombre, nombre, filas.length ? 'Leída' : 'Sin encabezado de inventario reconocido (revisar)', filas.length]);
    });
    SpreadsheetApp.flush();
  }

  props.deleteProperty('consolidar_siguiente');
  borrarContinuacion_();
  // SKU y UPC como texto para que no pierdan ceros al descargar
  hCons.getRange('C:D').setNumberFormat('@');
  hRep.appendRow(['TOTAL', '', 'Terminado: ' + (hCons.getLastRow() - 1) + ' SKUs, ' +
    Math.max(0, hDup.getLastRow() - 1) + ' duplicados, ' + Math.max(0, hSin.getLastRow() - 1) + ' sin código', '']);
}

/** Empieza de cero aunque se haya quedado una pausa a medias. */
function reiniciarConsolidado() {
  PropertiesService.getDocumentProperties().deleteProperty('consolidar_siguiente');
  borrarContinuacion_();
  consolidar();
}

function programarContinuacion_() {
  borrarContinuacion_();
  ScriptApp.newTrigger('consolidar').timeBased().after(60 * 1000).create();
}

function borrarContinuacion_() {
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'consolidar') ScriptApp.deleteTrigger(t);
  });
}

if (typeof module !== 'undefined') module.exports = { leerPestana: leerPestana, detectarEncabezado: detectarEncabezado, limpiarUpc: limpiarUpc };
