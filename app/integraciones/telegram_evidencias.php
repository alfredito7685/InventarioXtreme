<?php
declare(strict_types=1);

/* ---------- Evidencias por Telegram (011) ----------
   Cada paquete lleva 6 fotos: 3 de quien baja el pedido (publicación, descripción y productos) y 3 de
   quien empaca (las mismas 3). Llegan por el bot y quedan ligadas a la venta; sirven como prueba en
   reclamos y devoluciones. Etapa extra "devolución": fotos de un paquete devuelto, ligadas a devoluciones_ml.
   Almacenamiento (unas 2,400 fotos al día): NO se descargan. Telegram las guarda; la app guarda solo el
   file_id. Se descargan al abrirlas, y se guarda copia local (datos/evidencias) solo de ventas con reclamo o
   devolución, para poder mandarlas a ML. Las copias se borran a los N días (cron/purgar_logs.php).
   Flujo:
     integraciones/telegram_webhook.php → eventos_entrantes (origen telegram, clave = update_id) → 200
     procesar_eventos → telegram_procesar_update(): ligar cuenta, iniciar por enlace (EV_<código>) o por folio,
     y luego Foto 1, 2 y 3 con botones Saltar, Rehacer la anterior y Cancelar. La sesión vence a los 30 minutos.
   Seguridad: solo atiende chats ligados a usuarios activos; a un desconocido le contesta una vez. */

const ETAPAS_EVIDENCIA = ['bajada' => 'Bajada', 'empaque' => 'Empaque', 'devolucion' => 'Devolución'];
const PASOS_EVIDENCIA = ['publicacion', 'descripcion', 'productos'];
const TEXTOS_PASO = [
    'bajada' => ['publicacion' => 'la publicación', 'descripcion' => 'la descripción', 'productos' => 'los productos'],
    'empaque' => ['publicacion' => 'la publicación', 'descripcion' => 'la descripción', 'productos' => 'los productos'],
    'devolucion' => ['publicacion' => 'el paquete como llegó, con su guía', 'descripcion' => 'el contenido al abrirlo', 'productos' => 'el producto y su falla'],
];
const TG_SESION_MIN = 30;
const TG_MAX_BYTES = 20 * 1024 * 1024;       // límite de getFile de Telegram
const TG_RUTA_MIN = 55;                       // el file_path de getFile dura ~1 hora
const BOTONES_PASO = [['Saltar' => 'tg:saltar', 'Rehacer la anterior' => 'tg:rehacer'], ['Cancelar' => 'tg:cancelar']];

/* ---------- Receptor ---------- */

/**
 * Lo llama integraciones/telegram_webhook.php. Valida el encabezado X-Telegram-Bot-Api-Secret-Token y guarda el
 * update en la bandeja (la clave única es el update_id: uno repetido no se guarda dos veces). Regresa el código HTTP.
 */
function recibir_webhook_telegram(?string $secreto, string $crudo): int
{
    $esperado = trim((string)config('telegram_webhook_secret', ''));
    if ($esperado === '' || $secreto === null || !hash_equals($esperado, $secreto)) return 403;
    $u = json_decode($crudo, true);
    if (!is_array($u) || !isset($u['update_id'])) return 200;
    $tema = isset($u['callback_query']) ? 'callback_query' : (isset($u['message']) ? 'message' : 'otro');
    guardar_evento('telegram', null, null, $tema, 'update:' . (int)$u['update_id'], $crudo, (string)(int)$u['update_id']);
    return 200;
}

/* ---------- Procesador ---------- */

