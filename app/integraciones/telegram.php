<?php
declare(strict_types=1);

/* ---------- Bot de Telegram: avisos y evidencias (008, 011) ----------
   Un bot (se crea con @BotFather) manda las alertas y avisos urgentes a los administradores ligados y
   recibe las fotos de evidencia de los pedidos (telegram_evidencias.php). El token va SOLO en config.php
   ('telegram_bot_token'); nunca se guarda en la base, ni en la bitácora, ni en los logs.
   Con el webhook activo Telegram ya no entrega getUpdates: se liga con enlace profundo.
   Ligar (cualquier rol): Mi cuenta → "Ligar Telegram" abre t.me/<bot>?start=LIGAR_<código>; el webhook
   recibe "/start LIGAR_<código>" (un solo uso, vence en 15 minutos, guardado en telegram_codigos) y
   guarda usuarios.telegram_chat_id. Sin token, todo queda apagado: no se muestran botones ni se llama a la API. */

const TG_CODIGO_MIN = 15;
const TG_API = 'https://api.telegram.org';

function telegram_token(): string
{
    return trim((string)config('telegram_bot_token', ''));
}

function telegram_activo(): bool
{
    return (bool)preg_match('/^\d+:[A-Za-z0-9_-]{30,}$/', telegram_token());
}

/** Llama a la API del bot. Regresa el 'result' o lanza un error legible (sin el token). */
function telegram_api(string $metodo, array $datos = [])
{
    if (!telegram_activo()) throw new RuntimeException('Falta configurar el bot de Telegram (telegram_bot_token en config.php).');
    $r = http_externo('POST', TG_API . '/bot' . telegram_token() . '/' . $metodo,
        ['Content-Type: application/json'], json_encode($datos, JSON_UNESCAPED_UNICODE), 10);
    $j = json_decode((string)$r['cuerpo'], true);
    if (!is_array($j) || empty($j['ok'])) {
        $desc = is_array($j) ? (string)($j['description'] ?? '') : '';
        throw new RuntimeException('Telegram no respondió bien' . ($desc !== '' ? ": $desc" : ($r['error'] ? ': ' . $r['error'] : '')) . '.');
    }
    return $j['result'];
}

/** Nombre del bot (@usuario) para la liga t.me; se guarda para no preguntarlo cada vez. */
function telegram_bot_usuario(): string
{
    $u = (string)ajuste_app('telegram_bot', '');
    if ($u === '' && telegram_activo()) {
        try {
            $u = (string)(telegram_api('getMe')['username'] ?? '');
            if ($u !== '') guardar_ajuste('telegram_bot', $u);
        } catch (Throwable $ex) {
            error_log('Telegram getMe: ' . $ex->getMessage());
        }
    }
    return $u;
}

function telegram_chat_de(int $usuario_id): ?string
{
    try {
        $c = (string)(valor('SELECT telegram_chat_id FROM usuarios WHERE id = ?', [$usuario_id]) ?? '');
    } catch (Throwable $ex) {
        $c = (string)ajuste_app('telegram_chat_' . $usuario_id, ''); // antes de correr la 008
    }
    return $c !== '' ? $c : null;
}

/** Descarga un archivo del bot (file_path de getFile). Regresa los bytes o lanza un error legible (sin el token). */
function telegram_descargar(string $file_path): string
{
    if (!telegram_activo()) throw new RuntimeException('Falta configurar el bot de Telegram.');
    $r = http_externo('GET', TG_API . '/file/bot' . telegram_token() . '/' . str_replace('%2F', '/', rawurlencode($file_path)), [], null, 30);
    if ((int)$r['http'] !== 200 || $r['cuerpo'] === '') throw new RuntimeException('Telegram no entregó la foto (HTTP ' . (int)$r['http'] . ').');
    return (string)$r['cuerpo'];
}

/** Código de un solo uso para un enlace t.me (ligar cuenta o mandar evidencia). Vence en 15 minutos. */
function telegram_crear_codigo(int $usuario_id, string $tipo, array $datos = []): string
{
    $codigo = bin2hex(random_bytes(10));
    q('INSERT INTO telegram_codigos (codigo, usuario_id, tipo, datos, vence) VALUES (?,?,?,?, NOW() + INTERVAL ' . TG_CODIGO_MIN . ' MINUTE)',
        [$codigo, $usuario_id, $tipo, $datos ? json_encode($datos) : null]);
    return $codigo;
}

