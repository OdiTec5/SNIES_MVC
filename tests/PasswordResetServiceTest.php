<?php

declare(strict_types=1);

namespace Tests;

use Controlador\AuthController;
use Nucleo\Database;
use Nucleo\Env;
use Nucleo\Session;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthService;
use Servicio\PasswordResetService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para la recuperación de
 * contraseña por correo (Sprint "Rediseño institucional del login...",
 * Funcionalidad C):
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=PasswordResetServiceTest
 *
 * Mismo patrón que SolicitudRegistroTest.php: fixtures ficticios
 * desechables, limpiados en tearDown(), nunca las cargas/usuarios reales
 * del proyecto. Los tokens "válidos" de las pruebas se insertan
 * directamente en `password_resets` con un token conocido (en vez de
 * capturar el token real generado por solicitar(), que solo persiste su
 * hash) — es la única forma de probar restablecer() de caja blanca sin
 * depender de que el envío de correo esté configurado.
 */
class PasswordResetServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string}> */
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

        // AuthService::login() exitoso llama a Session::regenerate(), que
        // requiere una sesión PHP real activa — mismo patrón que
        // EstadoVisualValidacionTransversalTest.
        Session::start();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['auth_user'], $_SESSION['_csrf_token']);
        $_POST = [];
        $_GET = [];

        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE id = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== Servicio\PasswordResetService (directo) =====================

    public function test_restablecer_con_token_valido_actualiza_la_contrasena_y_es_de_un_solo_uso(): void
    {
        [$userId, $email] = $this->crearUsuario('ClaveVieja#2026');
        $token = $this->insertarTokenValido($email);

        $exito = (new PasswordResetService())->restablecer($token, 'ClaveNueva#2027');
        self::assertTrue($exito, 'Un token vigente y sin usar debe permitir el restablecimiento.');

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $userId]);
        $passwordActual = $hash->fetchColumn();

        self::assertTrue(password_verify('ClaveNueva#2027', $passwordActual), 'La contraseña nueva debe quedar activa.');
        self::assertFalse(password_verify('ClaveVieja#2026', $passwordActual), 'La contraseña anterior ya no debe servir.');

        $segundoIntento = (new PasswordResetService())->restablecer($token, 'OtraClave#2028');
        self::assertFalse($segundoIntento, 'El mismo enlace no debe poder usarse dos veces.');

        $hash->execute(['id' => $userId]);
        self::assertTrue(
            password_verify('ClaveNueva#2027', $hash->fetchColumn()),
            'Un segundo uso del token no debe alterar la contraseña ya establecida.'
        );
    }

    public function test_restablecer_con_token_expirado_falla_y_no_cambia_la_contrasena(): void
    {
        [$userId, $email] = $this->crearUsuario('ClaveOriginal#1');
        $token = $this->insertarTokenValido($email, expiradoHaceMinutos: 5);

        $exito = (new PasswordResetService())->restablecer($token, 'ClaveNueva#2027');
        self::assertFalse($exito, 'Un token expirado no debe permitir el restablecimiento.');

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $userId]);
        self::assertTrue(password_verify('ClaveOriginal#1', $hash->fetchColumn()));
    }

    public function test_restablecer_con_token_inexistente_falla(): void
    {
        $exito = (new PasswordResetService())->restablecer(bin2hex(random_bytes(32)), 'ClaveNueva#2027');

        self::assertFalse($exito);
    }

    public function test_solicitar_invalida_el_token_anterior_al_generar_uno_nuevo(): void
    {
        [, $email] = $this->crearUsuario('ClaveX#1');

        (new PasswordResetService())->solicitar($email, '203.0.113.10');
        $primero = $this->pdo->prepare('SELECT id, used_at FROM password_resets WHERE email = :email ORDER BY id');
        $primero->execute(['email' => $email]);
        $filaUno = $primero->fetch();
        $this->creados[] = ['tabla' => 'password_resets', 'id' => (int) $filaUno['id']];
        self::assertNull($filaUno['used_at']);

        (new PasswordResetService())->solicitar($email, '203.0.113.11');
        $todas = $this->pdo->prepare('SELECT id, used_at FROM password_resets WHERE email = :email ORDER BY id');
        $todas->execute(['email' => $email]);
        $filas = $todas->fetchAll();

        foreach ($filas as $fila) {
            $this->creados[] = ['tabla' => 'password_resets', 'id' => (int) $fila['id']];
        }

        self::assertCount(2, $filas, 'La segunda solicitud debe crear una fila nueva, sin borrar la anterior.');
        self::assertNotNull($filas[0]['used_at'], 'La primera solicitud debe quedar invalidada al pedir una nueva.');
        self::assertNull($filas[1]['used_at'], 'La solicitud más reciente debe seguir vigente.');
    }

    public function test_solicitar_con_correo_inexistente_no_crea_ninguna_fila(): void
    {
        $totalAntes = (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();

        (new PasswordResetService())->solicitar('correo-que-no-existe-' . uniqid() . '@example.invalid', '203.0.113.12');

        $totalDespues = (int) $this->pdo->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
        self::assertSame($totalAntes, $totalDespues, 'Un correo no registrado no debe dejar ningún rastro en password_resets.');
    }

    // ===================== Controlador\AuthController (recuperación) =====================

    public function test_recuperarEnviar_responde_igual_exista_o_no_el_correo(): void
    {
        [, $emailExistente] = $this->crearUsuario('ClaveY#1');
        $emailInexistente = 'no-existe-' . uniqid() . '@example.invalid';

        $_SESSION['_csrf_token'] = 'token-prueba';

        $_POST = ['_csrf_token' => 'token-prueba', 'email' => $emailExistente];
        ob_start();
        (new AuthController())->recuperarEnviar();
        $salidaExistente = ob_get_clean();

        $fila = $this->pdo->prepare('SELECT id FROM password_resets WHERE email = :email');
        $fila->execute(['email' => $emailExistente]);
        $id = $fila->fetchColumn();
        if ($id !== false) {
            $this->creados[] = ['tabla' => 'password_resets', 'id' => (int) $id];
        }

        $_POST = ['_csrf_token' => 'token-prueba', 'email' => $emailInexistente];
        ob_start();
        (new AuthController())->recuperarEnviar();
        $salidaInexistente = ob_get_clean();

        self::assertSame(
            $salidaExistente,
            $salidaInexistente,
            'El mensaje debe ser idéntico exista o no la cuenta, para no revelar su existencia.'
        );
        self::assertStringContainsString('corresponde a una cuenta activa', $salidaExistente);
    }

    public function test_restablecerGuardar_exige_longitud_minima_y_confirmacion_coincidente(): void
    {
        [$userId, $email] = $this->crearUsuario('ClaveOriginalZ#1');
        $token = $this->insertarTokenValido($email);

        $_SESSION['_csrf_token'] = 'token-prueba';

        // Contraseña demasiado corta.
        $_POST = [
            '_csrf_token' => 'token-prueba',
            'token' => $token,
            'password' => 'corta',
            'password_confirmacion' => 'corta',
        ];
        ob_start();
        (new AuthController())->restablecerGuardar();
        $salidaCorta = ob_get_clean();
        self::assertStringContainsString('al menos', $salidaCorta);

        // Confirmación no coincide.
        $_POST = [
            '_csrf_token' => 'token-prueba',
            'token' => $token,
            'password' => 'ClaveValidaLarga#1',
            'password_confirmacion' => 'OtraDistinta#1',
        ];
        ob_start();
        (new AuthController())->restablecerGuardar();
        $salidaNoCoincide = ob_get_clean();
        self::assertStringContainsString('no coinciden', $salidaNoCoincide);

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $userId]);
        self::assertTrue(
            password_verify('ClaveOriginalZ#1', $hash->fetchColumn()),
            'Ningún intento inválido debe haber cambiado la contraseña.'
        );

        // Caso válido: la contraseña nueva queda activa y permite iniciar sesión.
        $_POST = [
            '_csrf_token' => 'token-prueba',
            'token' => $token,
            'password' => 'ClaveValidaLarga#1',
            'password_confirmacion' => 'ClaveValidaLarga#1',
        ];
        ob_start();
        (new AuthController())->restablecerGuardar();
        $salidaExitosa = ob_get_clean();
        self::assertStringContainsString('se actualizó correctamente', $salidaExitosa);

        unset($_SESSION['auth_user']);
        self::assertTrue((new AuthService())->login($email, 'ClaveValidaLarga#1'));
        self::assertFalse((new AuthService())->login($email, 'ClaveOriginalZ#1'));
    }

    /**
     * Corrección puntual "Unificación de longitud mínima de contraseña":
     * límite EXACTO (7 se rechaza, 8 se acepta) — la prueba de arriba ya
     * cubre "una contraseña corta cualquiera" con 5 caracteres; esta fija
     * el mismo límite de 8 que ahora comparten los otros 3 procesos
     * (registro, creación/restablecimiento administrativo, cambio
     * propio — ver tests/PasswordMinLengthTest.php). Usa su propio token,
     * independiente del de la prueba anterior, para no interferir con su
     * secuencia (validarToken() no consume el token; solo restablecer()
     * exitoso lo hace).
     */
    public function test_restablecerGuardar_limite_exacto_7_rechaza_8_acepta(): void
    {
        [$userId, $email] = $this->crearUsuario('ClaveOriginalLimite#1');
        $token = $this->insertarTokenValido($email);

        $_SESSION['_csrf_token'] = 'token-prueba';

        $_POST = [
            '_csrf_token' => 'token-prueba',
            'token' => $token,
            'password' => 'clave77',
            'password_confirmacion' => 'clave77',
        ];
        ob_start();
        (new AuthController())->restablecerGuardar();
        $salida7 = ob_get_clean();
        self::assertStringContainsString('al menos 8', $salida7, 'Una contraseña de 7 caracteres debe rechazarse.');

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $userId]);
        self::assertTrue(password_verify('ClaveOriginalLimite#1', $hash->fetchColumn()));

        $_POST = [
            '_csrf_token' => 'token-prueba',
            'token' => $token,
            'password' => 'clave888',
            'password_confirmacion' => 'clave888',
        ];
        ob_start();
        (new AuthController())->restablecerGuardar();
        $salida8 = ob_get_clean();
        self::assertStringContainsString('se actualizó correctamente', $salida8, 'Una contraseña de exactamente 8 caracteres debe aceptarse.');

        $hash->execute(['id' => $userId]);
        self::assertTrue(password_verify('clave888', $hash->fetchColumn()));
    }

    public function test_restablecerForm_con_token_invalido_no_muestra_el_formulario(): void
    {
        $_GET['token'] = 'token-inventado-que-no-existe';

        ob_start();
        (new AuthController())->restablecerForm();
        $salida = ob_get_clean();

        self::assertStringContainsString('no es válido', $salida);
        self::assertStringNotContainsString('name="password"', $salida);
    }

    // ===================== Pantalla inicial (Funcionalidad A/B) =====================

    public function test_raiz_muestra_directamente_el_login_sin_pantalla_intermedia(): void
    {
        unset($_SESSION['auth_user']);

        ob_start();
        (new AuthController())->showLogin();
        $salida = ob_get_clean();

        self::assertStringContainsString('login-card', $salida);
        self::assertStringNotContainsString('Esqueleto del proyecto', $salida);
    }

    // ===================== Helpers =====================

    /**
     * @return array{0:int,1:string}
     */
    private function crearUsuario(string $password): array
    {
        $email = 'reset.test.' . uniqid() . '@example.invalid';
        $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)'
        )->execute([
            'n' => 'Usuario Prueba Recuperación',
            'e' => $email,
            'p' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => 'users', 'id' => $id];

        return [$id, $email];
    }

    private function insertarTokenValido(string $email, int $expiradoHaceMinutos = 0): string
    {
        $token = bin2hex(random_bytes(32));

        if ($expiradoHaceMinutos > 0) {
            $this->pdo->prepare(
                'INSERT INTO password_resets (email, token_hash, expires_at)
                 VALUES (:email, :hash, DATE_SUB(NOW(), INTERVAL :minutos MINUTE))'
            )->execute([
                'email' => $email,
                'hash' => hash('sha256', $token),
                'minutos' => $expiradoHaceMinutos,
            ]);
        } else {
            $this->pdo->prepare(
                'INSERT INTO password_resets (email, token_hash, expires_at)
                 VALUES (:email, :hash, DATE_ADD(NOW(), INTERVAL 60 MINUTE))'
            )->execute([
                'email' => $email,
                'hash' => hash('sha256', $token),
            ]);
        }

        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => 'password_resets', 'id' => $id];

        return $token;
    }
}