function telegram_procesar_update(array $e): string
{
    if (!telegram_activo()) return 'ignorado';
    $u = json_decode((string)$e['cuerpo'], true);
    if (!is_array($u)) return 'ignorado';
    $boton = null;
    if (isset($u['callback_query']) && is_array($u['callback_query'])) {
        $cq = $u['callback_query'];
        $msg = (array)($cq['message'] ?? []);
        $boton = (string)($cq['data'] ?? '');
        $de = (array)($cq['from'] ?? []);
        try { telegram_api('answerCallbackQuery', ['callback_query_id' => (string)($cq['id'] ?? '')]); } catch (Throwable $ex) { /* solo quita el relojito */ }
    } elseif (isset($u['message']) && is_array($u['message'])) {
        $msg = $u['message'];
        $de = (array)($msg['from'] ?? []);
    } else {
        return 'ignorado';
    }
    if (($msg['chat']['type'] ?? 'private') !== 'private' || !isset($msg['chat']['id'])) return 'ignorado';   // solo chats privados
    $chat = (string)$msg['chat']['id'];
    $texto = $boton === null ? trim((string)($msg['text'] ?? '')) : '';

    if (preg_match('/^\/start\s+LIGAR_([a-f0-9]{20})$/i', $texto, $m)) { telegram_ligar_chat($chat, strtolower($m[1])); return 'hecho'; }
    $usuario = fila('SELECT id, nombre, rol FROM usuarios WHERE telegram_chat_id = ? AND activo = 1', [$chat]);
    if (!$usuario) { tg_chat_desconocido($chat, $de); return 'hecho'; }

    if (preg_match('/^\/start\s+EV_([a-f0-9]{20})$/i', $texto, $m)) { tg_iniciar_por_codigo($chat, $usuario, strtolower($m[1])); return 'hecho'; }
    $s = tg_sesion($chat);
    if ($boton !== null) { tg_boton($chat, $usuario, $s, $boton); return 'hecho'; }
    if (isset($msg['photo']) || isset($msg['document'])) {
        $foto = tg_foto_de($msg);
        if (!$foto) enviar_telegram($chat, 'Eso no es una foto. Manda la imagen como foto o como archivo de imagen.');
        elseif (!$s || !$s['etapa']) enviar_telegram($chat, 'Primero escribe o escanea el folio, la guía o el número de venta del pedido.');
        else tg_guardar_foto($chat, $usuario, $s, $foto);
        return 'hecho';
    }
    if ($texto === '' || preg_match('#^/(start|ayuda|help)$#i', $texto)) {
        enviar_telegram($chat, 'Hola, ' . $usuario['nombre'] . ".\nEscribe o escanea el folio, la guía o el número de venta de ML del pedido y te pido las fotos.");
        return 'hecho';
    }
    if (preg_match('#^/cancelar$#i', $texto)) { tg_cancelar($chat, $s); return 'hecho'; }
    tg_buscar_pedido($chat, $usuario, $texto);
    return 'hecho';
}

/** Un chat que no está ligado: se le contesta una sola vez y queda en la bitácora. */
function tg_chat_desconocido(string $chat, array $de): void
{
    $n = q('INSERT INTO telegram_desconocidos (chat_id) VALUES (?) ON DUPLICATE KEY UPDATE intentos = intentos + 1, ultimo = NOW()', [$chat])->rowCount();
    if ($n !== 1) return;   // 1 = primera vez; 2 = ya se le había contestado
    enviar_telegram($chat, 'Este bot es privado.');
    $quien = trim((string)($de['first_name'] ?? '') . ' ' . (string)($de['last_name'] ?? '')) . (isset($de['username']) ? ' @' . $de['username'] : '');
    bitacora('telegram', 'Un chat de Telegram no ligado escribió al bot (chat ' . $chat . ($quien !== '' ? ', ' . $quien : '') . ')', null, null, null);
}

/** Sesión activa del chat (la vencida se borra). */
function tg_sesion(string $chat): ?array
{
    $s = fila('SELECT * FROM telegram_sesiones WHERE chat_id = ?', [$chat]);
    if ($s && strtotime((string)$s['vence']) < time()) {
        q('DELETE FROM telegram_sesiones WHERE chat_id = ?', [$chat]);
        return null;
    }
    return $s ?: null;
}

function tg_guardar_sesion(string $chat, int $usuario_id, ?int $venta_id, ?int $devolucion_id, ?string $etapa, ?string $paso): void
{
    q('INSERT INTO telegram_sesiones (chat_id, usuario_id, venta_id, devolucion_id, etapa, paso, vence) VALUES (?,?,?,?,?,?, NOW() + INTERVAL ' . TG_SESION_MIN . ' MINUTE)
       ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id), venta_id = VALUES(venta_id), devolucion_id = VALUES(devolucion_id),
                               etapa = VALUES(etapa), paso = VALUES(paso), vence = VALUES(vence)',
        [$chat, $usuario_id, $venta_id, $devolucion_id, $etapa, $paso]);
}

