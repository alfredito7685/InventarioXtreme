<?php
// Importa cada noche las publicaciones de todas las cuentas de ML conectadas (altas, cambios de SKU,
// pausas, Full). Solo encola: procesar_eventos hace el trabajo página por página.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/importar_publicaciones_ml.php   0 9 * * *  (3:00 a.m. Chihuahua)
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('importar_publicaciones_ml');
$n = 0;
foreach (filas("SELECT id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada')") as $c) {
    if (ml_iniciar_importacion((int)$c['id']) !== null) $n++;
}
echo "Importaciones iniciadas: $n\n";
