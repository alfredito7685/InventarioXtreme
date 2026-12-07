<?php
declare(strict_types=1);

/* ---------- Mercado Libre: despacho (Fase B, migración 010) ----------
   - Imprimir guías: GET /shipment_labels?shipment_ids=…&response_type=pdf|zpl2, hasta 50 envíos por llamada
     y por cuenta (cada guía se pide con el token de su cuenta). Varias cuentas o lotes → un ZIP.
   - Urgencia: la hora máxima de despacho (fecha_limite_despacho) sale de /shipments/{id}/sla (ml_ventas.php).
   - Atrasos: ml_revisar_atrasos() avisa cuando a un pedido le falta poco para su hora y, si ya pasó, lee
     /shipments/{id}/delays y lo deja anotado en la venta. */

const ML_GUIAS_POR_LLAMADA = 50;
const LOGISTICAS_GUIA = ['' => 'Todas', 'cross_docking' => 'Colecta', 'drop_off' => 'Punto de entrega', 'xd_drop_off' => 'Punto de entrega (XD)', 'self_service' => 'Flex'];

/**
 * Pedidos de ML con guía lista para imprimir: no Full, sin entregar ni cancelar, envío ready_to_ship.
 * $f: cuenta (id|0), logistica ('' = todas), solo_nuevas (bool: las que nunca se imprimieron).
 */