/** "/start EV_<código>": el botón "Enviar evidencia" de la app (venta y etapa ya elegidas). */
function tg_iniciar_por_codigo(string $chat, array $usuario, string $codigo): void
{
    $c = fila("SELECT * FROM telegram_codigos WHERE codigo = ? AND tipo = 'evidencia'", [$codigo]);
    if ($c && (int)$c['usuario_id'] !== (int)$usuario['id']) { enviar_telegram($chat, 'Ese enlace es de otra persona. Ábrelo desde tu propia cuenta en la app.'); return; }
    $c = telegram_usar_codigo($codigo, 'evidencia');
    $d = $c ? (json_decode((string)$c['datos'], true) ?: []) : [];
    if (!$c || !isset(ETAPAS_EVIDENCIA[$d['etapa'] ?? ''])) { enviar_telegram($chat, 'Ese enlace ya no sirve (venció o ya se usó). Vuelve a tocar "Enviar evidencia" en la app o escribe el folio.'); return; }
    tg_empezar($chat, $usuario, isset($d['venta_id']) ? (int)$d['venta_id'] : null, isset($d['devolucion_id']) ? (int)$d['devolucion_id'] : null, (string)$d['etapa']);
}

/** El trabajador escribió o escaneó algo: folio, guía, número de venta de ML (o guía de una devolución). */
function tg_buscar_pedido(string $chat, array $usuario, string $texto): void
{
    $t = mb_strtoupper(mb_substr(trim($texto), 0, 80));
    $num = ctype_digit($t) ? $t : null;
    $v = fila('SELECT id, folio FROM ventas WHERE folio = ? OR guia = ? OR numero_venta = ?' . ($num ? ' OR ml_pack_id = ? OR ml_shipment_id = ?' : '') . ' ORDER BY id DESC LIMIT 1',
        array_merge([$t, $t, $t], $num ? [$num, $num] : []));
    if (!$v) {
        $d = fila('SELECT id, venta_id FROM devoluciones_ml WHERE guia = ?' . ($num ? ' OR return_id = ?' : '') . ' ORDER BY id DESC LIMIT 1', array_merge([$t], $num ? [$num] : []));
        if ($d) { tg_empezar($chat, $usuario, $d['venta_id'] ? (int)$d['venta_id'] : null, (int)$d['id'], 'devolucion'); return; }
        enviar_telegram($chat, 'No encontré un pedido con "' . $t . '". Revisa el folio, la guía o el número de venta.');
        return;
    }
    tg_guardar_sesion($chat, (int)$usuario['id'], (int)$v['id'], null, null, null);
    $botones = [['Bajada' => 'tg:etapa:bajada', 'Empaque' => 'tg:etapa:empaque']];
    if (valor('SELECT id FROM devoluciones_ml WHERE venta_id = ? LIMIT 1', [(int)$v['id']])) $botones[] = ['Devolución' => 'tg:etapa:devolucion'];
    $botones[] = ['Cancelar' => 'tg:cancelar'];
    enviar_telegram($chat, 'Pedido ' . $v['folio'] . '. ¿Qué fotos vas a mandar?', $botones);
}

/** Arranca la etapa: pide la foto 1. */
function tg_empezar(string $chat, array $usuario, ?int $venta_id, ?int $devolucion_id, string $etapa): void
{
    if ($etapa === 'devolucion' && !$devolucion_id && $venta_id) {
        $devolucion_id = (int)valor('SELECT id FROM devoluciones_ml WHERE venta_id = ? ORDER BY id DESC LIMIT 1', [$venta_id]) ?: null;
    }
    if ($etapa === 'devolucion' && !$devolucion_id) { enviar_telegram($chat, 'Ese pedido no tiene devolución registrada.'); return; }
    if ($etapa !== 'devolucion' && !$venta_id) { enviar_telegram($chat, 'No encontré el pedido.'); return; }
    tg_guardar_sesion($chat, (int)$usuario['id'], $venta_id, $etapa === 'devolucion' ? $devolucion_id : null, $etapa, PASOS_EVIDENCIA[0]);
    tg_pedir_paso($chat, (array)tg_sesion($chat));
}

