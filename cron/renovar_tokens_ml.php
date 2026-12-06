<?php
// Renueva los tokens de Mercado Libre que vencen en menos de 60 minutos (el token dura 6 horas). Cada 10 minutos.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/renovar_tokens_ml.php   */10 * * * *
// Cada cuenta se renueva con su propio candado; si una falla (invalid_grant), pasa a "reautorizar" y las demás siguen.
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('renovar_tokens_ml');
$r = ml_renovar_tokens_por_vencer();
printf("Tokens: %d renovados, %d con error\n", $r['renovadas'], $r['errores']);
