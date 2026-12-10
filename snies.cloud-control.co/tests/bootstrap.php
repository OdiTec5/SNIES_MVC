<?php

declare(strict_types=1);

/*
 * SEC-01 (PVS-SEC-021): arranque de la suite con aislamiento obligatorio.
 *
 * Base (DB_DATABASE), de mayor a menor precedencia:
 *   1. Variable del proceso (shell/IDE): PHPUnit NO la sobrescribe (<env> sin force).
 *   2. phpunit.xml <env name="DB_DATABASE" value="snies_mvc_test"/>.
 *   3. .env (Nucleo\Env::load nunca sobrescribe una variable ya definida).
 *   4. Sin valor por defecto (config/database.php, SEG-008).
 *
 * Cuenta (DB_USERNAME/DB_PASSWORD), Fase B: SOLO desde el archivo privado
 * ~/.config/snies_mvc/pruebas.env (o la ruta de PVS_PRUEBAS_ENV), fuera del
 * repositorio y con permisos 0600. Se fija en el entorno ANTES de cargar el
 * .env, de modo que el .env operativo ya no puede aportar root. Sin archivo
 * privado, o con otra cuenta en el proceso, la suite se detiene: no existe
 * respaldo silencioso a root ni al .env operativo.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Nucleo\Database;
use Nucleo\Env;
use Tests\Seguridad\GuardaBaseDePruebas;

$privada = GuardaBaseDePruebas::leerConfiguracionPrivada(GuardaBaseDePruebas::rutaConfiguracionPrivada());

if ($privada['violaciones'] !== []) {
    GuardaBaseDePruebas::detener($privada['violaciones'], 'arranque');
}

$sustitucion = GuardaBaseDePruebas::aplicarCredencialesPrivadas($privada['valores']);

if ($sustitucion !== []) {
    GuardaBaseDePruebas::detener($sustitucion, 'arranque');
}

unset($privada);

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
