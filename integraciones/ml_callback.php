<?php
// Regreso de la autorización de Mercado Libre (redirect_uri registrada en la app de ML).
// Punto público mínimo: no toca la base ni lee secretos; solo reenvía code y state a ?p=ml_callback,
// donde la app valida el state contra la sesión del admin que dio clic en Conectar.
declare(strict_types=1);

$limpio = fn(string $k, int $max) => preg_replace('/[^A-Za-z0-9_\-.]/', '', substr((string)($_GET[$k] ?? ''), 0, $max));
$q = array_filter(['p' => 'ml_callback', 'code' => $limpio('code', 300), 'state' => $limpio('state', 100), 'error' => $limpio('error', 60)], fn($v) => $v !== '');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ../index.php?' . http_build_query($q), true, 302);
