<?php

declare(strict_types=1);

namespace Tests\Seguridad;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SEC-01 (PVS-SEC-021): pruebas de la guarda de aislamiento.
 *
 * Las pruebas negativas NUNCA dependen de la base operativa: se ejecutan en
 * procesos hijos con DB_PORT=9 (puerto cerrado), de modo que aunque la guarda
 * fallara no podría establecerse ninguna conexión ni escritura; el mensaje de
 * la guarda (y la ausencia del error de conexión) demuestra que el rechazo
 * ocurre ANTES de intentar conectar.
 */
final class GuardaBaseDePruebasTest extends TestCase
{
    private const PUERTO_CERRADO = '9';

    private const ENTORNO_OK = ['getenv' => GuardaBaseDePruebas::BASE_PERMITIDA, 'env' => GuardaBaseDePruebas::BASE_PERMITIDA];

    private static function config(array $cambios = []): array
    {
        return $cambios + ['host' => '127.0.0.1', 'port' => '3306', 'database' => GuardaBaseDePruebas::BASE_PERMITIDA];
    }

    private static function pdoConBase(string $base): PDO
    {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('Requiere Pdo\Sqlite (PHP >= 8.4) para simular DATABASE().');
        }

        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $pdo->createFunction('DATABASE', static fn (): string => $base, 0);

