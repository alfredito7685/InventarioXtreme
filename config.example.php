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

    // Llave maestra para cifrar los tokens de Mercado Libre y las llaves de WooCommerce guardados en la base.
    // 32 bytes en base64. Genérala UNA vez con:   php -r "echo base64_encode(random_bytes(32));"
    // Guárdala también en un lugar seguro fuera del servidor: si se pierde, hay que volver a conectar
    // todas las cuentas y tiendas. Nunca la compartas ni la subas a GitHub.
    'llave_cifrado' => '',

    // App de Mercado Libre (una sola para las 11 cuentas): developers.mercadolibre.com.mx → Mis aplicaciones.
    // Debe ser una app SOLO de Mercado Libre (sin permisos de Mercado Pago) y con "offline_access".
    // URI de redirección a registrar en la app: https://inventario.xtremechiwas.com/integraciones/ml_callback.php
    'ml_client_id' => 'CAMBIAR',
    'ml_client_secret' => 'CAMBIAR',
    // 'ml_redirect_uri' => '',   // solo si registras otra URI distinta a la de arriba

    'zona_horaria' => 'America/Chihuahua',

    // true solo mientras pruebas en tu computadora (muestra errores en pantalla).
    'depurar' => false,
];