function tg_titulo_sesion(array $s): string
{
    $folio = $s['venta_id'] ? (string)valor('SELECT folio FROM ventas WHERE id = ?', [(int)$s['venta_id']]) : '';
    $ret = $s['devolucion_id'] ? (string)valor('SELECT return_id FROM devoluciones_ml WHERE id = ?', [(int)$s['devolucion_id']]) : '';
    return ($folio !== '' ? 'Pedido ' . $folio : 'Devolución ' . $ret) . ' · ' . ETAPAS_EVIDENCIA[$s['etapa']];
}

function tg_pedir_paso(string $chat, array $s): void
{
    $n = array_search($s['paso'], PASOS_EVIDENCIA, true) + 1;
    enviar_telegram($chat, tg_titulo_sesion($s) . "\nFoto $n de " . count(PASOS_EVIDENCIA) . ': ' . TEXTOS_PASO[$s['etapa']][$s['paso']], BOTONES_PASO);
}

function tg_boton(string $chat, array $usuario, ?array $s, string $boton): void
{
    if ($boton === 'tg:cancelar') { tg_cancelar($chat, $s); return; }
    if (!$s) { enviar_telegram($chat, 'Esa sesión ya terminó. Escribe o escanea el folio del pedido para empezar otra.'); return; }
    if (preg_match('/^tg:etapa:(bajada|empaque|devolucion)$/', $boton, $m)) {
        if ($s['etapa']) return;   // ya eligió
        tg_empezar($chat, $usuario, $s['venta_id'] ? (int)$s['venta_id'] : null, null, $m[1]);
        return;
    }
    if (!$s['etapa']) { enviar_telegram($chat, 'Primero elige la etapa.'); return; }
    $i = (int)array_search($s['paso'], PASOS_EVIDENCIA, true);
    if ($boton === 'tg:saltar') { tg_avanzar($chat, $s); return; }
    if ($boton === 'tg:rehacer') {
        $paso = PASOS_EVIDENCIA[max(0, $i - 1)];
        q('UPDATE telegram_sesiones SET paso = ?, vence = NOW() + INTERVAL ' . TG_SESION_MIN . ' MINUTE WHERE chat_id = ?', [$paso, $chat]);
        tg_pedir_paso($chat, ['paso' => $paso] + $s);
    }
}

function tg_cancelar(string $chat, ?array $s): void
{
    q('DELETE FROM telegram_sesiones WHERE chat_id = ?', [$chat]);
    enviar_telegram($chat, $s ? 'Cancelado. Las fotos que ya mandaste se quedan guardadas.' : 'No había nada en curso.');
}

/** Siguiente paso, o cierra la sesión con el resumen. */
function tg_avanzar(string $chat, array $s): void
{
    $i = (int)array_search($s['paso'], PASOS_EVIDENCIA, true);
    if ($i + 1 < count(PASOS_EVIDENCIA)) {
        $paso = PASOS_EVIDENCIA[$i + 1];
        q('UPDATE telegram_sesiones SET paso = ?, vence = NOW() + INTERVAL ' . TG_SESION_MIN . ' MINUTE WHERE chat_id = ?', [$paso, $chat]);
        tg_pedir_paso($chat, ['paso' => $paso] + $s);
        return;
    }
    q('DELETE FROM telegram_sesiones WHERE chat_id = ?', [$chat]);
    $n = $s['etapa'] === 'devolucion'
        ? (int)valor("SELECT COUNT(*) FROM evidencias WHERE devolucion_id = ? AND etapa = 'devolucion'", [(int)$s['devolucion_id']])
        : (int)valor('SELECT COUNT(*) FROM evidencias WHERE venta_id = ? AND etapa = ?', [(int)$s['venta_id'], $s['etapa']]);
    $folio = $s['venta_id'] ? (string)valor('SELECT folio FROM ventas WHERE id = ?', [(int)$s['venta_id']]) : 'devolución';
    enviar_telegram($chat, 'Listo: ' . ($s['venta_id'] ? 'pedido ' : '') . $folio . ', ' . mb_strtolower(ETAPAS_EVIDENCIA[$s['etapa']]) . ', ' . $n . ($n === 1 ? ' foto.' : ' fotos.'));
}

