<?php

declare(strict_types=1);

namespace Tests;

use Controlador\UsuarioController;
use Nucleo\Database;
use Nucleo\Env;
use Nucleo\Session;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Servicio\SolicitudRegistroService;

/**
 * Corrección puntual "Unificación de longitud mínima de contraseña":
 * confirma que los 4 procesos de creación/modificación/recuperación de
 * contraseña del proyecto (registro público, creación/restablecimiento
 * administrativo, cambio propio en "Mi perfil" y recuperación por
 * correo) aceptan exactamente 8 caracteres y rechazan exactamente 7 —
 * el mismo límite en los cuatro, tras unificar `PASSWORD_MIN` en
 * `AuthController`, `PerfilController`, `UsuarioController` y
 * `SolicitudRegistroService`.
 *
 * El cuarto proceso (recuperación por correo, `AuthController::
 * restablecerGuardar()`) ya tiene su propia prueba de longitud en
 * `tests/PasswordResetServiceTest.php::
 * test_restablecerGuardar_exige_longitud_minima_y_confirmacion_coincidente()`
 * — aquí se AJUSTA esa prueba (ver el diff de ese archivo) para fijar el
 * límite exacto en 7/8 en vez de solo "una contraseña corta cualquiera".
 *
 * Mismo patrón de fixtures desechables que el resto de la suite: nunca
 * usuarios ni datos reales, limpieza completa en tearDown().
 */
class PasswordMinLengthTest extends TestCase
{
    private ?PDO $pdo = null;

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

