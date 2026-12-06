<?php
// Ayudante de las pruebas: corre UNA acción en otro proceso, para probar dos procesos al mismo tiempo
// o una pantalla que termina con exit (403). No borra la base: usa la que dejó la prueba.
//   php tests/_ayudante.php venta <producto_id> <cantidad> <arrancar_en>
//   php tests/_ayudante.php token <cuenta_id> <arrancar_en>
//   php tests/_ayudante.php pagina <rol> <p> <GET|POST> [clave=valor …]
declare(strict_types=1);
require __DIR__ . '/_comun.php';

/** Espera al mismo instante que el otro proceso. */
function esperar_a(string $t): void
{
    $falta = (float)$t - microtime(true);
    if ($falta > 0) usleep((int)($falta * 1_000_000));
}

$accion = $argv[1] ?? '';
switch ($accion) {
    case 'venta':
        como('admin');
        esperar_a($argv[4]);
        $id = venta_prueba([(int)$argv[2] => (int)$argv[3]]);
        echo valor('SELECT folio FROM ventas WHERE id = ?', [$id]);
        break;

    case 'token':
        ml_falso_iniciar(111);
        esperar_a($argv[3]);
        $t = ml_token((int)$argv[2]);
        echo $GLOBALS['ml_falso']['tokens'] . '|' . $t;
        break;

    case 'pagina':
        como($argv[2]);
        $_SERVER['REQUEST_METHOD'] = $argv[4];
        $_GET = ['p' => $argv[3]];
        $_POST = [];
        foreach (array_slice($argv, 5) as $par) {
            [$k, $v] = explode('=', $par, 2) + [1 => ''];
            if ($argv[4] === 'POST') $_POST[$k] = $v; else $_GET[$k] = $v;
        }
        ob_start();
        register_shutdown_function(function () {
            while (ob_get_level()) ob_end_clean();
            echo 'HTTP:' . (int)http_response_code();
        });
        $fn = 'pagina_' . $argv[3];
        $fn($argv[4]);
        break;

    default:
        fwrite(STDERR, "Acción desconocida\n");
        exit(2);
}
