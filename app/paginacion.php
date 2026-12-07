<?php
declare(strict_types=1);

const OPCIONES_POR_PAGINA = [15, 25, 50, 100];

/**
 * Cuántos renglones por página en la pantalla actual.
 * La elección (?por=25) se recuerda en la sesión por pantalla.
 */
function por_pagina(int $defecto = 15): int
{
    $pantalla = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'));
    if (isset($_GET['por'])) {
        $v = entero($_GET['por']);
        if (in_array($v, OPCIONES_POR_PAGINA, true)) {
            $_SESSION['por_pagina'][$pantalla] = $v;
            return $v;
        }
    }
    $v = (int)($_SESSION['por_pagina'][$pantalla] ?? 0);
    return in_array($v, OPCIONES_POR_PAGINA, true) ? $v : $defecto;
}

/**
 * Pagina una consulta. $sql_datos va SIN LIMIT; aquí se agrega.
 * Regresa: filas, total, pagina, paginas, por_pagina, desde, hasta.
 */
function paginar(string $sql_conteo, string $sql_datos, array $params, int $por_pagina = 15): array
{
    $por = por_pagina($por_pagina);
    $total = (int)valor($sql_conteo, $params);
    $paginas = max(1, (int)ceil($total / $por));
    $pagina = min($paginas, max(1, entero($_GET['pag'] ?? 1, 1)));
    $offset = ($pagina - 1) * $por;
    $filas = $total > 0 ? filas($sql_datos . ' LIMIT ' . (int)$por . ' OFFSET ' . (int)$offset, $params) : [];
    return [
        'filas' => $filas,
        'total' => $total,
        'pagina' => $pagina,
        'paginas' => $paginas,
        'por_pagina' => $por,
        'desde' => $filas ? $offset + 1 : 0,
        'hasta' => $offset + count($filas),
    ];
}

/** Igual que paginar(), pero sobre una lista que ya está en memoria (filtros que se calculan en PHP). */
function paginar_lista(array $todas, int $por_pagina = 15): array
{
    $por = por_pagina($por_pagina);
    $total = count($todas);
    $paginas = max(1, (int)ceil($total / $por));
    $pagina = min($paginas, max(1, entero($_GET['pag'] ?? 1, 1)));
    $offset = ($pagina - 1) * $por;
    $filas = array_slice(array_values($todas), $offset, $por);
    return [
        'filas' => $filas, 'total' => $total, 'pagina' => $pagina, 'paginas' => $paginas, 'por_pagina' => $por,
        'desde' => $filas ? $offset + 1 : 0, 'hasta' => $offset + count($filas),
    ];
}
