<?php
declare(strict_types=1);

/* ---------- Avisos por Telegram a los administradores ----------
   Un bot de Telegram (se crea con @BotFather) manda las alertas y los avisos urgentes a cada
   administrador que ligó su Telegram en "Mi cuenta". El token del bot va SOLO en config.php
   ('telegram_bot_token'); nunca se guarda en la base, ni en la bitácora, ni en los logs.
   Ligar: Mi cuenta → Telegram → abrir el bot con el código → "Ya lo mandé". La app busca ese
   código en los mensajes recientes del bot (getUpdates) y guarda el chat de esa persona.
   Mientras no exista la columna en usuarios (va en la migración 008), el chat se guarda en
   usuarios.telegram_chat_id (008; antes ajustes_app 'telegram_chat_<id>', que se lee si la 008 aún no corre). */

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
    $r = http_externo('POST', 'https://api.telegram.org/bot' . telegram_token() . '/' . $metodo,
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

/** Código para ligar (vive en la sesión): lo manda la persona al bot y así se sabe que el chat es suyo. */
function telegram_codigo_ligar(): string
{
    if (empty($_SESSION['telegram_codigo'])) $_SESSION['telegram_codigo'] = 'INV' . strtoupper(bin2hex(random_bytes(4)));
    return $_SESSION['telegram_codigo'];
}

/** Busca el código en los mensajes recientes del bot y liga ese chat a la cuenta. */
function telegram_ligar(array $usuario, string $codigo): void
{
    $chat = null;
    foreach (array_reverse((array)telegram_api('getUpdates', ['limit' => 100, 'allowed_updates' => ['message']])) as $up) {
        $m = $up['message'] ?? null;
        if (is_array($m) && str_contains(strtoupper((string)($m['text'] ?? '')), $codigo)) { $chat = (string)$m['chat']['id']; break; }
    }
    if ($chat === null) throw new RuntimeException('Todavía no llega tu mensaje al bot. Ábrelo con el botón, toca "Iniciar" (o manda el código) y vuelve a intentar.');
    q('UPDATE usuarios SET telegram_chat_id = ? WHERE id = ?', [$chat, (int)$usuario['id']]);
    unset($_SESSION['telegram_codigo']);
    bitacora('usuario_cambio', $usuario['nombre'] . ' ligó su Telegram para recibir avisos', 'usuario', (int)$usuario['id']);
    enviar_telegram($chat, 'Listo: aquí te llegarán los avisos del inventario de ' . empresa_nombre() . '.');
}

function telegram_desligar(array $usuario): void
{
    q('UPDATE usuarios SET telegram_chat_id = NULL WHERE id = ?', [(int)$usuario['id']]);
    bitacora('usuario_cambio', $usuario['nombre'] . ' quitó su Telegram de los avisos', 'usuario', (int)$usuario['id']);
}

/** Manda un mensaje (texto simple, hasta 4000 caracteres). No lanza: regresa si se pudo. */
function enviar_telegram(string $chat_id, string $texto): bool
{
    try {
        telegram_api('sendMessage', ['chat_id' => $chat_id, 'text' => mb_substr($texto, 0, 4000), 'disable_web_page_preview' => true]);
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