/** La foto de un mensaje: el tamaño más grande de "photo", o una imagen mandada como archivo. */
function tg_foto_de(array $msg): ?array
{
    if (!empty($msg['photo']) && is_array($msg['photo'])) {
        $mejor = null;
        foreach ($msg['photo'] as $p) {
            if (!is_array($p) || empty($p['file_id'])) continue;
            $tam = (int)($p['file_size'] ?? 0) ?: (int)($p['width'] ?? 0) * (int)($p['height'] ?? 0);
            if (!$mejor || $tam > $mejor['_tam']) $mejor = $p + ['_tam' => $tam];
        }
        if (!$mejor) return null;
        return ['file_id' => (string)$mejor['file_id'], 'unique' => $mejor['file_unique_id'] ?? null,
                'ancho' => isset($mejor['width']) ? (int)$mejor['width'] : null, 'alto' => isset($mejor['height']) ? (int)$mejor['height'] : null,
                'bytes' => isset($mejor['file_size']) ? (int)$mejor['file_size'] : null];
    }
    $doc = $msg['document'] ?? null;
    if (is_array($doc) && !empty($doc['file_id']) && str_starts_with((string)($doc['mime_type'] ?? ''), 'image/')) {
        return ['file_id' => (string)$doc['file_id'], 'unique' => $doc['file_unique_id'] ?? null, 'ancho' => null, 'alto' => null,
                'bytes' => isset($doc['file_size']) ? (int)$doc['file_size'] : null];
    }
    return null;
}

/** Guarda la foto del paso actual (reemplaza la que hubiera: "Rehacer") y pide la siguiente. */
function tg_guardar_foto(string $chat, array $usuario, array $s, array $foto): void
{
    if (($foto['bytes'] ?? 0) > TG_MAX_BYTES) { enviar_telegram($chat, 'Esa foto pesa más de 20 MB. Mándala como foto normal (no como archivo).'); return; }
    $etapa = $s['etapa'];
    $venta = $s['venta_id'] ? (int)$s['venta_id'] : null;
    $dev = $s['devolucion_id'] ? (int)$s['devolucion_id'] : null;
    $anterior = $etapa === 'devolucion'
        ? fila('SELECT id, ruta_local FROM evidencias WHERE devolucion_id = ? AND etapa = ? AND paso = ?', [$dev, $etapa, $s['paso']])
        : fila('SELECT id, ruta_local FROM evidencias WHERE venta_id = ? AND etapa = ? AND paso = ?', [$venta, $etapa, $s['paso']]);
    if ($anterior) {
        if ($anterior['ruta_local']) @unlink(BASE_DIR . '/' . $anterior['ruta_local']);
        q('DELETE FROM evidencias WHERE id = ?', [(int)$anterior['id']]);
    }
    q('INSERT INTO evidencias (venta_id, devolucion_id, etapa, paso, usuario_id, telegram_file_id, telegram_file_unique_id, ancho, alto, bytes) VALUES (?,?,?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE devolucion_id = VALUES(devolucion_id), usuario_id = VALUES(usuario_id), telegram_file_id = VALUES(telegram_file_id),
           telegram_file_unique_id = VALUES(telegram_file_unique_id), ancho = VALUES(ancho), alto = VALUES(alto), bytes = VALUES(bytes),
           ruta_local = NULL, tg_ruta = NULL, tg_ruta_vence = NULL, creado = NOW()',
        [$etapa === 'devolucion' ? null : $venta, $dev, $etapa, $s['paso'], (int)$usuario['id'], mb_substr($foto['file_id'], 0, 255),
         $foto['unique'] !== null ? mb_substr((string)$foto['unique'], 0, 64) : null, $foto['ancho'], $foto['alto'], $foto['bytes']]);
    tg_avanzar($chat, $s);
}

/* ---------- Ver y copiar las fotos ---------- */

/** Las 6 casillas de una venta: [etapa][paso] => evidencia o null. */
function evidencias_de_venta(int $venta_id): array
{
    $out = [];
    foreach (['bajada', 'empaque'] as $et) foreach (PASOS_EVIDENCIA as $p) $out[$et][$p] = null;
    foreach (filas("SELECT * FROM evidencias WHERE venta_id = ? AND etapa IN ('bajada','empaque')", [$venta_id]) as $e) $out[$e['etapa']][$e['paso']] = $e;
    return $out;
}

/** Fotos que pueden ir a ML en una devolución: las de la devolución primero, luego las de la venta. */
function evidencias_de_devolucion(array $d): array
{
    return filas("SELECT * FROM evidencias WHERE devolucion_id = ? OR (venta_id = ? AND etapa IN ('bajada','empaque'))
                  ORDER BY etapa = 'devolucion' DESC, FIELD(etapa, 'bajada', 'empaque'), FIELD(paso, 'publicacion', 'descripcion', 'productos', 'otra')",
        [(int)$d['id'], (int)($d['venta_id'] ?? 0)]);
}