function ventas_con_guia(array $f, int $limite = 500): array
{
    $w = ["v.cuenta_ml_id IS NOT NULL", "v.ml_shipment_id IS NOT NULL", "v.es_full = 0", "v.estado IN ('pendiente_surtir','surtida','empacada')",
          "v.ml_envio_estado = 'ready_to_ship'"];
    $par = [];
    if (!empty($f['cuenta'])) { $w[] = 'v.cuenta_ml_id = ?'; $par[] = (int)$f['cuenta']; }
    if (($f['logistica'] ?? '') !== '') { $w[] = 'v.logistica = ?'; $par[] = (string)$f['logistica']; }
    // Una venta con varios envíos (split, 012) se revisa por envío más abajo.
    if (!empty($f['solo_nuevas'])) $w[] = "((v.guia_impresa IS NULL AND COALESCE(v.ml_envio_subestado, '') <> 'printed') OR EXISTS (SELECT 1 FROM ventas_envios_ml e WHERE e.venta_id = v.id))";
    $ventas = filas('SELECT v.id, v.folio, v.numero_venta, v.cuenta_ml_id, v.ml_shipment_id, v.logistica, v.estado, v.fecha_limite_despacho,
                         v.ml_envio_subestado, v.guia_impresa, c.alias cuenta
                    FROM ventas v JOIN cuentas_ml c ON c.id = v.cuenta_ml_id
                   WHERE ' . implode(' AND ', $w) . ' ORDER BY v.fecha_limite_despacho IS NULL, v.fecha_limite_despacho, v.id LIMIT ' . max(1, $limite), $par);
    return ml_guias_por_envio($ventas, !empty($f['solo_nuevas']));
}

/** Una venta dividida (varios envíos) se vuelve un renglón por cada envío listo para imprimir: una venta, dos guías. */
function ml_guias_por_envio(array $ventas, bool $solo_nuevas): array
{
    $envios = [];
    $divididas = [];
    if ($ventas) {
        foreach (filas('SELECT * FROM ventas_envios_ml WHERE venta_id IN (' . implode(',', array_map(fn($v) => (int)$v['id'], $ventas)) . ') ORDER BY creado, ml_shipment_id') as $e) {
            $divididas[(int)$e['venta_id']] = true;
            if ($e['estado'] === 'ready_to_ship') $envios[(int)$e['venta_id']][] = $e;
        }
    }
    $out = [];
    foreach ($ventas as $v) {
        $id = (int)$v['id'];
        if (!isset($divididas[$id])) { $out[] = $v; continue; }   // venta normal
        if (!isset($envios[$id])) continue;
        $n = count($envios[$id]);
        foreach ($envios[$id] as $i => $e) {
            if ($solo_nuevas && ($e['guia_impresa'] || $e['subestado'] === 'printed')) continue;
            $out[] = ['ml_shipment_id' => $e['ml_shipment_id'], 'ml_envio_subestado' => $e['subestado'], 'guia_impresa' => $e['guia_impresa'],
                      'fecha_limite_despacho' => $e['fecha_limite_despacho'] ?? $v['fecha_limite_despacho'], 'envio_n' => ($i + 1) . " de $n"] + $v;
        }
    }
    return $out;
}

/**
 * Descarga las guías de esas ventas. Regresa ['nombre', 'tipo', 'contenido', 'impresas' => [venta_id…], 'errores' => [texto…]].
 * Un solo archivo si todo cupo en una llamada; si no, un ZIP con un archivo por cuenta y lote.
 */
function ml_descargar_guias(array $ventas, string $formato): array
{
    $formato = $formato === 'zpl2' ? 'zpl2' : 'pdf';
    $por_cuenta = [];
    foreach ($ventas as $v) $por_cuenta[(int)$v['cuenta_ml_id']][] = $v;
    $archivos = [];
    $impresas = [];
    $envios = [];
    $errores = [];
    foreach ($por_cuenta as $cid => $lista) {
        $alias = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$lista[0]['cuenta']);
        foreach (array_chunk($lista, ML_GUIAS_POR_LLAMADA) as $i => $lote) {
            $ids = implode(',', array_map(fn($v) => (string)$v['ml_shipment_id'], $lote));
            $r = ml_api($cid, 'GET', '/shipment_labels?' . http_build_query(['shipment_ids' => $ids, 'response_type' => $formato]));
            if ($r['http'] !== 200 || ($r['cuerpo'] ?? '') === '') {
                $errores[] = 'Cuenta ' . $lista[0]['cuenta'] . ': ' . (ml_error_de($r) ?? 'Mercado Libre no regresó las guías');
                continue;
            }
            $cuerpo = (string)$r['cuerpo'];
            $ext = str_starts_with($cuerpo, '%PDF') ? 'pdf' : (str_starts_with($cuerpo, 'PK') ? 'zip' : ($formato === 'zpl2' ? 'txt' : 'pdf'));
            $archivos["guias-$alias-" . ($i + 1) . ".$ext"] = $cuerpo;
            foreach ($lote as $v) { $impresas[] = (int)$v['id']; $envios[] = (string)$v['ml_shipment_id']; }
        }
    }
    if (!$archivos) return ['nombre' => null, 'tipo' => null, 'contenido' => null, 'impresas' => [], 'errores' => $errores ?: ['No hay guías que imprimir.']];
    if (count($archivos) === 1) {
        $nombre = array_key_first($archivos);
        $ext = pathinfo($nombre, PATHINFO_EXTENSION);
        $tipo = ['pdf' => 'application/pdf', 'zip' => 'application/zip', 'txt' => 'text/plain; charset=utf-8'][$ext];
        return ['nombre' => $nombre, 'tipo' => $tipo, 'contenido' => $archivos[$nombre], 'impresas' => $impresas, 'envios' => $envios, 'errores' => $errores];
    }
    if (!class_exists('ZipArchive')) throw new RuntimeException('Hay guías de varias cuentas y el servidor no tiene ZipArchive: filtra por una cuenta.');
    $tmp = tempnam(sys_get_temp_dir(), 'guias');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    foreach ($archivos as $n => $c) $zip->addFromString($n, $c);
    $zip->close();
    $contenido = (string)file_get_contents($tmp);
    @unlink($tmp);
    return ['nombre' => 'guias-' . date('Ymd-Hi') . '.zip', 'tipo' => 'application/zip', 'contenido' => $contenido, 'impresas' => $impresas, 'envios' => $envios, 'errores' => $errores];
}

/** Marca las guías como impresas (para "solo las nuevas" y la reimpresión); en ventas divididas, cada envío. */
function marcar_guias_impresas(array $venta_ids, array $usuario, array $envios = []): void
{
    $ids = array_values(array_unique(array_map('intval', $venta_ids)));
    if (!$ids) return;
    q('UPDATE ventas SET guia_impresa = NOW() WHERE id IN (' . implode(',', $ids) . ')');
    $env = array_values(array_unique(array_filter(array_map('strval', $envios), fn($x) => preg_match('/^\d+$/', $x))));
    if ($env) q('UPDATE ventas_envios_ml SET guia_impresa = NOW() WHERE venta_id IN (' . implode(',', $ids) . ') AND ml_shipment_id IN (' . implode(',', $env) . ')');
    bitacora('venta', $usuario['nombre'] . ' imprimió ' . count($ids) . (count($ids) === 1 ? ' guía' : ' guías') . ' de Mercado Libre', null, null);
}

