<?php
// API JSON para otros sistemas (sección 7.9). Documentación de rutas en LEEME.md (sección "API").
//   https://inventario.xtremechiwas.com/api.php/productos         (o /api/productos con el .htaccess)
//   Encabezado obligatorio: Authorization: Bearer ixk_…   (la llave NUNCA va en la URL)
// Sin sesión ni CSRF: cada petición se autentica con su llave. Las llaves se crean en Integraciones → API.
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require APP_DIR . '/controladores.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
api_atender();
