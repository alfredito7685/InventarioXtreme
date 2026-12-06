<?php
// Solo para desarrollo en tu computadora. Desde la carpeta del proyecto:
//   php -S localhost:8000 -t . herramientas/router_local.php
// El servidor integrado de PHP no lee .htaccess; este router bloquea lo mismo que él.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(403);
    exit('Solo para el servidor local de PHP.');
}
$ruta = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if (preg_match('#^/(app|sql|herramientas|docs|tests)(/|$)#', $ruta)
    || preg_match('#^/config[^/]*\.php$#', $ruta)
    || preg_match('#/\.#', $ruta)
    || preg_match('#\.(sql|md|log|bak|gs)$#i', $ruta)) {
    http_response_code(403);
    exit('Prohibido');
}
// /api/<ruta> → api.php (como la regla del .htaccess)
if (preg_match('#^/api(/.*)?$#', $ruta, $m)) {
    $_SERVER['PATH_INFO'] = $m[1] ?? '/';
    require dirname(__DIR__) . '/api.php';
    return true;
}
return false; // el servidor sirve el archivo pedido o index.php
