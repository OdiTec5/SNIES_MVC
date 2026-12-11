<?php

declare(strict_types=1);

namespace Tests\Seguridad;

use Nucleo\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthService;
use Servicio\PasswordResetService;

/**
 * SEC-003 (v1.2.0): revalidación de la sesión en cada petición.
 *
 * Política verificada:
 *  - Cuenta desactivada o eliminada  → todas sus sesiones dejan de ser válidas.
 *  - Contraseña cambiada (cualquier vía) → las sesiones anteriores dejan de ser
 *    válidas; quien la cambia para sí mismo conserva SOLO la sesión actual.
 *  - Impersonación → se validan el usuario objetivo y el administrador original.
 *  - Sesión sin huella (anterior a v1.2.0) → aceptada solo si la cuenta está
 *    activa, y sellada con la huella vigente.
 *  - Ninguna acción pública de controlador alcanza datos protegidos sin pasar
 *    por require_auth()/require_permission() (que usan AuthService::check()).
 *
 * Datos sintéticos en snies_mvc_test (guarda SEC-01); se eliminan al terminar.
 */
final class SesionRevalidacionTest extends TestCase
{
    private const DOMINIO = '@prueba-sec003.invalid';

    private PDO $pdo;

    /** @var list<int> */
    private array $usuarios = [];

    protected function setUp(): void
    {
        $this->pdo = Database::getConnection();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];