/** "Sale hoy 14:00", "Sale mañana 10:00", "Sale lun 08/12 10:00" o "Atrasado desde 14:00". */
function texto_despacho(?string $fecha): ?string
{
    if (!$fecha) return null;
    $t = strtotime($fecha);
    $hora = date('H:i', $t);
    if ($t < time()) return 'Atrasado desde ' . (date('Y-m-d', $t) === date('Y-m-d') ? $hora : date('d/m', $t) . " $hora");
    if (date('Y-m-d', $t) === date('Y-m-d')) return "Sale hoy $hora";
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('+1 day'))) return "Sale mañana $hora";
    $dias = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    return 'Sale ' . $dias[(int)date('w', $t)] . ' ' . date('d/m', $t) . " $hora";
}

/**
 * Avisos de despacho (cron cada 15 minutos):
 *   - le faltan menos de ml_aviso_atraso_min minutos y sigue en bodega → aviso urgente (una vez por venta y hora);
 *   - ya pasó su hora → lee /shipments/{id}/delays, lo anota en la venta y avisa (una vez por venta).
 */
function ml_revisar_atrasos(float $segundos = 20.0): array
{
    $r = ['por_vencer' => 0, 'atrasados' => 0];
    $limite = microtime(true) + $segundos;
    $min = max(15, (int)ajuste_app('ml_aviso_atraso_min', 60));
    $etapa = ['pendiente_surtir' => 'por surtir', 'surtida' => 'por empacar', 'empacada' => 'por entregar'];
    $ventas = filas("SELECT id, folio, numero_venta, cuenta_ml_id, ml_shipment_id, estado, fecha_limite_despacho, ml_atraso FROM ventas
                      WHERE cuenta_ml_id IS NOT NULL AND es_full = 0 AND estado IN ('pendiente_surtir','surtida','empacada')
                        AND fecha_limite_despacho IS NOT NULL AND fecha_limite_despacho < NOW() + INTERVAL ? MINUTE
                      ORDER BY fecha_limite_despacho LIMIT 200", [$min]);
    foreach ($ventas as $v) {
        if (microtime(true) > $limite) break;
        $hora = date('H:i', strtotime($v['fecha_limite_despacho']));
        if (strtotime($v['fecha_limite_despacho']) > time()) {
            if (crear_aviso('despacho_por_vencer', "venta:{$v['id']}:{$v['fecha_limite_despacho']}",
                "El pedido {$v['folio']} (ML {$v['numero_venta']}) debe salir antes de las $hora y sigue {$etapa[$v['estado']]}.", true, (int)$v['id'], (int)$v['cuenta_ml_id'])) $r['por_vencer']++;
            continue;
        }
        $detalle = $v['ml_atraso'];
        if ($detalle === null && $v['ml_shipment_id']) {
            $d = ml_api((int)$v['cuenta_ml_id'], 'GET', '/shipments/' . rawurlencode((string)$v['ml_shipment_id']) . '/delays');
            $detalle = $d['http'] === 200 && is_array($d['datos']) ? ml_texto_atraso($d['datos']) : 'Pasó la hora de despacho';
            q('UPDATE ventas SET ml_atraso = ? WHERE id = ?', [mb_substr($detalle, 0, 255), (int)$v['id']]);
        }
        if (crear_aviso('despacho_atrasado', "venta:{$v['id']}",
            "El pedido {$v['folio']} (ML {$v['numero_venta']}) se pasó de su hora de despacho ($hora) y sigue {$etapa[$v['estado']]}. $detalle. Los atrasos bajan la reputación de la cuenta.",
            true, (int)$v['id'], (int)$v['cuenta_ml_id'])) $r['atrasados']++;
    }
    return $r;
}

/** Texto corto de /shipments/{id}/delays. CONFIRMAR la forma con un envío atrasado real. */
function ml_texto_atraso(array $d): string
{
    $lista = isset($d['delays']) ? (array)$d['delays'] : ($d && array_keys($d) === range(0, count($d) - 1) ? $d : [$d]);
    $partes = [];
    foreach ($lista as $x) {
        if (!is_array($x)) continue;
        $tipo = (string)($x['type'] ?? $x['delay_type'] ?? $x['id'] ?? '');
        if ($tipo !== '') $partes[] = str_replace('_', ' ', $tipo);
    }
    return $partes ? 'Mercado Libre lo marca como: ' . implode(', ', array_unique($partes)) : 'Pasó la hora de despacho';
}
