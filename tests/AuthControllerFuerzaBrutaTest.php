<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 2 — nivel de integración
 * real contra `AuthController::login()` (no solo `LoginIntentosService`
 * aislado, ver `LoginIntentosServiceTest`).
 *
 * El camino de ÉXITO de `login()` termina en `redirect()`/`exit()` —
 * mismo patrón ya documentado en otras pruebas de esta suite (p. ej.
 * `ManualAdminControllerTest`) — por eso usa subproceso real. El camino
 * de BLOQUEO (429) y el de credenciales inválidas (sin bloqueo) nunca
 * llaman `exit()`, así que se prueban en el mismo proceso.
 */
class AuthControllerFuerzaBrutaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<string> */
    private array $identificadoresCreados = [];

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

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

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_SERVER['REMOTE_ADDR'] = null;
        unset($_SESSION['_csrf_token']);

        if ($this->pdo === null) {
            return;
        }

        foreach ($this->identificadoresCreados as $identificador) {
            $this->pdo->prepare('DELETE FROM intentos_login WHERE identificador = :i')->execute(['i' => $identificador]);
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    /**
     * Al superar el umbral, el controlador real responde 429 con un
     * mensaje genérico — antes de gastar ningún password_verify(). El
     * bloqueo real es SIEMPRE por IP (fase correctiva: el correo nunca
     * bloquea — ver `LoginIntentosServiceTest`), así que la fila que se
     * simula ya bloqueada es la de la IP, nunca la del correo.
     */
    public function test_el_controlador_bloquea_con_429_al_superar_el_umbral(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();

        $this->pdo->exec("INSERT INTO intentos_login (identificador, intentos, primer_intento_at, ultimo_intento_at, bloqueado_hasta)
            VALUES ('ip:{$ip}', 6, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 5 MINUTE))
            ON DUPLICATE KEY UPDATE intentos = 6, bloqueado_hasta = DATE_ADD(NOW(), INTERVAL 5 MINUTE)");

        $_SERVER['REMOTE_ADDR'] = $ip;
        $_SESSION['_csrf_token'] = 'token-cualquiera';
        $_POST = ['_csrf_token' => 'token-cualquiera', 'email' => $email, 'password' => 'cualquier-cosa'];
        http_response_code(200);

        ob_start();
        (new \Controlador\AuthController())->login();
        $salida = ob_get_clean();

        self::assertSame(429, http_response_code());
        self::assertStringContainsString('Demasiados intentos', $salida);
        self::assertStringNotContainsString('CSRF', $salida, 'El bloqueo debe evaluarse antes que el CSRF (y nunca mezclar ambos mensajes).');
    }

    /**
     * No revela si la cuenta existe: una cuenta REAL con contraseña
     * incorrecta y una cuenta INEXISTENTE deben producir exactamente el
     * mismo mensaje y el mismo código HTTP (ninguno bloqueado todavía,
     * un solo intento cada una).
     */
    public function test_no_revela_si_la_cuenta_existe(): void
    {
        $emailReal = $this->pdo->query("SELECT email FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($emailReal === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        $this->identificadoresCreados[] = 'email:' . mb_strtolower((string) $emailReal);
        $emailInexistente = $this->emailDePrueba();
        $ipParaCuentaReal = $this->ipDePrueba();
        $ipParaCuentaInexistente = $this->ipDePrueba();

        $salidaCuentaReal = $this->intentarLoginEnProceso((string) $emailReal, 'password-incorrecta-de-prueba', $ipParaCuentaReal);
        $salidaCuentaInexistente = $this->intentarLoginEnProceso($emailInexistente, 'password-incorrecta-de-prueba', $ipParaCuentaInexistente);

        self::assertSame($salidaCuentaReal['codigo'], $salidaCuentaInexistente['codigo']);
        self::assertStringContainsString('Credenciales incorrectas', $salidaCuentaReal['salida']);
        self::assertStringContainsString('Credenciales incorrectas', $salidaCuentaInexistente['salida']);

        // Limpia el intento registrado contra la cuenta REAL (admin) — nunca debe quedar un residuo de intentos sobre una cuenta real.
        $this->pdo->prepare('DELETE FROM intentos_login WHERE identificador = :i')->execute(['i' => 'email:' . mb_strtolower((string) $emailReal)]);
    }

    /** Un login legítimo (credenciales correctas) sigue funcionando normalmente, en subproceso real. */
    public function test_el_login_normal_sigue_funcionando(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $email = "fuerza-bruta-ok-{$sufijo}@example.test";
        $password = 'UnaContrasenaValida123';

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)',
            ['n' => "Usuario FB OK {$sufijo}", 'e' => $email, 'p' => password_hash($password, PASSWORD_DEFAULT)]
        );

        $resultado = $this->loginEnSubproceso($email, $password);

        // redirect() termina en exit() real (no es un \Throwable, nunca
        // llega a ningún catch): el subproceso simplemente acaba con
        // código 0 tras enviar la redirección — se confirma el ÉXITO real
        // por su efecto verificable en la base de datos (mismo patrón que
        // el resto de la suite para rutas que redirigen), no por salida
        // de texto que nunca llega a imprimirse.
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $registroExitoso = $this->pdo->prepare(
            "SELECT COUNT(*) FROM actividad_log WHERE user_id = :id AND accion = 'login_exitoso'"
        );
        $registroExitoso->execute(['id' => $userId]);
        self::assertSame(1, (int) $registroExitoso->fetchColumn(), 'Debe haberse registrado un login exitoso real para este usuario.');

        $this->creados[] = ['tabla' => 'actividad_log', 'id' => $userId, 'columnaId' => 'user_id'];
        $this->identificadoresCreados[] = 'email:' . mb_strtolower($email);
    }

    /**
     * Prueba obligatoria de denegación de servicio (fase correctiva del
     * sprint de seguridad): contra una cuenta FICTICIA y real a la vez
     * (creada y borrada por esta prueba), simula exactamente el escenario
     * de la auditoría — intentos distribuidos desde varias IP contra el
     * correo, un intento legítimo posterior desde OTRA IP, e intentos
     * repetidos desde LA MISMA IP hasta superar el límite — y confirma
     * las 4 garantías pedidas en una sola prueba de extremo a extremo,
     * contra el controlador HTTP real (no solo el servicio aislado).
     */
    public function test_denegacion_de_servicio_dirigida_por_correo_ya_no_es_posible(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $emailVictima = "fb-dos-victima-{$sufijo}@example.test";
        $passwordVictima = 'UnaContrasenaValida123';
        $this->identificadoresCreados[] = 'email:' . mb_strtolower($emailVictima);

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)',
            ['n' => "Víctima FB DoS {$sufijo}", 'e' => $emailVictima, 'p' => password_hash($passwordVictima, PASSWORD_DEFAULT)]
        );

        // 1) 5+ intentos fallidos distribuidos desde IP DISTINTAS (ninguna la real de la víctima).
        for ($i = 0; $i < 7; $i++) {
            $ipAtacante = $this->ipDePrueba();
            $resultado = $this->intentarLoginEnProceso($emailVictima, 'password-incorrecta-cualquiera', $ipAtacante);
            self::assertSame(200, $resultado['codigo'], 'Cada intento individual (una sola falla por IP) nunca debe bloquear esa IP todavía.');
        }

        // 2) El propietario, desde OTRA IP (nunca usada por el atacante), sigue pudiendo intentar — y acertar — su login.
        $ipPropietario = '203.0.113.250';
        $resultado = $this->loginEnSubproceso($emailVictima, $passwordVictima);
        self::assertSame(0, $resultado['codigo'], 'El propietario debe poder iniciar sesión real con éxito desde su propia IP: nunca debió quedar bloqueada por los fallos distribuidos contra su correo. Salida: ' . $resultado['salida']);

        $registroExitoso = $this->pdo->prepare("SELECT COUNT(*) FROM actividad_log WHERE user_id = :id AND accion = 'login_exitoso'");
        $registroExitoso->execute(['id' => $userId]);
        self::assertSame(1, (int) $registroExitoso->fetchColumn(), 'El login exitoso real del propietario debe haberse registrado.');

        // 3) La política de IP sigue vigente: UNA sola IP que acumule 6 fallos SÍ queda bloqueada
        // (los primeros 6 registran el fallo; el bloqueo, calculado DENTRO del 6º registro, solo
        // es visible para la petición SIGUIENTE — igual que ya confirma LoginIntentosServiceTest).
        $ipQueExcede = $this->ipDePrueba();

        for ($i = 0; $i < 6; $i++) {
            $this->intentarLoginEnProceso($emailVictima, 'password-incorrecta-cualquiera', $ipQueExcede);
        }

        $ultimaRespuesta = $this->intentarLoginEnProceso($emailVictima, 'password-incorrecta-cualquiera', $ipQueExcede);
        self::assertSame(429, $ultimaRespuesta['codigo'], 'La IP que por sí sola supera el umbral debe seguir bloqueada — el límite por IP no se debilitó.');
        self::assertStringContainsString('Demasiados intentos', $ultimaRespuesta['salida']);
        self::assertStringNotContainsString('Credenciales', $ultimaRespuesta['salida']);

        // 4) El mensaje nunca revela si la cuenta existe (mismo mensaje que con una cuenta inexistente).
        $emailInexistente = $this->emailDePrueba();
        $ipParaInexistente = $this->ipDePrueba();
        $respuestaInexistente = $this->intentarLoginEnProceso($emailInexistente, 'cualquier-cosa', $ipParaInexistente);
        self::assertStringContainsString('Credenciales incorrectas', $respuestaInexistente['salida']);

        $this->creados[] = ['tabla' => 'actividad_log', 'id' => $userId, 'columnaId' => 'user_id'];
    }

    // ===================== Helpers =====================

    private function emailDePrueba(): string
    {
        $email = 'fb-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->identificadoresCreados[] = 'email:' . mb_strtolower($email);

        return $email;
    }

    private function ipDePrueba(): string
    {
        $ip = '203.0.113.' . random_int(1, 254);
        $this->identificadoresCreados[] = 'ip:' . $ip;

        return $ip;
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function intentarLoginEnProceso(string $email, string $password, string $ip): array
    {
        $_SERVER['REMOTE_ADDR'] = $ip;
        $_SESSION['_csrf_token'] = 'token-cualquiera';
        $_POST = ['_csrf_token' => 'token-cualquiera', 'email' => $email, 'password' => $password];
        http_response_code(200);

        ob_start();
        (new \Controlador\AuthController())->login();
        $salida = ob_get_clean();

        return ['codigo' => http_response_code(), 'salida' => $salida];
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function loginEnSubproceso(string $email, string $password): array
    {
        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SERVER["REMOTE_ADDR"] = "203.0.113.250";' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . ', "email" => ' . var_export($email, true) . ', "password" => ' . var_export($password, true) . '];' . "\n"
            . '(new \Controlador\AuthController())->login();' . "\n"; // redirect() interno termina el script con exit() real en caso de éxito.

        $rutaScript = storage_path('templates') . '/phpunit_fb_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);
        @unlink($rutaScript);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }
}