function texto_evidencia(array $e): string
{
    return ETAPAS_EVIDENCIA[$e['etapa']] . ' · ' . (TEXTOS_PASO[$e['etapa']][$e['paso']] ?? $e['paso']);
}

/** ¿Se guarda copia local? Solo de devoluciones y de ventas con reclamo o devolución (para mandarlas a ML). */
function evidencia_merece_copia(array $e): bool
{
    if ($e['devolucion_id']) return true;
    if (!$e['venta_id']) return false;
    return (bool)valor('SELECT 1 FROM reclamos_ml WHERE venta_id = ? UNION SELECT 1 FROM devoluciones_ml WHERE venta_id = ? LIMIT 1', [(int)$e['venta_id'], (int)$e['venta_id']]);
}

/** Bytes de la foto: de la copia local, o de Telegram (getFile con caché de su file_path). */
function evidencia_bytes(array $e): string
{
    if ($e['ruta_local'] && is_file(BASE_DIR . '/' . $e['ruta_local'])) return (string)file_get_contents(BASE_DIR . '/' . $e['ruta_local']);
    for ($intento = 1; $intento <= 2; $intento++) {
        $ruta = $e['tg_ruta'] && strtotime((string)$e['tg_ruta_vence']) > time() ? (string)$e['tg_ruta'] : null;
        if ($ruta === null) {
            $f = telegram_api('getFile', ['file_id' => $e['telegram_file_id']]);
            if ((int)($f['file_size'] ?? 0) > TG_MAX_BYTES) throw new RuntimeException('La foto pesa más de 20 MB: Telegram no la entrega.');
            $ruta = (string)($f['file_path'] ?? '');
            if ($ruta === '') throw new RuntimeException('Telegram no dio la ruta de la foto.');
            q('UPDATE evidencias SET tg_ruta = ?, tg_ruta_vence = NOW() + INTERVAL ' . TG_RUTA_MIN . ' MINUTE WHERE id = ?', [mb_substr($ruta, 0, 255), (int)$e['id']]);
            $e['tg_ruta'] = $ruta;
            $e['tg_ruta_vence'] = date('Y-m-d H:i:s', time() + TG_RUTA_MIN * 60);
        }
        try {
            return telegram_descargar($ruta);
        } catch (Throwable $ex) {
            if ($intento === 2) throw $ex;
            $e['tg_ruta'] = null;   // la ruta venció antes de tiempo: se pide otra
        }
    }
    throw new RuntimeException('No se pudo leer la foto.');
}

/** Guarda la copia local (si no la tiene) y regresa su ruta relativa. Para mandarla a ML. */
function evidencia_local(int $id): string
{
    $e = fila('SELECT * FROM evidencias WHERE id = ?', [$id]);
    if (!$e) throw new RuntimeException('Esa foto de evidencia no existe.');
    if ($e['ruta_local'] && is_file(BASE_DIR . '/' . $e['ruta_local'])) return (string)$e['ruta_local'];
    return guardar_copia_evidencia($e, evidencia_bytes($e));
}

function guardar_copia_evidencia(array $e, string $bytes): string
{
    $tipo = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'][$tipo] ?? 'jpg';
    $carpeta = BASE_DIR . '/' . CARPETA_EVIDENCIAS;
    if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true)) throw new RuntimeException('No se pudo crear la carpeta de evidencias.');
    if (!is_file("$carpeta/.htaccess")) file_put_contents("$carpeta/.htaccess", "Require all denied\n");
    $ruta = CARPETA_EVIDENCIAS . '/tg-' . (int)$e['id'] . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (file_put_contents(BASE_DIR . '/' . $ruta, $bytes) === false) throw new RuntimeException('No se pudo guardar la copia de la foto.');
    q('UPDATE evidencias SET ruta_local = ? WHERE id = ?', [$ruta, (int)$e['id']]);
    return $ruta;
}