        return $pdo;
    }

    // 1. Configuración aislada correcta.
    public function test_configuracion_aislada_correcta_se_acepta(): void
    {
        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, fn () => self::pdoConBase(GuardaBaseDePruebas::BASE_PERMITIDA));

        self::assertSame([], $r['violaciones']);
        self::assertTrue($r['conectada']);
    }

    public function test_esta_misma_ejecucion_esta_aislada(): void
    {
        self::assertSame([], GuardaBaseDePruebas::violacionesEnEjecucion());
        self::assertSame(GuardaBaseDePruebas::BASE_PERMITIDA, getenv('DB_DATABASE'));
        self::assertSame(GuardaBaseDePruebas::BASE_PERMITIDA, config('database.database'));
    }

    // 2. Base operativa configurada por error.
    public function test_base_operativa_se_rechaza(): void
    {
        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['database' => 'snies_mvc']), ['getenv' => 'snies_mvc', 'env' => 'snies_mvc']);

        self::assertNotSame([], $v);
        self::assertStringContainsString('OPERATIVA', $v[0]);
    }

    // 3. Base no autorizada (aunque termine en _test).
    public function test_base_no_autorizada_aunque_termine_en_test_se_rechaza(): void
    {
        foreach (['otra_test', 'snies_mvc_test2', 'SNIES_MVC_TEST', ' snies_mvc_test'] as $base) {
            $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['database' => $base]), ['getenv' => $base, 'env' => $base]);
            self::assertNotSame([], $v, "Debe rechazar «{$base}».");
        }
    }

    // 4. Host remoto no autorizado.
    public function test_host_remoto_se_rechaza(): void
    {
        foreach (['10.0.0.5', 'db.ejemplo.invalid', '', '127.0.0.2'] as $host) {
            $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['host' => $host]), self::ENTORNO_OK);
            self::assertContains('El servidor de base de datos no es local; solo se admite 127.0.0.1, localhost o ::1.', $v, "Host «{$host}».");
        }
    }

    // 5. Variable de entorno ausente.
    public function test_configuracion_ausente_se_rechaza(): void
    {
        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['database' => null]), ['getenv' => false, 'env' => null]);

        self::assertContains('La configuración de pruebas no define DB_DATABASE.', $v);
    }

    // 6. Intento de sustituir la configuración aislada desde el entorno.
    public function test_entorno_que_sustituye_la_base_se_rechaza(): void
    {
        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(), ['getenv' => 'snies_mvc', 'env' => GuardaBaseDePruebas::BASE_PERMITIDA]);
        self::assertNotSame([], $v);

        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(), ['getenv' => GuardaBaseDePruebas::BASE_PERMITIDA, 'env' => 'snies_mvc']);
        self::assertContains('Discrepancia entre $_ENV y getenv() para DB_DATABASE.', $v);
    }

    public function test_phpunit_completo_se_detiene_si_el_proceso_impone_la_base_operativa(): void
    {
        $r = self::ejecutar(
            [PHP_BINARY, 'vendor/bin/phpunit', '--do-not-cache-result', '--filter', 'test_no_existe_sec01'],
            ['DB_DATABASE' => 'snies_mvc']
        );

        self::assertSame(GuardaBaseDePruebas::CODIGO_SALIDA, $r['codigo'], $r['salida']);
        self::assertStringContainsString('[SEC-01] Suite DETENIDA (arranque)', $r['salida']);
        self::assertStringContainsString('OPERATIVA', $r['salida']);
        self::assertStringNotContainsString('No fue posible conectar', $r['salida'], 'Rechazo previo a cualquier conexión.');
    }

    // 7. Conexión efectiva distinta de la esperada.
    public function test_conexion_efectiva_distinta_se_rechaza(): void
    {
        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, fn () => self::pdoConBase('snies_mvc'));

        self::assertSame(['La conexión efectiva no apunta a la base de pruebas autorizada.'], $r['violaciones']);
    }

    // 8. Procesos secundarios.
    public function test_los_procesos_hijos_heredan_la_base_aislada(): void
    {
        $codigo = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '\Nucleo\Env::load(' . var_export(dirname(__DIR__, 2) . '/.env', true) . ');'
            . 'echo config("database.database");';
        $proceso = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos);
        $salida = stream_get_contents($tubos[1]);
        fclose($tubos[1]);
        fclose($tubos[2]);
        proc_close($proceso);

        self::assertSame(GuardaBaseDePruebas::BASE_PERMITIDA, $salida, 'Un hijo con entorno heredado (exec/proc_open/php -S) resuelve la base aislada.');
    }

    public function test_arranque_con_configuracion_incorrecta_se_detiene_en_proceso_hijo(): void
    {
        $casos = [
            'operativa' => [['DB_DATABASE' => 'snies_mvc'], 'OPERATIVA'],
            'no autorizada' => [['DB_DATABASE' => 'otra_test'], 'no es la base de pruebas autorizada'],
            // Vacía: el hijo no recibe un valor útil y el .env aportaría la base
            // operativa; la guarda lo detiene igualmente (fallo cerrado).
            'vacía' => [['DB_DATABASE' => ''], 'Suite DETENIDA (arranque)'],
            'host remoto' => [['DB_DATABASE' => GuardaBaseDePruebas::BASE_PERMITIDA, 'DB_HOST' => '10.255.255.1'], 'no es local'],
        ];

        foreach ($casos as $nombre => [$entorno, $esperado]) {
            $r = self::ejecutar([PHP_BINARY, 'tests/bootstrap.php'], $entorno);

            self::assertSame(GuardaBaseDePruebas::CODIGO_SALIDA, $r['codigo'], "{$nombre}: {$r['salida']}");
            self::assertStringContainsString($esperado, $r['salida'], $nombre);
            self::assertStringNotContainsString('No fue posible conectar', $r['salida'], "{$nombre}: debe rechazarse antes de conectar.");
        }
    }

    /** Barrido estático: ninguna prueba abre conexiones o entornos alternativos sin revisión. */
    public function test_ninguna_prueba_abre_conexiones_o_entornos_alternativos_no_revisados(): void
    {
        $permitidos = [
            // Procesos con entorno explícito, revisados en SEC-01:
            'proc_open' => [
                'AuthLogoutTest.php',               // php -S: hereda el entorno (sin parámetro env)
                'LoginIntentosConcurrenciaTest.php', // hereda el entorno (sin parámetro env)
                'PasswordResetConcurrenciaTest.php', // hereda el entorno (sin parámetro env)
                'ConfiguracionBaseDatosTest.php',   // entorno explícito: sin DB_*, base sintética o la base de pruebas; solo SELECT DATABASE()
                'Seguridad/GuardaBaseDePruebasTest.php',
            ],
            'reflexion_database' => [
                'TransversalFlujoRealTest.php',     // proceso hijo: PDO que envuelve la misma configuración aislada
                'Seguridad/GuardaBaseDePruebas.php',
            ],
        ];
        $base = dirname(__DIR__);
        $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        $hallazgos = [];

        foreach ($archivos as $archivo) {
            if ($archivo->getExtension() !== 'php') {
                continue;
            }

            $relativo = str_replace('\\', '/', substr($archivo->getPathname(), strlen($base) + 1));
            $codigo = (string) file_get_contents($archivo->getPathname());

            if (preg_match('/new\s+\\\\?PDO\s*\(\s*[\'"](?!sqlite:)/i', $codigo) === 1) {
                $hallazgos[] = "{$relativo}: new PDO distinto de sqlite";
            }
            if (preg_match('/\bputenv\s*\(|\$_ENV\s*\[\s*[\'"]DB_[A-Z_]+[\'"]\s*\]\s*=/', $codigo) === 1) {
                $hallazgos[] = "{$relativo}: modifica variables de entorno";
            }
            if (preg_match('/[\'"]\s*USE\s+`?[a-z0-9_]+/i', $codigo) === 1) {
                $hallazgos[] = "{$relativo}: cambia de base con USE";
            }
            if (str_contains($codigo, 'proc_open(') && !in_array($relativo, $permitidos['proc_open'], true)) {
                $hallazgos[] = "{$relativo}: proc_open sin revisar";
            }
            if (preg_match('/ReflectionProperty\s*\(\s*\\\\?(Nucleo\\\\)?Database::class/', $codigo) === 1 && !in_array($relativo, $permitidos['reflexion_database'], true)) {
                $hallazgos[] = "{$relativo}: sustituye la conexión de Nucleo\\Database";
            }
        }

        self::assertSame([], $hallazgos, "Revise el aislamiento (SEC-01):\n" . implode("\n", $hallazgos));
    }

    // 9. Pruebas unitarias sin conexión.
    public function test_sin_servidor_la_configuracion_segura_no_bloquea_las_unitarias(): void
    {
        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, static function (): PDO {
            throw new \PDOException('servidor no disponible (simulado)');
        });

        self::assertSame(['violaciones' => [], 'conectada' => false], $r);

        $hijo = self::ejecutar([PHP_BINARY, 'tests/bootstrap.php'], ['DB_DATABASE' => GuardaBaseDePruebas::BASE_PERMITIDA]);
        self::assertSame(0, $hijo['codigo'], $hijo['salida']);
        self::assertStringContainsString('configuración aislada válida', $hijo['salida']);
    }

    // 10. Interrupción antes de cualquier conexión o escritura.
    public function test_con_configuracion_incorrecta_nunca_se_invoca_el_conector(): void
    {
        $invocado = false;
        $conector = static function () use (&$invocado): PDO {
            $invocado = true;
            throw new \LogicException('No debía conectarse.');
        };

        foreach ([
            [self::config(['database' => 'snies_mvc']), ['getenv' => 'snies_mvc', 'env' => 'snies_mvc']],
            [self::config(['host' => '10.0.0.5']), self::ENTORNO_OK],
            [self::config(), ['getenv' => false, 'env' => null]],
        ] as [$config, $entorno]) {
            $r = GuardaBaseDePruebas::preparar($config, $entorno, $conector);
            self::assertNotSame([], $r['violaciones']);
            self::assertFalse($r['conectada']);
        }

        self::assertFalse($invocado, 'La guarda rechaza antes de abrir conexión: no es posible ninguna escritura.');
    }

    /**
     * Proceso hijo con entorno CONTROLADO: PATH + puerto cerrado + variables del caso.
     * DB_HOST/DB_USERNAME locales para que el .env no aporte nada distinto.
     *
     * @return array{codigo:int, salida:string}
     */
    private static function ejecutar(array $comando, array $entorno): array
    {
        $entornoHijo = ['PATH' => (string) getenv('PATH'), 'DB_HOST' => '127.0.0.1', 'DB_PORT' => self::PUERTO_CERRADO] + [];
        $entornoHijo = $entorno + $entornoHijo;
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2), $entornoHijo);
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['codigo' => proc_close($proceso), 'salida' => $salida];
    }
}
