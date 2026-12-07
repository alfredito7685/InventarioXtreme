<?php
// Simulador de la API de Telegram (011). No sale a internet. Lo de Mercado Libre lo pasa a ml_falso.
//   tg_falso_iniciar();                         token y secreto de prueba, transporte simulado
//   tgf_texto(555, 'N-00001');                  el trabajador le escribe al bot (pasa por el webhook)
//   tgf_foto(555, 'FOTO1');  tgf_boton(555, 'tg:saltar');
//   correr_trabajadores();                       procesa la bandeja
//   $GLOBALS['tg_falso']['enviados']             mensajes que mandó el bot
//   tg_falso_terminar();
declare(strict_types=1);

const TG_FALSO_SECRETO = 'secreto-del-webhook-de-prueba-123';

function tg_falso_iniciar(): void
{
    $GLOBALS['CONFIG']['telegram_bot_token'] = '123456789:' . str_repeat('A', 35);
    $GLOBALS['CONFIG']['telegram_webhook_secret'] = TG_FALSO_SECRETO;
    $GLOBALS['tg_falso'] = ['enviados' => [], 'llamadas' => [], 'descargas' => 0, 'webhook' => '', 'update' => 1000];
    if (!isset($GLOBALS['ml_falso'])) ml_falso_iniciar();
    usar_transporte(fn($m, $url, $enc, $cuerpo) => str_contains($url, 'mercadolibre.com') ? ml_falso_transporte($m, $url, $enc, $cuerpo) : tg_falso_transporte($m, $url, $enc, $cuerpo));
}

function tg_falso_terminar(): void
{
    unset($GLOBALS['CONFIG']['telegram_bot_token'], $GLOBALS['CONFIG']['telegram_webhook_secret'], $GLOBALS['tg_falso']);
    usar_transporte(null);
}

function tg_falso_transporte(string $metodo, string $url, array $enc, ?string $cuerpo): array
{
    $s = &$GLOBALS['tg_falso'];
    $ok = fn($r) => ['http' => 200, 'cuerpo' => json_encode(['ok' => true, 'result' => $r]), 'encabezados' => [], 'error' => null];
    if (preg_match('#/file/bot[^/]+/(.+)$#', $url, $m)) {
        $s['descargas']++;
        return ['http' => 200, 'cuerpo' => "\xFF\xD8\xFF\xE0 jpeg de " . $m[1], 'encabezados' => [], 'error' => null];
    }
    $api = substr($url, strrpos($url, '/') + 1);
    $d = json_decode((string)$cuerpo, true) ?: [];
    $s['llamadas'][] = ['metodo' => $api, 'datos' => $d];
    switch ($api) {
        case 'getMe': return $ok(['id' => 42, 'is_bot' => true, 'first_name' => 'Inventario', 'username' => 'bot_prueba']);
        case 'sendMessage': $s['enviados'][] = $d; return $ok(['message_id' => count($s['enviados'])]);
        case 'answerCallbackQuery': return $ok(true);
        case 'getFile': return $ok(['file_id' => $d['file_id'], 'file_size' => 1234, 'file_path' => 'photos/' . $d['file_id'] . '.jpg']);
        case 'setWebhook': $s['webhook'] = (string)$d['url']; $s['set_webhook'] = $d; return $ok(true);
        case 'deleteWebhook': $s['webhook'] = ''; return $ok(true);
        case 'getWebhookInfo': return $ok(['url' => $s['webhook'], 'pending_update_count' => 0]);
    }
    return ['http' => 404, 'cuerpo' => json_encode(['ok' => false, 'description' => "Not Found: $api"]), 'encabezados' => [], 'error' => null];
}

/** Manda un update al receptor como lo haría Telegram. Regresa el código HTTP. */
function tgf_update(array $u, ?string $secreto = TG_FALSO_SECRETO): int
{
    $u = ['update_id' => ++$GLOBALS['tg_falso']['update']] + $u;
    return recibir_webhook_telegram($secreto, json_encode($u));
}

function tgf_msg(int $chat, array $extra): array
{
    return ['message_id' => mt_rand(1, 99999), 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'first_name' => 'Persona', 'username' => "u$chat"], 'date' => time()] + $extra;
}

function tgf_texto(int $chat, string $texto): int
{
    return tgf_update(['message' => tgf_msg($chat, ['text' => $texto])]);
}

/** Foto normal: Telegram manda varios tamaños; el más grande al final. */
function tgf_foto(int $chat, string $file_id): int
{
    return tgf_update(['message' => tgf_msg($chat, ['photo' => [
        ['file_id' => "$file_id-chica", 'file_unique_id' => "u$file_id-c", 'width' => 90, 'height' => 120, 'file_size' => 1500],
        ['file_id' => $file_id, 'file_unique_id' => "u$file_id", 'width' => 960, 'height' => 1280, 'file_size' => 98000],
        ['file_id' => "$file_id-media", 'file_unique_id' => "u$file_id-m", 'width' => 320, 'height' => 427, 'file_size' => 20000],
    ]])]);
}

function tgf_boton(int $chat, string $data): int
{
    return tgf_update(['callback_query' => ['id' => 'cb' . mt_rand(1, 99999), 'from' => ['id' => $chat], 'data' => $data, 'message' => tgf_msg($chat, ['text' => '…'])]]);
}

/** Último mensaje que el bot le mandó a ese chat. */
function tgf_ultimo(int $chat): string
{
    foreach (array_reverse($GLOBALS['tg_falso']['enviados']) as $m) if ((string)$m['chat_id'] === (string)$chat) return (string)$m['text'];
    return '';
}

function tgf_mensajes(int $chat): array
{
    return array_values(array_map(fn($m) => (string)$m['text'], array_filter($GLOBALS['tg_falso']['enviados'], fn($m) => (string)$m['chat_id'] === (string)$chat)));
}
