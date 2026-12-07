<?php
declare(strict_types=1);

/* ---------- Conteo físico · ?p=conteo (5.13) ----------
   ?p=conteo           elegir ubicación y ver los conteos (por aprobar primero)
   ?p=conteo&id=N      abierto: escanear y comparar; enviado: revisar y aprobar (admin); otros: consulta */

function pagina_conteo(string $metodo): void
{
    exigir('conteo');
    $u = usuario();
    if (!empty($_GET['id'])) { pantalla_conteo(entero($_GET['id']), $metodo); return; }

    if ($metodo === 'POST') {
        try {
            $id = iniciar_conteo(entero($_POST['ubicacion_id'] ?? 0), (int)$u['id']);
            redirigir('?p=conteo&id=' . $id);
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
            redirigir('?p=conteo');
        }
    }

    $estado = is_string($_GET['estado'] ?? null) && isset(ESTADOS_CONTEO[$_GET['estado']]) ? $_GET['estado'] : '';
    $w = $estado !== '' ? 'c.estado = ?' : '1=1';
    $par = $estado !== '' ? [$estado] : [];
    $pg = paginar(
        "SELECT COUNT(*) FROM conteos c WHERE $w",
        "SELECT c.*, ub.piso, ub.seccion, u.nombre creado_por_nombre, a.nombre aprobado_por_nombre,
                (SELECT COUNT(*) FROM conteo_partidas cp WHERE cp.conteo_id = c.id) productos,
                (SELECT COUNT(*) FROM conteo_partidas cp WHERE cp.conteo_id = c.id AND cp.sistema IS NOT NULL AND cp.contado <> cp.sistema) diferencias
           FROM conteos c JOIN ubicaciones ub ON ub.id = c.ubicacion_id JOIN usuarios u ON u.id = c.creado_por
           LEFT JOIN usuarios a ON a.id = c.aprobado_por
          WHERE $w ORDER BY FIELD(c.estado, 'enviado', 'abierto', 'aprobado', 'rechazado'), c.id DESC",
        $par, 25
    );
    vista('conteos', [
        'titulo' => 'Contar anaquel',
        'pg' => $pg,
        'ubicaciones' => lista_ubicaciones(),
        'abiertos' => filas("SELECT c.id, c.ubicacion_id FROM conteos c WHERE c.estado = 'abierto'"),
        'filtros' => [['nombre' => 'estado', 'etiqueta' => 'Estado', 'opciones' => ESTADOS_CONTEO]],
    ]);
}

function pantalla_conteo(int $id, string $metodo): void
{
    $c = conteo_por_id($id);
    if (!$c) {
        http_response_code(404);
        vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese conteo no existe.']);
        return;
    }
    $u = usuario();
    if ($metodo === 'POST') {
        $accion = (string)($_POST['accion'] ?? '');
        $nota = trim((string)($_POST['nota'] ?? ''));
        try {
            switch ($accion) {
                case 'enviar':
                    enviar_conteo($id, (int)$u['id'], $nota);
                    flash("Conteo #$id enviado. Queda pendiente hasta que un administrador lo apruebe.");
                    break;
                case 'rechazar':
                    rechazar_conteo($id, $u, $nota);
                    flash($c['estado'] === 'abierto' ? "Conteo #$id descartado." : "Conteo #$id rechazado: no se corrigió nada.");
                    break;
                case 'aprobar':
                    exigir('conteo_aprobar');
                    $r = aprobar_conteo($id, (array)($_POST['rechazar'] ?? []), $u);
                    flash("Conteo #$id aprobado: {$r['aplicadas']} corrección(es) registradas"
                        . ($r['rechazadas'] ? ", {$r['rechazadas']} renglón(es) rechazado(s)" : '')
                        . ($r['sin_diferencia'] ? ", {$r['sin_diferencia']} sin diferencia" : '') . '.');
                    break;
                default:
                    throw new RuntimeException('Acción no válida.');
            }
        } catch (Throwable $ex) {
            flash(mensaje_error($ex), 'error');
        }
        redirigir('?p=conteo&id=' . $id);
    }

    $renglones = renglones_conteo($c);
    // Después de cada escaneo la pantalla pide solo la tabla para refrescarla.
    if (($_GET['parcial'] ?? '') === '1') {
        header('Content-Type: text/html; charset=utf-8');
        parcial('conteo_tabla', ['c' => $c, 'renglones' => $renglones, 'aprobar' => false]);
        exit;
    }
    vista('conteo', [
        'titulo' => "Conteo #$id",
        'c' => $c,
        'renglones' => $renglones,
        'aprobar' => $c['estado'] === 'enviado' && puede('conteo_aprobar'),
        'puede_descartar' => $c['estado'] === 'abierto' && (puede('conteo_aprobar') || (int)$c['creado_por'] === (int)$u['id']),
    ]);
}

/**
 * POST ?p=api_conteo · conteo_id, producto_id, cantidad, modo (sumar|fijar)
 * Regresa lo contado del producto.
 */
function pagina_api_conteo(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    if (!puede('conteo')) json_respuesta(['error' => 'Tu rol no puede hacer conteos.'], 403);
    try {
        $pid = entero($_POST['producto_id'] ?? 0);
        $n = contar_producto(entero($_POST['conteo_id'] ?? 0), $pid, entero($_POST['cantidad'] ?? 1, 1), ($_POST['modo'] ?? '') === 'fijar');
        $p = producto($pid);
        json_respuesta(['ok' => true, 'contado' => $n, 'producto' => $p ? api_producto($p) : null]);
    } catch (Throwable $ex) {
        json_respuesta(['error' => mensaje_error($ex)], 422);
    }
}