        Session::start();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['auth_user'], $_SESSION['_csrf_token']);
        $_POST = [];

        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== 1) Registro público (SolicitudRegistroService) =====================

    public function test_registro_rechaza_contrasena_de_7_caracteres(): void
    {
        [, $errores] = (new SolicitudRegistroService())->validar($this->datosRegistroValidos('clave77'));

        self::assertArrayHasKey('password', $errores);
        self::assertStringContainsString('al menos 8', $errores['password']);
    }

    public function test_registro_acepta_contrasena_de_8_caracteres(): void
    {
        [, $errores] = (new SolicitudRegistroService())->validar($this->datosRegistroValidos('clave888'));

        self::assertArrayNotHasKey('password', $errores, 'Una contraseña de exactamente 8 caracteres debe aceptarse.');
    }

    /** Control de seguridad adicional conservado: confirmación debe coincidir, independientemente de la longitud. */
    public function test_registro_sigue_exigiendo_confirmacion_coincidente(): void
    {
        $datos = $this->datosRegistroValidos('clave888');
        $datos['password_confirmacion'] = 'otraclave8';

        [, $errores] = (new SolicitudRegistroService())->validar($datos);

        self::assertArrayHasKey('password', $errores);
        self::assertStringContainsString('no coinciden', $errores['password']);
    }

    /**
     * @return array<string,mixed>
     */
    private function datosRegistroValidos(string $password): array
    {
        return [
            'nombre' => 'Solicitante Prueba Longitud',
            'email' => 'min-length-' . uniqid() . '@example.invalid',
            'institucion_id' => (string) $this->institucionReal(),
            'password' => $password,
            'password_confirmacion' => $password,
        ];
    }

    // ===================== 2) Creación administrativa (UsuarioController::validar()) =====================

    public function test_creacion_administrativa_rechaza_contrasena_de_7_caracteres(): void
    {
        $errores = $this->validarUsuarioController(['password' => 'clave77']);

        self::assertArrayHasKey('password', $errores);
        self::assertStringContainsString('al menos 8', $errores['password']);
    }

    public function test_creacion_administrativa_acepta_contrasena_de_8_caracteres(): void
    {
        $errores = $this->validarUsuarioController(['password' => 'clave888']);

        self::assertArrayNotHasKey('password', $errores, 'Una contraseña de exactamente 8 caracteres debe aceptarse.');
    }

    /**
     * Invoca el método privado `UsuarioController::validar()` (vía
     * Reflection, sin modificar su visibilidad en el código fuente) con
     * $esCreacion=true, que es la única rama donde se valida la
     * contraseña — aísla el límite de longitud sin necesitar un alta de
     * usuario completa (roles/institución reales).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,string>
     */
    private function validarUsuarioController(array $overrides): array
    {
        $input = array_merge([
            'nombre' => 'Usuario Prueba Longitud',
            'email' => 'min-length-admin-' . uniqid() . '@example.invalid',
        ], $overrides);

        $metodo = new ReflectionMethod(UsuarioController::class, 'validar');
        $metodo->setAccessible(true);
        [, , $errores] = $metodo->invoke(new UsuarioController(), $input, true);

        return $errores;
    }

    // ===================== 3) Restablecimiento administrativo (UsuarioController::restablecerPassword()) =====================

    public function test_restablecimiento_administrativo_rechaza_contrasena_de_7_caracteres(): void
    {
        $admin = $this->usuarioAdministrador();
        $objetivo = $this->crearUsuario('ClaveOriginalRP#1');
        $this->autenticarComo($admin);

        $_POST = ['_csrf_token' => 'token-prueba', 'password' => 'clave77', 'password_confirmacion' => 'clave77'];
        $_SESSION['_csrf_token'] = 'token-prueba';

        ob_start();
        (new UsuarioController())->restablecerPassword((string) $objetivo);
        $salida = ob_get_clean();

        self::assertStringContainsString('al menos 8', $salida);

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $objetivo]);
        self::assertTrue(
            password_verify('ClaveOriginalRP#1', $hash->fetchColumn()),
            'Un intento rechazado nunca debe cambiar la contraseña.'
        );
    }

    public function test_restablecimiento_administrativo_acepta_contrasena_de_8_caracteres(): void
    {
        $admin = $this->usuarioAdministrador();
        $objetivo = $this->crearUsuario('ClaveOriginalRP#2');

        $resultado = $this->restablecerEnSubproceso($admin, $objetivo, 'clave888');
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $objetivo]);
        self::assertTrue(
            password_verify('clave888', $hash->fetchColumn()),
            'Una contraseña de exactamente 8 caracteres debe quedar activa.'
        );
    }

    // ===================== 4) Cambio propio (PerfilController::actualizarPassword()) =====================

    public function test_cambio_propio_rechaza_contrasena_de_7_caracteres(): void
    {
        $usuarioId = $this->crearUsuario('ClaveActualPerfil#1');
        $this->autenticarComo($usuarioId);

        $_POST = [
            '_csrf_token' => 'token-prueba',
            'password_actual' => 'ClaveActualPerfil#1',
            'password_nueva' => 'clave77',
            'password_confirmacion' => 'clave77',
        ];
        $_SESSION['_csrf_token'] = 'token-prueba';

        ob_start();
        (new \Controlador\PerfilController())->actualizarPassword();
        $salida = ob_get_clean();

        self::assertStringContainsString('al menos 8', $salida);
    }

    public function test_cambio_propio_acepta_contrasena_de_8_caracteres(): void
    {
        $usuarioId = $this->crearUsuario('ClaveActualPerfil#2');

        $resultado = $this->cambiarPasswordPropiaEnSubproceso($usuarioId, 'ClaveActualPerfil#2', 'clave888');
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $usuarioId]);
        self::assertTrue(
            password_verify('clave888', $hash->fetchColumn()),
            'Una contraseña de exactamente 8 caracteres debe quedar activa.'
        );
    }

    /** Control de seguridad adicional conservado: la contraseña actual sigue siendo obligatoria y verificada. */
    public function test_cambio_propio_sigue_exigiendo_la_contrasena_actual_correcta(): void
    {
        $usuarioId = $this->crearUsuario('ClaveActualPerfil#3');
        $this->autenticarComo($usuarioId);

        $_POST = [
            '_csrf_token' => 'token-prueba',
            'password_actual' => 'contraseña-incorrecta',
            'password_nueva' => 'clave888',
            'password_confirmacion' => 'clave888',
        ];
        $_SESSION['_csrf_token'] = 'token-prueba';

        ob_start();
        (new \Controlador\PerfilController())->actualizarPassword();
        $salida = ob_get_clean();

        self::assertStringContainsString('no es correcta', $salida);

        $hash = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $hash->execute(['id' => $usuarioId]);
        self::assertTrue(password_verify('ClaveActualPerfil#3', $hash->fetchColumn()));
    }

    // ===================== Helpers =====================

    private function institucionReal(): int
    {
        $id = $this->pdo->query('SELECT id FROM instituciones LIMIT 1')->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere al menos una institución ya sembrada.');
        }

        return (int) $id;
    }

    private function usuarioAdministrador(): int
    {
        $id = $this->pdo->query(
            "SELECT u.id FROM users u
             INNER JOIN usuario_rol ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.rol_id
             WHERE r.slug = 'admin' AND u.activo = 1 LIMIT 1"
        )->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere al menos un usuario con rol admin ya sembrado.');
        }

        return (int) $id;
    }

    private function crearUsuario(string $password): int
    {
        $email = 'min-length-' . uniqid() . '@example.invalid';
        $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)'
        )->execute([
            'n' => 'Usuario Prueba Longitud Mínima',
            'e' => $email,
            'p' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => 'users', 'id' => $id];

        return $id;
    }

    private function autenticarComo(int $userId): void
    {
        $fila = $this->pdo->prepare('SELECT id, nombre, email FROM users WHERE id = :id');
        $fila->execute(['id' => $userId]);
        $usuario = $fila->fetch();

        $_SESSION['auth_user'] = [
            'id' => (int) $usuario['id'],
            'nombre' => $usuario['nombre'],
            'email' => $usuario['email'],
        ];
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function restablecerEnSubproceso(int $adminId, int $objetivoId, string $password): array
    {
        $admin = $this->pdo->prepare('SELECT id, nombre, email FROM users WHERE id = :id');
        $admin->execute(['id' => $adminId]);
        $datosAdmin = $admin->fetch();

        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '\Nucleo\Session::start();' . "\n"
            . '$_SESSION["auth_user"] = ' . var_export([
                'id' => (int) $datosAdmin['id'],
                'nombre' => $datosAdmin['nombre'],
                'email' => $datosAdmin['email'],
            ], true) . ';' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true)
                . ', "password" => ' . var_export($password, true)
                . ', "password_confirmacion" => ' . var_export($password, true) . '];' . "\n"
            . '(new \Controlador\UsuarioController())->restablecerPassword(' . var_export((string) $objetivoId, true) . ');' . "\n";

        return $this->ejecutarScriptEnSubproceso($script);
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function cambiarPasswordPropiaEnSubproceso(int $userId, string $actual, string $nueva): array
    {
        $usuario = $this->pdo->prepare('SELECT id, nombre, email FROM users WHERE id = :id');
        $usuario->execute(['id' => $userId]);
        $datosUsuario = $usuario->fetch();

        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '\Nucleo\Session::start();' . "\n"
            . '$_SESSION["auth_user"] = ' . var_export([
                'id' => (int) $datosUsuario['id'],
                'nombre' => $datosUsuario['nombre'],
                'email' => $datosUsuario['email'],
            ], true) . ';' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true)
                . ', "password_actual" => ' . var_export($actual, true)
                . ', "password_nueva" => ' . var_export($nueva, true)
                . ', "password_confirmacion" => ' . var_export($nueva, true) . '];' . "\n"
            . '(new \Controlador\PerfilController())->actualizarPassword();' . "\n";

        return $this->ejecutarScriptEnSubproceso($script);
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarScriptEnSubproceso(string $script): array
    {
        $rutaScript = storage_path('templates') . '/phpunit_minlength_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);
        @unlink($rutaScript);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
    }
}
