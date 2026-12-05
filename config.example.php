<?php
// Copia este archivo como config.php y llena tus datos.
// config.php NUNCA se sube a GitHub ni se comparte.

return [
    'db' => [
        'host' => 'localhost',
        'name' => 'u000000000_inventario',   // nombre de la base en Hostinger
        'user' => 'u000000000_inventario',   // usuario de la base
        'pass' => 'CAMBIAR-POR-UNA-CONTRASEÑA-LARGA',
    ],

    // Dirección pública de la app, sin diagonal al final.
    'url' => 'https://inventario.xtremechiwas.com',

    // Correo desde el que salen las alertas (créalo en Hostinger > Correos).
    'correo_remitente' => 'alertas@xtremechiwas.com',

    // Llave para que el cron de alertas pueda correr por URL si no hay SSH.
    // Pon una cadena larga y aleatoria.
    'cron_llave' => 'CAMBIAR-POR-UNA-CADENA-LARGA-ALEATORIA',

    'zona_horaria' => 'America/Chihuahua',

    // true solo mientras pruebas en tu computadora (muestra errores en pantalla).
    'depurar' => false,
];
