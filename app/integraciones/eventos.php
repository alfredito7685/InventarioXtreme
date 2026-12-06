<?php
declare(strict_types=1);

/* ---------- Bandeja de entrada (eventos_entrantes) ----------
   Todo lo que llega de afuera (notificaciones de ML, webhooks de Woo, órdenes que encuentra la
   reconciliación) se guarda tal cual y se responde de inmediato. procesar_eventos() lo toma después,
   con reintentos: 1 min, 5 min, 15 min, 1 h y 6 h; al sexto fallo queda en 'error' con botón Reintentar.
   La lógica de cada tema vive en su conector: se registra con registrar_procesador(). */

const ESPERAS_EVENTO_MIN = [1, 5, 15, 60, 360];
const MAX_INTENTOS_EVENTO = 6;

/**
 * Guarda un evento. $clave_extra distingue envíos distintos del mismo recurso (fecha de envío de ML,
 * X-WC-Webhook-Delivery-ID de Woo). Regresa el id, o null si ya existía (no se duplica).
 */
function guardar_evento(string $origen, ?int $cuenta_ml_id, ?int $tienda_woo_id, string $tema, string $recurso, string $cuerpo, string $clave_extra = ''): ?int
{
    $clave = hash('sha256', implode('|', [$origen, (int)$cuenta_ml_id, (int)$tienda_woo_id, $tema, $recurso, $clave_extra]));
    $st = q('INSERT IGNORE INTO eventos_entrantes (origen, cuenta_ml_id, tienda_woo_id, tema, recurso, clave_unica, cuerpo) VALUES (?,?,?,?,?,?,?)',
        [$origen, $cuenta_ml_id, $tienda_woo_id, mb_substr($tema, 0, 40), mb_substr($recurso, 0, 120), $clave, $cuerpo]);
    return $st->rowCount() ? (int)db()->lastInsertId() : null;
}

/**
 * Registra quién procesa un tema: $fn(array $evento) regresa 'hecho' o 'ignorado', o lanza una
 * excepción para reintentar. $origen 'ml' | 'woo'; $tema exacto o '*' para todos los de ese origen.
 */
function registrar_procesador(string $origen, string $tema, callable $fn): void
{
    $GLOBALS['__procesadores'][$origen][$tema] = $fn;
}

function procesador_de(string $origen, string $tema): ?callable
{
    $p = $GLOBALS['__procesadores'][$origen] ?? [];
    return $p[$tema] ?? $p['*'] ?? null;
}

/**
 * Procesa hasta $max eventos que ya tocan, uno por uno, hasta $segundos de tiempo.
 * Los que todavía no tienen procesador (el conector de esa etapa no está programado) se quedan
 * pendientes sin contar intento: nunca se pierde un evento.
 * Regresa ['hechos', 'ignorados', 'errores', 'sin_procesador'].
 */
function procesar_eventos(int $max = 50, float $segundos = 40.0): array
{
    $r = ['hechos' => 0, 'ignorados' => 0, 'errores' => 0, 'sin_procesador' => 0];
    $limite = microtime(true) + $segundos;
    // Un evento que se quedó "procesando" más de 10 minutos (el proceso murió) vuelve a la fila.
    q("UPDATE eventos_entrantes SET estado = 'pendiente' WHERE estado = 'procesando' AND siguiente_intento < NOW() - INTERVAL 10 MINUTE");
    $vistos = [];
    while (count($vistos) < $max && microtime(true) < $limite) {
        $e = tomar_evento(array_keys($vistos));
        if (!$e) break;
        $vistos[(int)$e['id']] = true;
        $fn = procesador_de($e['origen'], $e['tema']);
        if (!$fn) {
            q("UPDATE eventos_entrantes SET estado = 'pendiente', intentos = GREATEST(0, intentos - 1), siguiente_intento = NOW() + INTERVAL 5 MINUTE,
                                                  error = 'Todavía no hay procesador para este tema' WHERE id = ?", [$e['id']]);
            $r['sin_procesador']++;
            continue;
        }
        try {
            $res = $fn($e);
            $estado = $res === 'ignorado' ? 'ignorado' : 'hecho';
            q('UPDATE eventos_entrantes SET estado = ?, procesado = NOW(), error = NULL WHERE id = ?', [$estado, $e['id']]);
            $r[$estado === 'hecho' ? 'hechos' : 'ignorados']++;
        } catch (Throwable $ex) {
            if (db()->inTransaction()) db()->rollBack();
            fallo_evento($e, $ex instanceof PDOException ? 'Error de base de datos' : $ex->getMessage());
            if ($ex instanceof PDOException) error_log('Evento #' . $e['id'] . ': ' . $ex->getMessage());
            $r['errores']++;
        }
    }
    return $r;
}

/** Toma el siguiente evento pendiente y lo marca 'procesando' (sin que otro proceso lo tome). */
function tomar_evento(array $excluir): ?array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $sql = "SELECT * FROM eventos_entrantes WHERE estado = 'pendiente' AND siguiente_intento <= NOW()"
            . ($excluir ? ' AND id NOT IN (' . implode(',', array_map('intval', $excluir)) . ')' : '')
            . ' ORDER BY siguiente_intento, id LIMIT 1 FOR UPDATE';
        $e = fila($sql);
        if ($e) q("UPDATE eventos_entrantes SET estado = 'procesando', intentos = intentos + 1, siguiente_intento = NOW() WHERE id = ?", [$e['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    if ($e) $e['intentos'] = (int)$e['intentos'] + 1;
    return $e ?: null;
}

/** Programa el siguiente intento, o lo deja en 'error' al sexto. */
function fallo_evento(array $e, string $mensaje): void
{
    $n = (int)$e['intentos'];
    if ($n >= MAX_INTENTOS_EVENTO) {
        q("UPDATE eventos_entrantes SET estado = 'error', error = ? WHERE id = ?", [mb_substr($mensaje, 0, 500), $e['id']]);
        return;
    }
    $min = ESPERAS_EVENTO_MIN[min($n - 1, count(ESPERAS_EVENTO_MIN) - 1)];
    q("UPDATE eventos_entrantes SET estado = 'pendiente', error = ?, siguiente_intento = NOW() + INTERVAL ? MINUTE WHERE id = ?",
        [mb_substr($mensaje, 0, 500), $min, $e['id']]);
}

/** Botón "Reintentar" de Integraciones: vuelve a la fila con los intentos en cero. */
function reintentar_evento(int $id): bool
{
    return q("UPDATE eventos_entrantes SET estado = 'pendiente', intentos = 0, siguiente_intento = NOW() WHERE id = ? AND estado IN ('error','ignorado')", [$id])->rowCount() > 0;
}

/**
 * Lo llaman los receptores DESPUÉS de responder 200 (fastcgi_finish_request): procesa en ese momento
 * para que la venta entre en segundos. Usa el mismo candado que el cron; si el cron está corriendo,
 * no hace nada (el cron lo tomará en su vuelta).
 */
function procesar_al_recibir(): void
{
    try {
        if ((int)valor("SELECT GET_LOCK('inventario_cron_procesar_eventos', 0)") !== 1) return;
        try {
            procesar_eventos(5, 20.0);
            if (function_exists('sincronizar_stock')) sincronizar_stock((int)ajuste_app('stock_lote', 50), 15.0);
        } finally {
            valor("SELECT RELEASE_LOCK('inventario_cron_procesar_eventos')");
        }
    } catch (Throwable $ex) {
        error_log('procesar_al_recibir: ' . $ex->getMessage());
    }
}
