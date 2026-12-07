<?php
// Pruebas 81 a 84: freno de llamadas a Mercado Libre compartido entre procesos (012). Con reloj virtual:
// dormir() en pruebas no duerme, adelanta ml_ahora().
declare(strict_types=1);

/** Otra conexión a la base, como la de otro proceso (otro cron corriendo al mismo tiempo). */
function otra_conexion_prueba(): PDO
{
    $c = config('db');
    return new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
}

prueba('81 · Freno compartido: dos procesos (dos conexiones) no pasan juntos de N llamadas en el mismo segundo', function () {
    guardar_ajuste('ml_llamadas_por_segundo', '5');
    olvidar_caches();
    $procesos = [db(), otra_conexion_prueba()];
    $por_segundo = [];
    for ($i = 0; $i < 24; $i++) {
        ml_esperar_turno($procesos[$i % 2]);   // se turnan, como dos crons a la vez
        $s = (int)floor(ml_ahora());
        $por_segundo[$s] = ($por_segundo[$s] ?? 0) + 1;
    }
    afirmar(max($por_segundo) <= 5, 'Nunca más de 5 en un segundo (' . json_encode(array_values($por_segundo)) . ')');
    igual(24, array_sum($por_segundo), 'Todas pasaron, ninguna se perdió');
    afirmar(count($por_segundo) >= 5, 'Repartidas en al menos 5 segundos');
    afirmar((int)valor('SELECT MAX(llamadas) FROM ml_cupo_llamadas') >= 5, 'El conteo vive en la base (los dos procesos suman en la misma fila)');
});

prueba('82 · Un 429 con Retry-After: 3 pausa a toda la app: el siguiente intento de OTRO proceso espera', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    ml_falso_fallar('GET', '/users/me', 429, 1, 0, '3');
    $t0 = ml_ahora();
    $r = ml_llamar(1, 'GET', '/users/me', null, 'APP_USR-prueba');
    igual(429, $r['http'], 'ML respondió 429');
    afirmar(abs(ml_pausa_hasta() - ($t0 + 3)) < 0.5, 'Pausa global guardada en ajustes_app (ahora + 3 s)');
    $otro = otra_conexion_prueba();
    $antes = ml_ahora();
    ml_esperar_turno($otro);
    afirmar(ml_ahora() >= $t0 + 3, 'El otro proceso esperó a que pasara la pausa (' . round(ml_ahora() - $antes, 2) . ' s)');
    igual(1, (int)$otro->query("SELECT COUNT(*) FROM ajustes_app WHERE clave = 'ml_pausa_hasta'")->fetchColumn(), 'Una sola clave de pausa');
    // Una pausa más corta no acorta la que ya hay.
    ml_pausar(30.0);
    $larga = ml_pausa_hasta();
    ml_pausar(1.0);
    igual($larga, ml_pausa_hasta(), 'La pausa más larga se respeta');
    // El backoff y los 5 reintentos siguen: con el 429 pasajero, ml_api llega a la respuesta buena.
    q("UPDATE ajustes_app SET valor = '0' WHERE clave = 'ml_pausa_hasta'");
    ml_falso_fallar('GET', '/users/me', 429, 2, 0, '2');
    $r = ml_api(1, 'GET', '/users/me');
    igual(200, $r['http'], 'Reintenta y responde');
    igual(3, count(llamadas_ml('GET', '/users/me')) - 1, 'Dos 429 y la buena');
});

prueba('83 · La limpieza borra el cupo de más de 1 hora y deja el reciente', function () {
    $ahora = (int)floor(ml_ahora());
    q('INSERT INTO ml_cupo_llamadas (segundo, llamadas) VALUES (?, 3), (?, 2), (?, 1)', [$ahora - 7200, $ahora - 3601, $ahora - 10]);
    igual(2, ml_purgar_cupo(), 'Borra las dos viejas');
    igual([$ahora - 10], array_map('intval', array_column(filas('SELECT segundo FROM ml_cupo_llamadas'), 'segundo')), 'Queda la reciente');
});

prueba('84 · Con 1 llamada por segundo, cada llamada cae en su propio segundo; el ajuste se limita a 1–20', function () {
    guardar_ajuste('ml_llamadas_por_segundo', '1');
    olvidar_caches();
    $segundos = [];
    for ($i = 0; $i < 4; $i++) { ml_esperar_turno(); $segundos[] = (int)floor(ml_ahora()); }
    igual(4, count(array_unique($segundos)), 'Cuatro llamadas, cuatro segundos distintos');
    igual([1, 1, 1], array_map(fn($a, $b) => $b - $a, array_slice($segundos, 0, 3), array_slice($segundos, 1)), 'Espaciadas un segundo');
    foreach (['0' => 1, '50' => 20, '7' => 7] as $v => $esperado) {
        guardar_ajuste('ml_llamadas_por_segundo', (string)$v);
        olvidar_caches();
        igual($esperado, ml_llamadas_por_segundo(), "Ajuste $v → $esperado");
    }
});
