<?php
// Pruebas 69 a 72: líneas y marcas (011). La línea vive en la marca (catalogo.padre_id); el producto solo guarda marca_id.
declare(strict_types=1);

/** Ids de los productos que da la lista de Productos con estos filtros (?linea=, ?q=…). */
function ids_lista_productos(array $get): array
{
    $_GET = $get;
    [$where, $par] = filtros_inventario();
    $_GET = [];
    return array_map('intval', array_column(filas('SELECT p.id FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $where ORDER BY p.id", $par), 'id'));
}

prueba('69 · Líneas: la misma marca en dos líneas, sin duplicar sin línea, mover de línea y validar línea y marca al guardar', function () {
    como('admin');
    $pistolas = agregar_a_catalogo('linea', 'pistolas')['id'];
    $rifles = agregar_a_catalogo('linea', 'Rifles')['id'];
    $m1 = agregar_a_catalogo('marca', 'Crosman', $pistolas);
    $m2 = agregar_a_catalogo('marca', 'CROSMAN', $rifles);
    afirmar($m1['id'] !== $m2['id'] && $m2['nuevo'], 'La misma marca en otra línea es otra marca');
    igual($m1['id'], agregar_a_catalogo('marca', 'crosman', $pistolas)['id'], 'En la misma línea no se duplica');
    $suelta = agregar_a_catalogo('marca', 'Gamo');
    igual($suelta['id'], agregar_a_catalogo('marca', 'GAMO')['id'], 'Sin línea tampoco se duplica (la llave única no cubre NULL)');
    igual(1, (int)valor("SELECT COUNT(*) FROM catalogo WHERE grupo = 'marca' AND valor = 'GAMO'"), 'Una sola GAMO');
    falla(fn() => agregar_a_catalogo('marca', 'X', $m1['id']), 'El padre debe ser una línea', 'línea');

    falla(fn() => mover_marca_de_linea($m2['id'], $pistolas), 'No se mueve si choca con otra igual', 'Ya existe');
    mover_marca_de_linea($suelta['id'], $rifles);
    igual($rifles, (int)valor('SELECT padre_id FROM catalogo WHERE id = ?', [$suelta['id']]), 'GAMO quedó en Rifles');
    igual('RIFLES', linea_de_marca($suelta['id']), 'La línea sale de la marca');
    mover_marca_de_linea($suelta['id'], null);
    igual(null, linea_de_marca($suelta['id']), 'Se puede dejar sin línea');

    $base = ['nombre' => 'Pistola X', 'sku' => 'PX1'];
    $d = datos_producto_de_formulario($base + ['linea_id' => $pistolas, 'marca_id' => $m1['id']], null);
    igual($m1['id'], $d['marca_id'], 'Línea y marca coinciden');
    afirmar(!array_key_exists('linea_id', $d), 'El producto no guarda la línea');
    falla(fn() => datos_producto_de_formulario($base + ['linea_id' => $pistolas, 'marca_id' => $m2['id']], null), 'Marca de otra línea', 'no es de la línea');
    falla(fn() => datos_producto_de_formulario($base + ['linea_id' => $pistolas], null), 'Línea sin marca', 'Elige la marca');
});

prueba('70 · Productos: filtro por línea (y "sin línea"), búsqueda por el nombre de la línea y descripción', function () {
    como('admin');
    $pistolas = agregar_a_catalogo('linea', 'Pistolas')['id'];
    $mp = agregar_a_catalogo('marca', 'Crosman', $pistolas)['id'];
    $ms = agregar_a_catalogo('marca', 'Gamo')['id'];
    $a = producto_prueba('L1'); q('UPDATE productos SET marca_id = ? WHERE id = ?', [$mp, $a]);
    $b = producto_prueba('L2'); q('UPDATE productos SET marca_id = ? WHERE id = ?', [$ms, $b]);
    $c = producto_prueba('L3');
    igual([$a], ids_lista_productos(['linea' => (string)$pistolas]), 'Por línea');
    igual([$b, $c], ids_lista_productos(['linea' => 'sin']), 'Sin línea (marca sin línea o sin marca)');
    igual([$a], ids_lista_productos(['q' => 'pistol']), 'La búsqueda encuentra la línea');
    igual([$a], ids_lista_productos(['linea' => (string)$pistolas, 'marca' => (string)$mp]), 'Línea y marca juntas');
    igual('PISTOLAS', producto($a)['linea'], 'producto() trae la línea');
    afirmar(str_contains(descripcion_producto(producto($a)), 'PISTOLAS'), 'La descripción la muestra');
    igual([$a], array_map('intval', array_column(buscar_productos('pistolas', 10), 'id')), 'buscar_productos también');
});

prueba('71 · Alertas con alcance de línea: aplican a todas sus marcas y a nada más', function () {
    como('admin');
    $l = agregar_a_catalogo('linea', 'Pistolas')['id'];
    $m1 = agregar_a_catalogo('marca', 'Crosman', $l)['id'];
    $m2 = agregar_a_catalogo('marca', 'Umarex', $l)['id'];
    $m3 = agregar_a_catalogo('marca', 'Gamo')['id'];
    $ids = [];
    foreach ([$m1, $m2, $m3] as $i => $m) {
        $ids[$i] = producto_prueba("AL$i", 5);
        q('UPDATE productos SET marca_id = ? WHERE id = ?', [$m, $ids[$i]]);
    }
    $regla = ['alcance' => 'linea', 'alcance_valor' => 'pistolas'];
    igual([true, true, false], array_map(fn($id) => regla_aplica($regla, producto($id)), $ids), 'regla_aplica');
    [$sql, $par] = sql_alcance($regla);
    igual([$ids[0], $ids[1]], array_map('intval', array_column(filas("SELECT p.id FROM productos p WHERE 1 $sql ORDER BY p.id", $par), 'id')), 'sql_alcance');
});

prueba('72 · API e importación: el producto trae línea y marca, ?linea= filtra y el CSV crea y liga línea y marca', function () {
    $admin = como('admin');
    $llave = crear_llave_api('Líneas', ['consultar'], $admin);
    $l = agregar_a_catalogo('linea', 'Pistolas')['id'];
    $m = agregar_a_catalogo('marca', 'Crosman', $l)['id'];
    $a = producto_prueba('API-L1'); q('UPDATE productos SET marca_id = ? WHERE id = ?', [$m, $a]);
    $b = producto_prueba('API-L2');
    [$h, $r] = llamar_api($llave, 'GET', "productos/$a");
    igual(200, $h, 'Ficha');
    igual(['PISTOLAS', 'CROSMAN'], [$r['producto']['linea'] ?? $r['linea'] ?? null, $r['producto']['marca'] ?? $r['marca'] ?? null], 'Ficha con línea y marca');
    [, $r] = llamar_api($llave, 'GET', 'productos', [], ['linea' => (string)$l]);
    igual([$a], array_column($r['productos'], 'id'), 'Filtro por id de línea');
    igual('PISTOLAS', $r['productos'][0]['linea'], 'La lista trae la línea');
    [, $r] = llamar_api($llave, 'GET', 'productos', [], ['linea' => 'pistolas']);
    igual([$a], array_column($r['productos'], 'id'), 'Filtro por nombre de línea');
    [, $r] = llamar_api($llave, 'GET', 'productos', [], ['linea' => 'sin']);
    igual([$b], array_column($r['productos'], 'id'), 'Sin línea');
    igual(404, llamar_api($llave, 'GET', 'productos', [], ['linea' => 'NO EXISTE'])[0], 'Línea inexistente');

    // Importación: línea nueva + marca nueva; marca existente en una sola línea sin columna de línea; misma marca en otra línea.
    como('admin');
    $csv = tempnam(sys_get_temp_dir(), 'lin');
    file_put_contents($csv, "Linea,Marca,Modelo,SKU\nRifles,Gamo,Rifle 1,IMP-1\n,Crosman,Pistola 2,IMP-2\nRifles,Crosman,Rifle 3,IMP-3\nRifles,,Sin marca,IMP-4\n");
    try {
        $res = importar_csv($csv, false, 1);
    } finally {
        unlink($csv);
    }
    igual(4, $res['nuevos'], 'Cuatro productos');
    $rifles = (int)valor("SELECT id FROM catalogo WHERE grupo = 'linea' AND valor = 'RIFLES'");
    afirmar($rifles > 0, 'Creó la línea');
    $linea_de = fn($sku) => producto((int)valor('SELECT id FROM productos WHERE sku = ?', [$sku]));
    igual(['RIFLES', 'GAMO'], [$linea_de('IMP-1')['linea'], $linea_de('IMP-1')['marca']], 'Marca nueva dentro de la línea nueva');
    igual($m, (int)$linea_de('IMP-2')['marca_id'], 'Sin línea en el archivo: usa la CROSMAN que ya existe');
    igual(['RIFLES', 'CROSMAN'], [$linea_de('IMP-3')['linea'], $linea_de('IMP-3')['marca']], 'CROSMAN de Rifles es otra marca');
    igual(2, (int)valor("SELECT COUNT(*) FROM catalogo WHERE grupo = 'marca' AND valor = 'CROSMAN'"), 'Dos CROSMAN, una por línea');
    igual(null, $linea_de('IMP-4')['marca_id'], 'Línea sin marca no se aplica');
    afirmar((bool)array_filter($res['avisos'], fn($x) => str_contains($x, 'sin marca')), 'Y lo avisa');

    // Segunda importación sin columna de línea: CROSMAN ya está en dos líneas.
    $csv = tempnam(sys_get_temp_dir(), 'lin');
    file_put_contents($csv, "Marca,Modelo,SKU\nCrosman,Rifle 3 bis,IMP-3\nCrosman,Nuevo,IMP-5\nGamo,Rifle 6,IMP-6\nDaisy,Nueva marca,IMP-7\n");
    try {
        $res = importar_csv($csv, false, 1);
    } finally {
        unlink($csv);
    }
    igual(['RIFLES', 'CROSMAN'], [$linea_de('IMP-3')['linea'], $linea_de('IMP-3')['marca']], 'El producto que ya existe se queda con su CROSMAN');
    igual(null, $linea_de('IMP-5')['marca_id'], 'Producto nuevo con marca en varias líneas: no se adivina');
    afirmar((bool)array_filter($res['avisos'], fn($x) => str_contains($x, 'varias líneas')), 'Y avisa que falta la línea');
    igual(2, (int)valor("SELECT COUNT(*) FROM catalogo WHERE grupo = 'marca' AND valor = 'CROSMAN'"), 'No creó otra CROSMAN');
    igual('RIFLES', $linea_de('IMP-6')['linea'], 'GAMO solo existe en Rifles: se usa esa');
    igual(['DAISY', null], [$linea_de('IMP-7')['marca'], $linea_de('IMP-7')['linea']], 'Marca nueva sin línea');
});