/** Copia local de las fotos de una venta que acaba de recibir un reclamo o una devolución. No lanza. */
function copiar_evidencias_venta(int $venta_id): int
{
    if (!telegram_activo()) return 0;
    $n = 0;
    foreach (filas('SELECT * FROM evidencias WHERE venta_id = ? AND ruta_local IS NULL', [$venta_id]) as $e) {
        try { guardar_copia_evidencia($e, evidencia_bytes($e)); $n++; }
        catch (Throwable $ex) { error_log('Copia de evidencia ' . $e['id'] . ': ' . $ex->getMessage()); }
    }
    return $n;
}

/** Borra las copias locales de más de N días (Ajustes → Telegram). Cron purgar_logs. */
function purgar_copias_evidencias(): int
{
    $dias = max(1, (int)ajuste_app('evidencias_dias_locales', 90));
    $n = 0;
    foreach (filas('SELECT id, ruta_local FROM evidencias WHERE ruta_local IS NOT NULL AND creado < NOW() - INTERVAL ? DAY LIMIT 5000', [$dias]) as $e) {
        if (str_starts_with((string)$e['ruta_local'], CARPETA_EVIDENCIAS . '/')) @unlink(BASE_DIR . '/' . $e['ruta_local']);
        q('UPDATE evidencias SET ruta_local = NULL WHERE id = ?', [(int)$e['id']]);
        $n++;
    }
    q('DELETE FROM telegram_codigos WHERE vence < NOW() - INTERVAL 1 DAY');
    q('DELETE FROM telegram_sesiones WHERE vence < NOW()');
    return $n;
}

/* ---------- Control ---------- */

/** Fotos de bajada + empaque por venta (de 0 a 6), para el indicador de Pedidos. */
function conteo_evidencias(array $venta_ids): array
{
    $ids = array_values(array_filter(array_map('intval', $venta_ids)));
    if (!$ids) return [];
    $out = [];
    foreach (filas("SELECT venta_id, COUNT(*) n FROM evidencias WHERE venta_id IN (" . implode(',', $ids) . ") AND etapa IN ('bajada','empaque') GROUP BY venta_id") as $r) $out[(int)$r['venta_id']] = (int)$r['n'];
    return $out;
}

const SQL_EVIDENCIA_INCOMPLETA = "(SELECT COUNT(*) FROM evidencias ev WHERE ev.venta_id = v.id AND ev.etapa IN ('bajada','empaque')) < 6";

/** Ajuste opcional: no se marca entregado sin las 3 fotos de empaque. */
function exigir_evidencia_empaque(array $v): void
{
    if ((string)ajuste_app('exigir_evidencia_empaque', '0') !== '1' || !empty($v['es_full'])) return;
    $n = (int)valor("SELECT COUNT(*) FROM evidencias WHERE venta_id = ? AND etapa = 'empaque'", [(int)$v['id']]);
    if ($n < count(PASOS_EVIDENCIA)) throw new RuntimeException('Faltan las fotos de empaque del pedido ' . $v['folio'] . " ($n de 3). Mándalas por Telegram antes de entregarlo.");
}

/**
 * Aviso diario a los administradores: pedidos entregados ayer sin las 6 fotos. Una vez al día (cron alertas).
 * Solo con el bot configurado. Regresa cuántos pedidos avisó.
 */
function avisar_evidencia_incompleta(): int
{
    if (!telegram_activo()) return 0;
    $hoy = date('Y-m-d');
    if ((string)ajuste_app_fresco('evidencia_aviso_fecha', '') === $hoy) return 0;
    guardar_ajuste('evidencia_aviso_fecha', $hoy);
    $ventas = filas("SELECT v.folio FROM ventas v WHERE v.estado = 'despachada' AND v.es_full = 0
                       AND v.despachada >= CURDATE() - INTERVAL 1 DAY AND v.despachada < CURDATE() AND " . SQL_EVIDENCIA_INCOMPLETA . ' ORDER BY v.folio');
    if (!$ventas) return 0;
    $folios = array_column($ventas, 'folio');
    avisar_admins(count($folios) . ' pedido(s) entregados ayer sin evidencia completa',
        'Les faltan fotos (de 6): ' . implode(', ', array_slice($folios, 0, 40)) . (count($folios) > 40 ? '…' : '') . '.',
        '?p=salidas&estado=despachada&evidencia=incompleta');
    return count($folios);
}

registrar_procesador('telegram', '*', 'telegram_procesar_update');
