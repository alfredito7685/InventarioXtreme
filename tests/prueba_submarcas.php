<?php
// Pruebas 69 a 72: marcas y submarcas (011). La submarca apunta a su marca (catalogo.padre_id);
// el producto guarda marca_id y, si tiene, submarca_id, siempre cuadrados.
declare(strict_types=1);

/** Ids de los productos que da la lista de Productos con estos filtros (?marca=, ?submarca=, ?q=…). */
function ids_lista_productos(array $get): array
{
    $_GET = $get;
    [$where, $par] = filtros_inventario();
    $_GET = [];
    return array_map('intval', array_column(filas('SELECT p.id FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $where ORDER BY p.id", $par), 'id'));
}

/** Producto de prueba con marca y submarca. */
function producto_marca_prueba(string $sku, ?int $marca, ?int $submarca = null): int
{
    $id = producto_prueba($sku, 5);
    q('UPDATE productos SET marca_id = ?, submarca_id = ? WHERE id = ?', [$marca, $submarca, $id]);
    return $id;
}

prueba('69 · Submarcas: misma submarca en dos marcas, sin duplicar marcas, mover de marca y validar marca y submarca al guardar', function () {
    como('admin');
    $umarex = agregar_a_catalogo('marca', 'Umarex')['id'];
    $crosman = agregar_a_catalogo('marca', 'CROSMAN')['id'];
    igual($umarex, agregar_a_catalogo('marca', 'umarex')['id'], 'La marca no se duplica (la llave única no cubre el padre NULL)');
    $w1 = agregar_a_catalogo('submarca', 'Walther', $umarex);
    $w2 = agregar_a_catalogo('submarca', 'WALTHER', $crosman);
    afirmar($w1['id'] !== $w2['id'] && $w2['nuevo'], 'La misma submarca en otra marca es otra submarca');
    igual($w1['id'], agregar_a_catalogo('submarca', 'walther', $umarex)['id'], 'En la misma marca no se duplica');
    falla(fn() => agregar_a_catalogo('submarca', 'Colt'), 'Una submarca sin marca', 'Elige primero la marca');
    falla(fn() => agregar_a_catalogo('submarca', 'Colt', $w1['id']), 'El padre debe ser una marca', 'no existe');
    igual(null, agregar_a_catalogo('marca', 'Daisy', $umarex)['padre_id'], 'Una marca nunca tiene padre');

    // Formulario: la submarca debe ser de la marca; si solo viene la submarca, la marca sale de ella.
    $base = ['nombre' => 'Pistola X', 'sku' => 'PX1'];
    $d = datos_producto_de_formulario($base + ['marca_id' => $umarex, 'submarca_id' => $w1['id']], null);
    igual([$umarex, $w1['id']], [$d['marca_id'], $d['submarca_id']], 'Marca y submarca coinciden');
    $d = datos_producto_de_formulario($base + ['submarca_id' => $w2['id']], null);
    igual([$crosman, $w2['id']], [$d['marca_id'], $d['submarca_id']], 'Solo submarca: la marca sale de ella');
    $d = datos_producto_de_formulario($base + ['marca_id' => $umarex], null);
    igual([$umarex, null], [$d['marca_id'], $d['submarca_id']], 'La submarca es opcional');
    falla(fn() => datos_producto_de_formulario($base + ['marca_id' => $umarex, 'submarca_id' => $w2['id']], null), 'Submarca de otra marca', 'no es de la marca');

    // Alta y edición guardan la submarca; cambiar de marca sin mandar submarca la quita.
    $id = alta_producto(datos_producto_de_formulario($base + ['marca_id' => $umarex, 'submarca_id' => $w1['id']], null), ['upc' => '', 'otros' => [], 'interno' => false, 'compartir' => false]);
    igual(['UMAREX', 'WALTHER'], [producto($id)['marca'], producto($id)['submarca']], 'Alta con submarca');
    $d = datos_producto_de_formulario($base + ['marca_id' => $umarex, 'submarca_id' => $w1['id']], producto($id));
    unset($d['submarca_id']);   // como la API o el CSV: no mandan la submarca
    editar_producto(producto($id), ['marca_id' => $crosman] + $d);
    igual([$crosman, null], [(int)producto($id)['marca_id'], producto($id)['submarca_id']], 'Otra marca sin submarca: se quita la anterior');

    // Mover una submarca de marca se lleva a sus productos.
    $colt = agregar_a_catalogo('submarca', 'Colt', $umarex)['id'];
    $a = producto_marca_prueba('MV1', $umarex, $colt);
    falla(fn() => mover_submarca($w1['id'], $crosman), 'No se mueve si choca con otra igual', 'ya tiene');
    mover_submarca($colt, $crosman);
    igual([$crosman, $colt], [(int)producto($a)['marca_id'], (int)producto($a)['submarca_id']], 'El producto se fue con su submarca');
    igual($crosman, (int)valor('SELECT padre_id FROM catalogo WHERE id = ?', [$colt]), 'COLT quedó en CROSMAN');
});

prueba('70 · Productos: filtros Marca y Submarca (y "sin submarca"), búsqueda por submarca y descripción', function () {
    como('admin');
    $umarex = agregar_a_catalogo('marca', 'Umarex')['id'];
    $walther = agregar_a_catalogo('submarca', 'Walther', $umarex)['id'];
    $a = producto_marca_prueba('S1', $umarex, $walther);
    $b = producto_marca_prueba('S2', $umarex);
    $c = producto_marca_prueba('S3', null);
    igual([$a, $b], ids_lista_productos(['marca' => (string)$umarex]), 'Por marca: con y sin submarca');
    igual([$a], ids_lista_productos(['submarca' => (string)$walther]), 'Por submarca');
    igual([$b], ids_lista_productos(['marca' => (string)$umarex, 'submarca' => 'sin']), 'Marca sin submarca');
    igual([$a], ids_lista_productos(['q' => 'walth']), 'La búsqueda encuentra la submarca');
    igual([$a], array_map('intval', array_column(buscar_productos('walther', 10), 'id')), 'buscar_productos también');
    igual('UMAREX · WALTHER', descripcion_producto(producto($a)), 'La descripción la muestra');
    igual('UMAREX · WALTHER', texto_marca(producto($a)['marca'], producto($a)['submarca']), 'Columna Marca · Submarca');
    igual('UMAREX', texto_marca(producto($b)['marca'], producto($b)['submarca']), 'Sin submarca, solo la marca');
    igual([$c], ids_lista_productos(['q' => 'Producto S3']), 'Un producto sin marca sigue saliendo');
});

prueba('71 · API: el producto trae marca y submarca; ?marca= y ?submarca= filtran; cambiar la marca por PATCH quita la submarca', function () {
    $admin = como('admin');
    $llave = crear_llave_api('Submarcas', ['consultar', 'productos'], $admin);
    $umarex = agregar_a_catalogo('marca', 'Umarex')['id'];
    $crosman = agregar_a_catalogo('marca', 'Crosman')['id'];
    $walther = agregar_a_catalogo('submarca', 'Walther', $umarex)['id'];
    $a = producto_marca_prueba('API-S1', $umarex, $walther);
    $b = producto_marca_prueba('API-S2', $umarex);
    [$h, $r] = llamar_api($llave, 'GET', "productos/$a");
    igual(200, $h, 'Ficha');
    $prod = $r['producto'] ?? $r;
    igual(['UMAREX', 'WALTHER'], [$prod['marca'], $prod['submarca']], 'Ficha con marca y submarca');
    [, $r] = llamar_api($llave, 'GET', 'productos', [], ['marca' => 'umarex']);
    igual([$a, $b], array_column($r['productos'], 'id'), 'Filtro por nombre de marca');
    [, $r] = llamar_api($llave, 'GET', 'productos', [], ['submarca' => (string)$walther]);
    igual([$a], array_column($r['productos'], 'id'), 'Filtro por id de submarca');
    igual(404, llamar_api($llave, 'GET', 'productos', [], ['submarca' => 'NO EXISTE'])[0], 'Submarca inexistente');
    [$h] = llamar_api($llave, 'PATCH', "productos/$a", ['nombre' => 'Renombrado']);
    igual([200, $walther], [$h, (int)producto($a)['submarca_id']], 'Un PATCH sin marca conserva la submarca');
    [$h] = llamar_api($llave, 'PATCH', "productos/$a", ['marca_id' => $crosman]);
    igual([200, $crosman, null], [$h, (int)producto($a)['marca_id'], producto($a)['submarca_id']], 'Otra marca: la submarca se quita');
    igual(422, llamar_api($llave, 'PATCH', "productos/$a", ['submarca_id' => $walther])[0], 'Submarca que no es de su marca');
});

prueba('72 · Importar CSV: crea marca y submarca y las liga; sin marca en la fila usa la del producto; otra marca quita la submarca', function () {
    como('admin');
    $importar = function (string $contenido): array {
        $csv = tempnam(sys_get_temp_dir(), 'sub');
        file_put_contents($csv, $contenido);
        try { return importar_csv($csv, false, 1); } finally { unlink($csv); }
    };
    $res = $importar("Marca,Submarca,Modelo,SKU\nUmarex,Walther,P1,IMP-1\nCrosman,Walther,P2,IMP-2\nDaisy,,P3,IMP-3\n,Colt,P4,IMP-4\n");
    igual(4, $res['nuevos'], 'Cuatro productos');
    $prod = fn($sku) => producto((int)valor('SELECT id FROM productos WHERE sku = ?', [$sku]));
    igual(['UMAREX', 'WALTHER'], [$prod('IMP-1')['marca'], $prod('IMP-1')['submarca']], 'Marca y submarca nuevas, ligadas');
    igual(['CROSMAN', 'WALTHER'], [$prod('IMP-2')['marca'], $prod('IMP-2')['submarca']], 'WALTHER también en CROSMAN');
    igual(2, (int)valor("SELECT COUNT(*) FROM catalogo WHERE grupo = 'submarca' AND valor = 'WALTHER'"), 'Dos WALTHER, una por marca');
    igual(['DAISY', null], [$prod('IMP-3')['marca'], $prod('IMP-3')['submarca']], 'Sin submarca');
    igual([null, null], [$prod('IMP-4')['marca_id'], $prod('IMP-4')['submarca_id']], 'Submarca sin marca no se aplica');
    afirmar((bool)array_filter($res['avisos'], fn($x) => str_contains($x, 'sin marca')), 'Y lo avisa');

    $res = $importar("Marca,Submarca,Modelo,SKU\n,Colt,P1,IMP-1\nDaisy,,P2,IMP-2\nUmarex,,P1b,IMP-1\n");
    igual(['UMAREX', 'COLT'], [$prod('IMP-1')['marca'], $prod('IMP-1')['submarca']], 'Sin marca en la fila, COLT entra en la marca del producto; luego la misma marca sin submarca la conserva');
    igual(['DAISY', null], [$prod('IMP-2')['marca'], $prod('IMP-2')['submarca']], 'Otra marca: la submarca anterior se quita');
    igual(1, (int)valor("SELECT COUNT(*) FROM catalogo WHERE grupo = 'submarca' AND valor = 'COLT' AND padre_id = (SELECT id FROM catalogo WHERE grupo = 'marca' AND valor = 'UMAREX')"), 'COLT nació dentro de la marca que ya tenía el producto');
});
