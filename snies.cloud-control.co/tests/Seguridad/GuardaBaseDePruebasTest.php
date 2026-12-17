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

    private const ENTORNO_OK = ['getenv' => GuardaBaseDePruebas::BASE_PERMITIDA, 'env' => GuardaBaseDePruebas::BASE_PERMITIDA, 'usuario' => GuardaBaseDePruebas::CUENTA_PERMITIDA];

    private static function config(array $cambios = []): array
    {
        return $cambios + ['host' => '127.0.0.1', 'port' => '3306', 'database' => GuardaBaseDePruebas::BASE_PERMITIDA, 'username' => GuardaBaseDePruebas::CUENTA_PERMITIDA];
    }

    private static function pdoConBase(string $base, string $cuenta = GuardaBaseDePruebas::CUENTA_EFECTIVA): PDO
    {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('Requiere Pdo\Sqlite (PHP >= 8.4) para simular DATABASE().');
        }

        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $pdo->createFunction('DATABASE', static fn (): string => $base, 0);
        $pdo->createFunction('CURRENT_USER', static fn (): string => $cuenta, 0);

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
        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['database' => 'snies_mvc']), ['getenv' => 'snies_mvc', 'env' => 'snies_mvc'] + self::ENTORNO_OK);

        self::assertNotSame([], $v);
        self::assertStringContainsString('OPERATIVA', implode(' ', $v));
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

        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, fn () => self::pdoConBase(GuardaBaseDePruebas::BASE_PERMITIDA, 'root@localhost'));
        self::assertSame(['La conexión efectiva no usa la cuenta MySQL de pruebas autorizada.'], $r['violaciones'], 'Cuenta efectiva root.');
    }

    // 8. Procesos secundarios.
    public function test_los_procesos_hijos_heredan_la_base_aislada(): void
    {
        $codigo = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '\Nucleo\Env::load(' . var_export(dirname(__DIR__, 2) . '/.env', true) . ');'
            . 'echo config("database.database"), "|", config("database.username");';
        $proceso = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos);
        $salida = stream_get_contents($tubos[1]);
        fclose($tubos[1]);
        fclose($tubos[2]);
        proc_close($proceso);

        self::assertSame(
            GuardaBaseDePruebas::BASE_PERMITIDA . '|' . GuardaBaseDePruebas::CUENTA_PERMITIDA,
            $salida,
            'Un hijo con entorno heredado (exec/proc_open/php -S) resuelve la base aislada y la cuenta restringida, aunque cargue el .env.'
        );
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
                'IncProd002IncorporacionParticipantesTest.php', // INC-PROD-002: concurrencia; hereda el entorno y se detiene si la base no es snies_mvc_test
                'ConfiguracionBaseDatosTest.php',   // entorno explícito: sin DB_*, base sintética o la base de pruebas; solo SELECT DATABASE()
                'Seguridad/GuardaBaseDePruebasTest.php',
                'Seguridad/SesionRevalidacionTest.php', // SEC-003: hijos que heredan el entorno (sin parámetro env)
            ],
            'reflexion_database' => [
                'TransversalFlujoRealTest.php',     // proceso hijo: PDO que envuelve la misma configuración aislada
                'Seguridad/GuardaBaseDePruebas.php',
                'Seguridad/GuardaBaseDePruebasTest.php', // proceso hijo: reinicializa la conexión (escenario 11)
            ],
            // Única pieza autorizada a fijar variables de entorno: credenciales privadas de la cuenta de pruebas.
            'putenv' => ['Seguridad/GuardaBaseDePruebas.php'],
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
            if (preg_match('/\bputenv\s*\(|\$_ENV\s*\[\s*[\'"]DB_[A-Z_]+[\'"]\s*\]\s*=|\$_ENV\s*\[\s*\$[a-z]+\s*\]\s*=/', $codigo) === 1 && !in_array($relativo, $permitidos['putenv'], true)) {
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

    // ---- Fase B: cuenta MySQL exclusiva -------------------------------------

    public function test_la_suite_usa_la_cuenta_restringida_y_puede_operar_en_la_base_de_pruebas(): void
    {
        $pdo = \Nucleo\Database::getConnection();

        self::assertSame(GuardaBaseDePruebas::CUENTA_EFECTIVA, $pdo->query('SELECT CURRENT_USER()')->fetchColumn());
        self::assertSame(GuardaBaseDePruebas::CUENTA_PERMITIDA, config('database.username'));
        self::assertSame(GuardaBaseDePruebas::CUENTA_PERMITIDA, getenv('DB_USERNAME'));
        self::assertIsNumeric($pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn(), 'Lectura autorizada en snies_mvc_test.');
    }

    public function test_la_cuenta_solo_tiene_privilegios_dml_sobre_la_base_de_pruebas(): void
    {
        $concesiones = array_map(
            static fn (string $g): string => (string) preg_replace("/ IDENTIFIED BY PASSWORD '[^']*'/", '', $g),
            \Nucleo\Database::getConnection()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN)
        );

        self::assertSame([
            'GRANT USAGE ON *.* TO `snies_test`@`localhost`',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON `snies_mvc_test`.* TO `snies_test`@`localhost`',
        ], $concesiones, 'Sin privilegios globales, sin GRANT OPTION y sin otras bases.');
    }

    public function test_la_cuenta_no_puede_leer_ni_conectarse_a_la_base_operativa(): void
    {
        try {
            \Nucleo\Database::getConnection()->query('SELECT 1 FROM snies_mvc.roles LIMIT 1');
            self::fail('La cuenta de pruebas no debe poder leer la base operativa.');
        } catch (\PDOException $e) {
            self::assertSame(1142, $e->errorInfo[1] ?? null, 'SELECT denegado.');
        }

        // Conexión directa (proceso hijo, sin .env): solo intenta abrir la sesión, no ejecuta nada.
        $r = self::ejecutarConEntorno(
            [PHP_BINARY, '-r', 'require "vendor/autoload.php"; try { \Nucleo\Database::getConnection(); echo "CONECTADA"; } catch (\Throwable $e) { echo $e->getMessage(); }'],
            ['DB_DATABASE' => 'snies_mvc', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
                'DB_USERNAME' => (string) getenv('DB_USERNAME'), 'DB_PASSWORD' => (string) getenv('DB_PASSWORD')]
        );

        self::assertStringNotContainsString('CONECTADA', $r['salida']);
        self::assertStringContainsString('error 1044', $r['salida'], 'Acceso denegado a snies_mvc.');
        // assertFalse (no assertStringNotContainsString): un fallo no debe imprimir la contraseña.
        self::assertFalse(str_contains($r['salida'], (string) getenv('DB_PASSWORD')), 'La contraseña no aparece en la salida.');
    }

    public function test_sin_configuracion_privada_se_detiene_sin_recurrir_a_root(): void
    {
        $vacio = sys_get_temp_dir() . '/sec01_home_' . bin2hex(random_bytes(4));
        mkdir($vacio, 0700);

        try {
            // Puerto REAL: root (del .env) podría conectarse; la guarda debe impedirlo antes.
            $r = self::ejecutarConEntorno([PHP_BINARY, 'tests/bootstrap.php'], [
                'HOME' => $vacio, 'DB_DATABASE' => GuardaBaseDePruebas::BASE_PERMITIDA, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            ]);
        } finally {
            rmdir($vacio);
        }

        self::assertSame(GuardaBaseDePruebas::CODIGO_SALIDA, $r['codigo'], $r['salida']);
        self::assertStringContainsString('No existe la configuración privada de pruebas', $r['salida']);
    }

    public function test_configuracion_privada_invalida_se_rechaza(): void
    {
        $casos = [
            'permisos abiertos' => ["DB_USERNAME=snies_test\nDB_PASSWORD=sintetica\n", 0644, 'legible por otros usuarios'],
            'cuenta root' => ["DB_USERNAME=root\nDB_PASSWORD=sintetica\n", 0600, 'no usa la cuenta de pruebas autorizada'],
            'sin contraseña' => ["DB_USERNAME=snies_test\n", 0600, 'no define la contraseña'],
        ];

        foreach ($casos as $nombre => [$contenido, $permisos, $esperado]) {
            $ruta = self::archivoPrivadoSintetico($contenido, $permisos);

            try {
                $v = GuardaBaseDePruebas::leerConfiguracionPrivada($ruta)['violaciones'];
            } finally {
                unlink($ruta);
            }

            self::assertNotSame([], $v, $nombre);
            self::assertStringContainsString($esperado, implode(' ', $v), $nombre);
        }
    }

    public function test_credenciales_incorrectas_detienen_la_suite(): void
    {
        $ruta = self::archivoPrivadoSintetico("DB_USERNAME=snies_test\nDB_PASSWORD=clave-sintetica-incorrecta-sec01\n", 0600);

        try {
            $r = self::ejecutarConEntorno([PHP_BINARY, 'tests/bootstrap.php'], [
                GuardaBaseDePruebas::VARIABLE_RUTA_PRIVADA => $ruta,
                'DB_DATABASE' => GuardaBaseDePruebas::BASE_PERMITIDA, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            ]);
        } finally {
            unlink($ruta);
        }

        self::assertSame(GuardaBaseDePruebas::CODIGO_SALIDA, $r['codigo'], $r['salida']);
        self::assertStringContainsString('rechazó la conexión de la cuenta de pruebas', $r['salida']);
        self::assertStringNotContainsString('clave-sintetica-incorrecta-sec01', $r['salida']);
    }

    public function test_intento_de_usar_root_se_rechaza(): void
    {
        $v = GuardaBaseDePruebas::violacionesDeConfiguracion(self::config(['username' => 'root']), ['usuario' => 'root'] + self::ENTORNO_OK);
        self::assertContains('La suite no puede usar la cuenta root.', $v);

        $r = self::ejecutar([PHP_BINARY, 'tests/bootstrap.php'], ['DB_DATABASE' => GuardaBaseDePruebas::BASE_PERMITIDA, 'DB_USERNAME' => 'root']);
        self::assertSame(GuardaBaseDePruebas::CODIGO_SALIDA, $r['codigo'], $r['salida']);
        self::assertStringContainsString('intenta sustituir DB_USERNAME', $r['salida']);
    }

    public function test_la_conexion_reinicializada_en_un_hijo_sigue_usando_la_cuenta_restringida(): void
    {
        $codigo = 'require "tests/bootstrap.php";'
            . '(new \ReflectionProperty(\Nucleo\Database::class, "connection"))->setValue(null, null);'
            . 'echo \Nucleo\Database::getConnection()->query("SELECT CONCAT(CURRENT_USER(), \"|\", DATABASE())")->fetchColumn();';
        $r = self::ejecutarHeredando([PHP_BINARY, '-r', $codigo]);

        self::assertSame(GuardaBaseDePruebas::CUENTA_EFECTIVA . '|' . GuardaBaseDePruebas::BASE_PERMITIDA, $r['salida']);
    }

    public function test_procesos_concurrentes_usan_la_cuenta_restringida(): void
    {
        $codigo = 'require "tests/bootstrap.php"; echo \Nucleo\Database::getConnection()->query("SELECT CURRENT_USER()")->fetchColumn();';
        $procesos = [];

        for ($i = 0; $i < 4; $i++) {
            $tubos = [];
            $procesos[] = [proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2)), $tubos];
        }

        foreach ($procesos as [$proceso, $tubos]) {
            $salida = stream_get_contents($tubos[1]);
            fclose($tubos[1]);
            fclose($tubos[2]);
            proc_close($proceso);
            self::assertSame(GuardaBaseDePruebas::CUENTA_EFECTIVA, $salida);
        }
    }

    public function test_el_servidor_embebido_usa_la_cuenta_restringida_aunque_cargue_el_env(): void
    {
        $raiz = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir() . '/sec01_srv_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        // Igual que public/index.php: autoload + .env + Nucleo\Database (sin el bootstrap de pruebas).
        file_put_contents($dir . '/index.php', '<?php require ' . var_export($raiz . '/vendor/autoload.php', true) . ';'
            . '\Nucleo\Env::load(' . var_export($raiz . '/.env', true) . ');'
            . 'echo \Nucleo\Database::getConnection()->query("SELECT CONCAT(CURRENT_USER(), \"|\", DATABASE())")->fetchColumn();');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $puerto = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $nulo = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $servidor = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$puerto}", '-t', $dir], [1 => ['file', $nulo, 'w'], 2 => ['file', $nulo, 'w']], $tubos);

        try {
            $respuesta = false;

            for ($i = 0; $i < 50 && $respuesta === false; $i++) {
                usleep(100000);
                $respuesta = @file_get_contents("http://127.0.0.1:{$puerto}/index.php");
            }
        } finally {
            proc_terminate($servidor);
            proc_close($servidor);
            unlink($dir . '/index.php');
            rmdir($dir);
        }

        self::assertSame(GuardaBaseDePruebas::CUENTA_EFECTIVA . '|' . GuardaBaseDePruebas::BASE_PERMITIDA, $respuesta);
    }

    private static function archivoPrivadoSintetico(string $contenido, int $permisos): string
    {
        $ruta = sys_get_temp_dir() . '/sec01_privada_' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($ruta, $contenido);
        chmod($ruta, $permisos);

        return $ruta;
    }

    /** @return array{codigo:int, salida:string} */
    private static function ejecutarConEntorno(array $comando, array $entorno): array
    {
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2), ['PATH' => (string) getenv('PATH')] + $entorno);
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['codigo' => proc_close($proceso), 'salida' => $salida];
    }

    /** Hijo que HEREDA el entorno del proceso de PHPUnit (como exec/proc_open/php -S de la suite). */
    private static function ejecutarHeredando(array $comando): array
    {
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2));
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['codigo' => proc_close($proceso), 'salida' => $salida];
    }

    // 9. Pruebas unitarias sin conexión.
    public function test_sin_servidor_la_configuracion_segura_no_bloquea_las_unitarias(): void
    {
        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, static function (): PDO {
            // Mismo formato que Nucleo\Database: servidor caído = error 2002.
            throw new \PDOException('No fue posible conectar con la base de datos (SQLSTATE 2002, error 2002). (simulado)');
        });

        self::assertSame(['violaciones' => [], 'conectada' => false], $r);

        $r = GuardaBaseDePruebas::preparar(self::config(), self::ENTORNO_OK, static function (): PDO {
            throw new \PDOException('No fue posible conectar con la base de datos (SQLSTATE 28000, error 1045). (simulado)');
        });
        self::assertNotSame([], $r['violaciones'], 'Credenciales rechazadas no se confunden con servidor caído.');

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
        $entornoHijo = ['PATH' => (string) getenv('PATH'), 'DB_HOST' => '127.0.0.1', 'DB_PORT' => self::PUERTO_CERRADO,
            GuardaBaseDePruebas::VARIABLE_RUTA_PRIVADA => GuardaBaseDePruebas::rutaConfiguracionPrivada()];
        $entornoHijo = $entorno + $entornoHijo;
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2), $entornoHijo);
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);

        return ['codigo' => proc_close($proceso), 'salida' => $salida];
    }
}
