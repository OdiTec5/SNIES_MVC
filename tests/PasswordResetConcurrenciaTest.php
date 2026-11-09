<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Sprint correctivo "Restauración del control de fuerza bruta e
 * integración segura con login y recuperación", sección 7: prueba de
 * concurrencia REAL (procesos del sistema operativo en paralelo, cada
 * uno con su propia conexión PDO) para
 * `PasswordResetService::restablecer()` — mismo patrón metodológico que
 * `LoginIntentosConcurrenciaTest` (procesos PHP CLI lanzados TODOS antes
 * de esperar a ninguno).
 *
 * No existe una base de datos de pruebas separada en este proyecto (ver
 * docblock de `SolicitudRegistroTest`/`LoginIntentosConcurrenciaTest`:
 * `main` y `prueba` comparten el único MariaDB local) — "aislada" aquí
 * se cumple con el mismo criterio que el resto de la suite: usuario y
 * token enteramente ficticios, generados y limpiados por esta prueba,
 * nunca una cuenta o enlace reales.
 *
 * Confirma las 4 garantías pedidas: exactamente un proceso logra
 * restablecer la contraseña; el token queda consumido; ningún otro
 * proceso puede reutilizarlo; y la contraseña final en la base de datos
 * es EXACTAMENTE la del proceso que ganó la carrera (no un estado
 * parcial ni mezclado).
 */
class PasswordResetConcurrenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<string> */
    private array $archivosCreados = [];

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

    public function test_solo_un_proceso_concurrente_logra_consumir_el_mismo_token(): void
    {
        // 1) Usuario y token de prueba, enteramente ficticios.
        $email = 'reset-concurrencia-' . uniqid() . '@example.invalid';
        $passwordOriginal = 'ClaveOriginalConcurrencia#1';

        $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)'
        )->execute([
            'n' => 'Usuario Prueba Concurrencia Reset',
            'e' => $email,
            'p' => password_hash($passwordOriginal, PASSWORD_DEFAULT),
        ]);
        $userId = (int) $this->pdo->lastInsertId();

        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO password_resets (email, token_hash, expires_at)
             VALUES (:email, :hash, DATE_ADD(NOW(), INTERVAL 60 MINUTE))'
        )->execute([
            'email' => $email,
            'hash' => hash('sha256', $token),
        ]);

        // 2) N procesos independientes, cada uno con su propia conexión
        // PDO (abierta dentro del propio script, no heredada), cada uno
        // intentando restablecer la MISMA fila con una contraseña
        // candidata DISTINTA — así, al final, se puede identificar sin
        // ambigüedad cuál proceso fue el que realmente ganó la carrera.
        $resultados = $this->ejecutarProcesosConcurrentes($token, self::N_PROCESOS);

        // 3) Exactamente un proceso debe haber tenido éxito.
        $exitosos = array_filter($resultados, static fn (array $r): bool => $r['exito']);
        self::assertCount(
            1,
            $exitosos,
            'Bajo concurrencia real, exactamente un proceso debe lograr consumir el token: ' . json_encode($resultados)
        );

        $ganador = array_values($exitosos)[0];

        // 4) El token queda consumido: ninguna fila sin usar permanece para este email.
        $pendientes = $this->pdo->prepare(
            'SELECT COUNT(*) FROM password_resets WHERE email = :email AND used_at IS NULL'
        );
        $pendientes->execute(['email' => $email]);
        self::assertSame(0, (int) $pendientes->fetchColumn(), 'El token no debe quedar disponible para un tercer uso.');

        // 5) Sin estados parciales: la contraseña final es EXACTAMENTE
        // la del proceso ganador — nunca la original ni una mezcla.
        $filaUsuario = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $filaUsuario->execute(['id' => $userId]);
        $hashFinal = $filaUsuario->fetchColumn();

        self::assertTrue(
            password_verify($ganador['password'], $hashFinal),
            'La contraseña final debe coincidir exactamente con la del único proceso que ganó la carrera.'
        );
        self::assertFalse(
            password_verify($passwordOriginal, $hashFinal),
            'La contraseña original ya no debe funcionar tras el restablecimiento concurrente.'
        );

        foreach ($resultados as $r) {
            if ($r['password'] !== $ganador['password']) {
                self::assertFalse(
                    password_verify($r['password'], $hashFinal),
                    'Ninguna contraseña candidata de un proceso perdedor debe haber quedado activa.'
                );
            }
        }

        // Limpieza de los fixtures ficticios de esta prueba.
        $this->pdo->prepare('DELETE FROM password_resets WHERE email = :email')->execute(['email' => $email]);
        $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
    }

    /**
     * Lanza $n procesos PHP CLI TODOS antes de esperar a ninguno
     * (concurrencia real a nivel de sistema operativo — mismo patrón que
     * `LoginIntentosConcurrenciaTest`), cada uno con su propia conexión a
     * la base de datos (Database::getConnection() es un singleton POR
     * PROCESO — procesos del SO distintos nunca comparten conexión).
     *
     * @return list<array{exito:bool,password:string}>
     */
    private function ejecutarProcesosConcurrentes(string $token, int $n): array
    {
        $rutasSalida = [];
        $procesos = [];
        $pipesPorProceso = [];

        for ($i = 0; $i < $n; $i++) {
            $passwordCandidata = "ClaveConcurrente{$i}#" . bin2hex(random_bytes(3));
            $rutaSalida = storage_path('templates') . '/phpunit_reset_concurrencia_salida_' . uniqid() . '.txt';
            $this->archivosCreados[] = $rutaSalida;
            $rutasSalida[$i] = ['ruta' => $rutaSalida, 'password' => $passwordCandidata];

            $script = storage_path('templates') . '/phpunit_reset_concurrencia_' . uniqid() . '.php';
            $this->archivosCreados[] = $script;
            file_put_contents($script, '<?php
declare(strict_types=1);
require ' . var_export(base_path('vendor/autoload.php'), true) . ';
\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');
$ok = (new \Servicio\PasswordResetService())->restablecer(' . var_export($token, true) . ', ' . var_export($passwordCandidata, true) . ');
file_put_contents(' . var_export($rutaSalida, true) . ', $ok ? "1" : "0");
');

            $comando = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
            $procesos[$i] = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $pipesPorProceso[$i] = $pipes ?? [];
        }

        $resultados = [];

        foreach ($procesos as $i => $proceso) {
            if (isset($pipesPorProceso[$i][1])) {
                stream_get_contents($pipesPorProceso[$i][1]);
                fclose($pipesPorProceso[$i][1]);
            }
            if (isset($pipesPorProceso[$i][2])) {
                $stderr = stream_get_contents($pipesPorProceso[$i][2]);
                fclose($pipesPorProceso[$i][2]);
                self::assertSame('', trim($stderr), "Proceso concurrente $i no debió fallar: $stderr");
            }
            proc_close($proceso);

            $salida = is_file($rutasSalida[$i]['ruta']) ? file_get_contents($rutasSalida[$i]['ruta']) : '';
            $resultados[] = ['exito' => trim((string) $salida) === '1', 'password' => $rutasSalida[$i]['password']];
        }

        return $resultados;
    }
}
