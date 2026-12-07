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

    // Bot de Telegram (opcional): alertas a los administradores y fotos de evidencia de los pedidos.
    // Créalo en Telegram con @BotFather → /newbot y pega aquí el token que te da (algo como 123456789:AA...).
    // Es secreto: solo va en config.php. Cada persona liga su Telegram en "Mi cuenta".
    // Sin token todo lo de Telegram queda apagado (no aparecen los botones).
    'telegram_bot_token' => '',
    // Secreto del webhook del bot: Telegram lo manda en cada aviso y la app rechaza (403) lo que no lo traiga.
    // Cadena aleatoria de 32 a 64 letras y números (sin espacios). Genérala con:
    //   php -r "echo bin2hex(random_bytes(24));"
    // Después: Ajustes → Telegram → Conectar webhook.
    'telegram_webhook_secret' => '',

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