        foreach ($this->usuarios as $id) {
            $this->pdo->prepare('DELETE FROM actividad_log WHERE user_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM password_resets WHERE email = (SELECT email FROM users WHERE id = :id)')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $id]);
        }
    }

    private function crearUsuario(string $clave = 'ClaveSintetica#2026', bool $admin = false): int
    {
        $this->pdo->prepare('INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)')->execute([
            'n' => 'Usuario SEC-003',
            'e' => 'sec003.' . bin2hex(random_bytes(5)) . self::DOMINIO,
            'p' => password_hash($clave, PASSWORD_DEFAULT),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->usuarios[] = $id;

        if ($admin) {
            $rol = $this->pdo->query("SELECT id FROM roles WHERE slug = 'admin'")->fetchColumn();

            if ($rol === false) {
                self::markTestSkipped('snies_mvc_test sin el rol admin.');
            }

            $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:u, :r)')->execute(['u' => $id, 'r' => (int) $rol]);
        }

        return $id;
    }

    /** Lo mismo que AuthService::login() deja en la sesión. */
    private function sesionDe(int $id): array
    {
        $fila = $this->pdo->query('SELECT id, nombre, email, password FROM users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);

        return ['id' => (int) $fila['id'], 'nombre' => $fila['nombre'], 'email' => $fila['email'], 'huella' => AuthService::huella($fila['password'])];
    }

    private function valida(array $sesion, ?array $impersonacion = null): bool
    {
        $_SESSION = ['auth_user' => $sesion];

        if ($impersonacion !== null) {
            $_SESSION['impersonacion_admin_original'] = $impersonacion;
        }

        return (new AuthService())->check();
    }

    // 1. Uso normal ------------------------------------------------------------

    public function test_el_login_guarda_la_huella_y_un_usuario_activo_sigue_operando_normalmente(): void
    {
        $id = $this->crearUsuario('ClaveSintetica#2026');
        $email = (string) $this->pdo->query("SELECT email FROM users WHERE id = {$id}")->fetchColumn();

        // Proceso hijo con una sesión PHP real (login() regenera el ID de sesión).
        $dir = sys_get_temp_dir() . '/sec003_sesiones_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);

        try {
            $salida = self::hijo('require "tests/bootstrap.php"; session_save_path(' . var_export($dir, true) . '); session_start();'
                . '$a = new \Servicio\AuthService(); $ok = $a->login(' . var_export($email, true) . ', "ClaveSintetica#2026");'
                . '$h = $_SESSION["auth_user"]["huella"] ?? ""; $v = 0; for ($i = 0; $i < 3; $i++) { $v += (int) $a->check(); }'
                . 'echo "|LOGIN=", $ok ? "ok" : "no", "|HUELLA=", $h, "|VALIDAS=", $v;');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }

        self::assertStringContainsString('|LOGIN=ok', $salida, $salida);
        self::assertStringContainsString('|HUELLA=' . $this->sesionDe($id)['huella'], $salida, 'La sesión guarda la huella vigente.');
        self::assertStringNotContainsString('$2y$', $salida, 'La sesión no contiene el hash de la contraseña.');
        self::assertStringContainsString('|VALIDAS=3', $salida, 'Peticiones sucesivas de un usuario activo siguen siendo válidas.');
    }

    // 2. Desactivación -----------------------------------------------------------

    public function test_desactivar_la_cuenta_invalida_todas_sus_sesiones_simultaneas(): void
    {
        $id = $this->crearUsuario();
        $sesionA = $this->sesionDe($id);
        $sesionB = $this->sesionDe($id);

        self::assertTrue($this->valida($sesionA));
        self::assertTrue($this->valida($sesionB));

        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $id]);

        self::assertFalse($this->valida($sesionA), 'Sesión A revocada.');
        self::assertSame([], $_SESSION, 'La sesión revocada se vacía en el servidor.');
        self::assertFalse($this->valida($sesionB), 'Sesión B (otro equipo) revocada.');

        $registros = (int) $this->pdo->query("SELECT COUNT(*) FROM actividad_log WHERE user_id = {$id} AND accion = 'sesion_invalidada'")->fetchColumn();
        self::assertGreaterThanOrEqual(1, $registros, 'La revocación queda registrada.');
    }

    public function test_cuenta_eliminada_invalida_la_sesion(): void
    {
        $id = $this->crearUsuario();
        $sesion = $this->sesionDe($id);
        $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $id]);

        self::assertFalse($this->valida($sesion));
    }

    public function test_require_permission_y_require_auth_dependen_de_la_revalidacion(): void
    {
        $id = $this->crearUsuario();
        $sesion = $this->sesionDe($id);
        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $id]);

        // require_auth()/require_permission() terminan con redirect()/exit: se
        // verifica en un proceso hijo que una sesión revocada nunca llega al recurso.
        $codigo = 'require "tests/bootstrap.php";'
            . '$_SESSION = ["auth_user" => ' . var_export($sesion, true) . '];'
            . 'register_shutdown_function(function () { echo "|LLEGO=", isset($GLOBALS["llego"]) ? "si" : "no"; });'
            . 'require_permission("dashboard.ver"); $GLOBALS["llego"] = true;';

        $salida = self::hijo($codigo);

        self::assertStringContainsString('|LLEGO=no', $salida, 'La ruta protegida no se ejecuta con una sesión revocada.');
    }

    // 3. Cambio y restablecimiento de contraseña --------------------------------

    public function test_cambiar_la_contrasena_invalida_las_sesiones_anteriores(): void
    {
        $id = $this->crearUsuario();
        $sesionAntigua = $this->sesionDe($id);

        $this->pdo->prepare('UPDATE users SET password = :p WHERE id = :id')
            ->execute(['p' => password_hash('OtraClave#2026', PASSWORD_DEFAULT), 'id' => $id]);

        self::assertFalse($this->valida($sesionAntigua));
        self::assertTrue($this->valida($this->sesionDe($id)), 'Una sesión iniciada con la contraseña nueva es válida.');
    }

    public function test_mi_perfil_conserva_la_sesion_actual_e_invalida_las_demas(): void
    {
        $id = $this->crearUsuario('ClaveSintetica#2026');
        $sesion = $this->sesionDe($id);

        $codigo = 'require "tests/bootstrap.php";'
            . '$s = ' . var_export($sesion, true) . ';'
            . '$_SESSION = ["auth_user" => $s, "_csrf_token" => "t-sec003"];'
            . '$_POST = ["_csrf_token" => "t-sec003", "password_actual" => "ClaveSintetica#2026", "password_nueva" => "NuevaClave#2026x", "password_confirmacion" => "NuevaClave#2026x"];'
            . 'register_shutdown_function(function () use ($s) {'
            . '  $actual = (new \Servicio\AuthService())->check();'
            . '  $_SESSION = ["auth_user" => $s]; $otra = (new \Servicio\AuthService())->check();'
            . '  echo "|ACTUAL=", $actual ? "valida" : "revocada", "|OTRA=", $otra ? "valida" : "revocada";'
            . '});'
            . '(new \Controlador\PerfilController())->actualizarPassword();';

        $salida = self::hijo($codigo);

        self::assertStringContainsString('|ACTUAL=valida', $salida, 'Quien cambia su contraseña conserva su sesión.');
        self::assertStringContainsString('|OTRA=revocada', $salida, 'Las demás sesiones de la cuenta se invalidan.');
    }

    public function test_restablecimiento_administrativo_invalida_las_sesiones_del_usuario_y_conserva_la_del_administrador(): void
    {
        $admin = $this->crearUsuario('ClaveAdmin#2026', true);
        $objetivo = $this->crearUsuario();
        $sesionAdmin = $this->sesionDe($admin);
        $sesionObjetivo = $this->sesionDe($objetivo);

        $salida = self::hijo($this->guionRestablecer($sesionAdmin, $objetivo, $sesionObjetivo));

        self::assertStringContainsString('|ADMIN=valida', $salida, 'El administrador sigue operando.');
        self::assertStringContainsString('|OTRA=revocada', $salida, 'El usuario restablecido pierde sus sesiones.');
        self::assertTrue(password_verify('Restablecida#2026', (string) $this->pdo->query("SELECT password FROM users WHERE id = {$objetivo}")->fetchColumn()), 'El restablecimiento por el administrador funciona (procedimiento SEC-006).');
    }

    public function test_el_administrador_que_restablece_su_propia_contrasena_conserva_solo_la_sesion_actual(): void
    {
        $admin = $this->crearUsuario('ClaveAdmin#2026', true);
        $sesionAdmin = $this->sesionDe($admin);

        $salida = self::hijo($this->guionRestablecer($sesionAdmin, $admin, $sesionAdmin));

        self::assertStringContainsString('|ADMIN=valida', $salida);
        self::assertStringContainsString('|OTRA=revocada', $salida, 'Su otra sesión (otro equipo) se invalida.');
    }

    public function test_el_restablecimiento_por_enlace_invalida_las_sesiones(): void
    {
        $id = $this->crearUsuario();
        $sesion = $this->sesionDe($id);
        $email = (string) $this->pdo->query("SELECT email FROM users WHERE id = {$id}")->fetchColumn();
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO password_resets (email, token_hash, expires_at) VALUES (:e, :h, DATE_ADD(NOW(), INTERVAL 30 MINUTE))')
            ->execute(['e' => $email, 'h' => hash('sha256', $token)]);

        self::assertTrue((new PasswordResetService())->restablecer($token, 'PorEnlace#2026'));
        self::assertFalse($this->valida($sesion));
    }

    // 4. Impersonación -----------------------------------------------------------

    public function test_impersonacion_se_corta_si_se_desactiva_el_objetivo_o_el_administrador(): void
    {
        $admin = $this->crearUsuario('ClaveAdmin#2026', true);
        $objetivo = $this->crearUsuario();
        $estado = ['admin' => $this->sesionDe($admin), 'objetivo' => $this->sesionDe($objetivo)];

        self::assertTrue($this->valida($this->sesionDe($objetivo), $estado));

        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $objetivo]);
        self::assertFalse($this->valida($this->sesionDe($objetivo), $estado), 'Objetivo desactivado.');

        $this->pdo->prepare('UPDATE users SET activo = 1 WHERE id = :id')->execute(['id' => $objetivo]);
        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $admin]);
        self::assertFalse($this->valida($this->sesionDe($objetivo), $estado), 'Administrador original desactivado.');
    }

    // 5. Transición de sesiones anteriores a v1.2.0 --------------------------------

    public function test_sesion_sin_huella_solo_se_acepta_si_la_cuenta_esta_activa_y_queda_sellada(): void
    {
        $id = $this->crearUsuario();
        $heredada = array_diff_key($this->sesionDe($id), ['huella' => true]);

        self::assertTrue($this->valida($heredada));
        self::assertSame($this->sesionDe($id)['huella'], $_SESSION['auth_user']['huella'], 'Queda sellada con la huella vigente.');

        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $id]);
        self::assertFalse($this->valida($heredada));
    }

    public function test_sin_sesion_no_hay_acceso(): void
    {
        $_SESSION = [];
        self::assertFalse((new AuthService())->check());
        $_SESSION = ['auth_user' => 'no-es-un-array'];
        self::assertFalse((new AuthService())->check());
    }

    // 6. Ninguna acción protegida omite la autenticación ----------------------------

    public function test_toda_accion_publica_de_controlador_exige_autenticacion_salvo_las_publicas_declaradas(): void
    {
        $publicas = [
            'AuthController' => ['showLogin', 'login', 'logout', 'recuperarForm', 'recuperarEnviar', 'restablecerForm', 'restablecerGuardar'],
            'SolicitudRegistroController' => ['crear', 'store'],
        ];
        $sinControl = [];

        foreach (glob(dirname(__DIR__, 2) . '/controlador/*Controller.php') as $archivo) {
            $clase = basename($archivo, '.php');
            $codigo = (string) file_get_contents($archivo);
            $cuerpos = self::cuerposDeMetodos($codigo);

            foreach ($cuerpos as $metodo => [$visibilidad, $cuerpo]) {
                if ($visibilidad !== 'public' || $metodo === '__construct' || in_array($metodo, $publicas[$clase] ?? [], true)) {
                    continue;
                }

                if (!self::exigeAutenticacion($cuerpo, $cuerpos, [])) {
                    $sinControl[] = "{$clase}::{$metodo}";
                }
            }
        }

        self::assertSame([], $sinControl, 'Acciones públicas sin require_auth()/require_permission().');
    }

    /** @return array<string, array{0:string,1:string}> */
    private static function cuerposDeMetodos(string $codigo): array
    {
        $metodos = [];
        preg_match_all('/(public|private|protected)\s+(?:static\s+)?function\s+(\w+)\s*\([^)]*\)[^{]*\{/', $codigo, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($m as $coincidencia) {
            $inicio = $coincidencia[0][1] + strlen($coincidencia[0][0]);
            $nivel = 1;

            for ($i = $inicio; $i < strlen($codigo) && $nivel > 0; $i++) {
                $nivel += $codigo[$i] === '{' ? 1 : ($codigo[$i] === '}' ? -1 : 0);
            }

            $metodos[$coincidencia[2][0]] = [$coincidencia[1][0], substr($codigo, $inicio, $i - $inicio)];
        }

        return $metodos;
    }

    /** El método (o un método propio al que delega) llama a require_auth/require_permission. */
    private static function exigeAutenticacion(string $cuerpo, array $cuerpos, array $visitados): bool
    {
        if (preg_match('/\brequire_(auth|permission)\s*\(/', $cuerpo) === 1) {
            return true;
        }

        // Delegación pura: el cuerpo es una única llamada a otro método propio que
        // sí exige autenticación (p. ej. mostrar() → plantillas(), activar() → cambiarEstado()).
        $sinComentarios = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $cuerpo);

        if (preg_match('/^\s*(?:return\s+)?\$this->(\w+)\s*\([^;]*\);\s*\}?\s*$/s', $sinComentarios, $m) === 1) {
            $metodo = $m[1];

            return isset($cuerpos[$metodo]) && !in_array($metodo, $visitados, true)
                && self::exigeAutenticacion($cuerpos[$metodo][1], $cuerpos, [...$visitados, $metodo]);
        }

        return false;
    }

    // ---------------------------------------------------------------------------

    private function guionRestablecer(array $sesionAdmin, int $objetivo, array $otraSesion): string
    {
        return 'require "tests/bootstrap.php";'
            . '$_SESSION = ["auth_user" => ' . var_export($sesionAdmin, true) . ', "_csrf_token" => "t-sec003"];'
            . '$_POST = ["_csrf_token" => "t-sec003", "password" => "Restablecida#2026", "password_confirmacion" => "Restablecida#2026"];'
            . '$otra = ' . var_export($otraSesion, true) . ';'
            . 'register_shutdown_function(function () use ($otra) {'
            . '  $admin = (new \Servicio\AuthService())->check();'
            . '  $_SESSION = ["auth_user" => $otra]; $o = (new \Servicio\AuthService())->check();'
            . '  echo "|ADMIN=", $admin ? "valida" : "revocada", "|OTRA=", $o ? "valida" : "revocada";'
            . '});'
            . '(new \Controlador\UsuarioController())->restablecerPassword("' . $objetivo . '");';
    }

    /** Proceso hijo que hereda el entorno aislado (snies_test / snies_mvc_test). */
    private static function hijo(string $codigo): string
    {
        $proceso = proc_open([PHP_BINARY, '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, dirname(__DIR__, 2));
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);
        proc_close($proceso);

        return $salida;
    }
}
