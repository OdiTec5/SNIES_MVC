<?php

declare(strict_types=1);

/*
 * SEC-01 (PVS-SEC-021): arranque de la suite con aislamiento obligatorio.
 *
 * Precedencia de DB_DATABASE (de mayor a menor):
 *   1. Variable del proceso (shell/IDE): PHPUnit NO la sobrescribe (<env> sin force).
 *   2. phpunit.xml <env name="DB_DATABASE" value="snies_mvc_test"/>.
 *   3. .env (Nucleo\Env::load nunca sobrescribe una variable ya definida).
 *   4. Sin valor por defecto (config/database.php, SEG-008).
 * Si (1) intenta imponer otra base, la guarda detiene la suite antes de
 * cualquier conexión. El resto de credenciales (host, usuario) sigue
 * llegando del .env local, como hasta ahora.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Nucleo\Database;
use Nucleo\Env;
use Tests\Seguridad\GuardaBaseDePruebas;

Env::load(dirname(__DIR__) . '/.env');

$resultado = GuardaBaseDePruebas::preparar(
    (array) config('database'),
    GuardaBaseDePruebas::entornoActual(),
    static fn (): \PDO => Database::getConnection()
);

if ($resultado['violaciones'] !== []) {
    GuardaBaseDePruebas::detener($resultado['violaciones'], 'arranque');
}

if (!$resultado['conectada']) {
    fwrite(STDERR, "[SEC-01] Aviso: configuración aislada válida, pero el servidor de base de datos no respondió; "
        . "la conexión se verificará en cuanto exista.\n");
}