/** Toma un código válido (sin usar y sin vencer) y lo marca usado. Regresa su fila o null. */
function telegram_usar_codigo(string $codigo, string $tipo): ?array
{
    $c = fila('SELECT * FROM telegram_codigos WHERE codigo = ? AND tipo = ?', [$codigo, $tipo]);
    if (!$c) return null;
    $ok = q('UPDATE telegram_codigos SET usado = NOW() WHERE codigo = ? AND usado IS NULL AND vence > NOW()', [$codigo])->rowCount();
    return $ok ? $c : null;
}

/** Enlace t.me que abre el bot con un /start. Lanza error si no se conoce el nombre del bot. */
function telegram_enlace(string $inicio): string
{
    $bot = telegram_bot_usuario();
    if ($bot === '') throw new RuntimeException('No se pudo leer el nombre del bot de Telegram. Revisa el token en Ajustes → Telegram.');
    return 'https://t.me/' . rawurlencode($bot) . '?start=' . rawurlencode($inicio);
}

/** "/start LIGAR_<código>" llegó al bot: liga ese chat a la cuenta del código. */
function telegram_ligar_chat(string $chat, string $codigo): void
{
    $c = telegram_usar_codigo($codigo, 'ligar');
    $u = $c ? fila('SELECT id, nombre FROM usuarios WHERE id = ? AND activo = 1', [(int)$c['usuario_id']]) : null;
    if (!$u) {
        enviar_telegram($chat, 'Ese enlace ya no sirve (venció o ya se usó). Genera uno nuevo en la app: Mi cuenta → Ligar Telegram.');
        return;
    }
    q('UPDATE usuarios SET telegram_chat_id = NULL WHERE telegram_chat_id = ? AND id <> ?', [$chat, (int)$u['id']]);   // un chat, una cuenta
    q('UPDATE usuarios SET telegram_chat_id = ? WHERE id = ?', [$chat, (int)$u['id']]);
    q('DELETE FROM telegram_desconocidos WHERE chat_id = ?', [$chat]);
    bitacora('usuario_cambio', $u['nombre'] . ' ligó su Telegram', 'usuario', (int)$u['id'], (int)$u['id']);
    enviar_telegram($chat, 'Listo, ' . $u['nombre'] . ': tu Telegram quedó ligado al inventario de ' . empresa_nombre() . ".\n"
        . 'Para mandar fotos de un pedido escribe o escanea su folio, su guía o su número de venta.');
}

function telegram_desligar(array $usuario): void
{
    q('UPDATE usuarios SET telegram_chat_id = NULL WHERE id = ?', [(int)$usuario['id']]);
    bitacora('usuario_cambio', $usuario['nombre'] . ' quitó su Telegram de los avisos', 'usuario', (int)$usuario['id']);
}

/**
 * Manda un mensaje (texto simple, hasta 4000 caracteres). $botones: filas de [texto => callback_data].
 * No lanza: regresa si se pudo.
 */
function enviar_telegram(string $chat_id, string $texto, array $botones = []): bool
{
    try {
        $d = ['chat_id' => $chat_id, 'text' => mb_substr($texto, 0, 4000), 'disable_web_page_preview' => true];
        if ($botones) {
            $d['reply_markup'] = ['inline_keyboard' => array_map(fn($fila) => array_map(fn($t, $cb) => ['text' => $t, 'callback_data' => $cb], array_keys($fila), $fila), $botones)];
        }
        telegram_api('sendMessage', $d);
        return true;
    } catch (Throwable $ex) {
        error_log('Telegram: no se pudo mandar un aviso: ' . $ex->getMessage());
        return false;
    }
}

/** Chats de los administradores activos que ligaron su Telegram. */
function chats_telegram_admins(): array
{
    if (!telegram_activo()) return [];
    $out = [];
    foreach (filas("SELECT id FROM usuarios WHERE rol = 'admin' AND activo = 1") as $u) {
        if ($c = telegram_chat_de((int)$u['id'])) $out[] = $c;
    }
    return array_values(array_unique($out));
}
