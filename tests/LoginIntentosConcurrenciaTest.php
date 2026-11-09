<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Sprint de seguridad "...", fase correctiva — Fase C: prueba de
 * concurrencia REAL (procesos del sistema operativo en paralelo, no solo
 * llamadas PHP secuenciales dentro de un mismo proceso PHPUnit — ver
 * `LoginIntentosServiceTest::test_el_incremento_y_el_bloqueo_se_calculan_en_una_sola_operacion_atomica()`
 * para la versión secuencial). Lanza varios procesos PHP CLI que registran
 * un fallo de login CADA UNO, para la MISMA IP ficticia, iniciados todos
 * antes de esperar a ninguno (concurrencia real a nivel de sistema
 * operativo, no simulada). Confirma que ningún incremento se pierde y que
 * el bloqueo queda correctamente calculado, bajo concurrencia real.
 */
class LoginIntentosConcurrenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<string> */
    private array $archivosCreados = [];

    /** @var array<int, array<int, resource>> */
    private array $pipesAbiertos = [];

    private const N_PROCESOS = 8;

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql (ejecutar con C:\xampp\php\php.exe).');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->archivosCreados as $ruta) {
            @unlink($ruta);
        }
    }

    public function test_ningun_incremento_se_pierde_bajo_concurrencia_real(): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $identificador = 'ip:' . $ip;
        $this->pdo->prepare('DELETE FROM intentos_login WHERE identificador = :i')->execute(['i' => $identificador]);

        $script = storage_path('templates') . '/phpunit_concurrencia_login_' . uniqid() . '.php';
        $this->archivosCreados[] = $script;
        file_put_contents($script, '<?php
declare(strict_types=1);
require ' . var_export(base_path('vendor/autoload.php'), true) . ';
\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');
$servicio = new \Servicio\LoginIntentosService();
$ref = new ReflectionMethod($servicio, "registrarFalloBloqueante");
$ref->setAccessible(true);
$ref->invoke($servicio, ' . var_export($identificador, true) . ');
');

        // Abre los N procesos TODOS antes de esperar a ninguno — concurrencia real.
        $procesos = [];

        for ($i = 0; $i < self::N_PROCESOS; $i++) {
            $comando = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
            $procesos[] = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->pipesAbiertos[$i] = $pipes ?? [];
        }

        foreach ($procesos as $i => $proceso) {
            if (isset($this->pipesAbiertos[$i][1])) {
                stream_get_contents($this->pipesAbiertos[$i][1]);
                fclose($this->pipesAbiertos[$i][1]);
            }
            if (isset($this->pipesAbiertos[$i][2])) {
                $stderr = stream_get_contents($this->pipesAbiertos[$i][2]);
                fclose($this->pipesAbiertos[$i][2]);
                self::assertSame('', trim($stderr), "Proceso concurrente $i no debió fallar: $stderr");
            }
            proc_close($proceso);
        }

        $fila = $this->pdo->prepare('SELECT intentos, bloqueado_hasta FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => $identificador]);
        $f = $fila->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($f, 'Debió crearse la fila real.');
        self::assertSame(
            self::N_PROCESOS,
            (int) $f['intentos'],
            "Con " . self::N_PROCESOS . " procesos concurrentes reales, el conteo final debe ser exactamente " . self::N_PROCESOS . " — ningún incremento debe perderse."
        );
        self::assertNotNull($f['bloqueado_hasta'], 'Con ' . self::N_PROCESOS . ' fallos (> umbral de 5), la IP debe quedar bloqueada.');

        $this->pdo->prepare('DELETE FROM intentos_login WHERE identificador = :i')->execute(['i' => $identificador]);
    }
}
