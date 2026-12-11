<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;
use Nucleo\Session;

/**
 * Autenticación por email + contraseña sobre la tabla `users`, usando
 * sesión PHP nativa. No conoce HTTP ni vistas: los controladores deciden
 * qué hacer con el resultado.
 */
class AuthService
{
    private const SESSION_KEY = 'auth_user';

    /** Misma clave que Servicio\ImpersonacionService::SESSION_KEY. */
    private const CLAVE_IMPERSONACION = 'impersonacion_admin_original';

    private static ?string $dummyHash = null;

    public function login(string $email, string $password): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT id, nombre, email, password, activo FROM users WHERE email = :email LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        // Se verifica siempre contra un hash (real o señuelo) para que el
        // tiempo de respuesta no delate si el correo existe o no.
        $hashToVerify = $user !== false ? $user['password'] : self::dummyHash();
        $passwordOk = password_verify($password, $hashToVerify);

        if ($user === false || (int) $user['activo'] !== 1 || !$passwordOk) {
            $this->logActivity($user !== false ? (int) $user['id'] : null, 'login_fallido', 'Credenciales inválidas.');

            return false;
        }

        Session::regenerate();

        $_SESSION[self::SESSION_KEY] = [
            'id' => (int) $user['id'],
            'nombre' => $user['nombre'],
            'email' => $user['email'],
            'huella' => self::huella((string) $user['password']),
        ];

        $this->logActivity((int) $user['id'], 'login_exitoso', null);

        return true;
    }

    /**
     * SEC-003: huella de la credencial vigente guardada en la sesión. Se
     * deriva del hash almacenado (nunca de la contraseña) y no lo expone: si
     * la contraseña cambia, la huella cambia y las sesiones anteriores dejan
     * de ser válidas.
     */
    public static function huella(string $hashAlmacenado): string
    {
        return hash('sha256', 'pvs-sesion|' . $hashAlmacenado);
    }

    /**
     * SEC-003: tras cambiar la propia contraseña (Mi perfil o restablecimiento
     * administrativo sobre la propia cuenta), la sesión ACTUAL se conserva con
     * la huella nueva y un identificador de sesión nuevo; las demás sesiones de
     * la cuenta quedan invalidadas porque conservan la huella anterior.
     */
    public function renovarSesionTrasCambioDeContrasena(): void
    {
        $sesion = $_SESSION[self::SESSION_KEY] ?? null;

        if (!is_array($sesion) || !isset($sesion['id'])) {
            return;
        }

        $huella = $this->huellaVigente((int) $sesion['id'], null);

        if ($huella === null) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::regenerate();
        }

        $_SESSION[self::SESSION_KEY]['huella'] = $huella;
    }

    public function logout(): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->logActivity($user['id'], 'logout', null);
        }

        Session::destroy();
    }

    /**
     * SEC-003: una sesión solo es válida si, EN ESTA PETICIÓN, la cuenta sigue
     * existiendo, está activa y su contraseña no cambió desde que se emitió la
     * sesión (huella). Durante una impersonación se valida además al
     * administrador original. Cualquier fallo invalida la sesión completa.
     * require_auth()/require_permission() pasan por aquí, así que ninguna ruta
     * protegida puede alcanzarse con una sesión revocada.
     *
     * Sesiones emitidas antes de esta versión (sin huella): se aceptan solo si
     * la cuenta está activa y quedan selladas con la huella vigente en ese
     * momento (transición única; el contenido de la sesión vive en el servidor).
     */
    public function check(): bool
    {
        $sesion = $_SESSION[self::SESSION_KEY] ?? null;

        if (!is_array($sesion) || !isset($sesion['id'])) {
            return false;
        }

        $huella = $this->huellaVigente((int) $sesion['id'], $sesion['huella'] ?? null);

        if ($huella === null) {
            $this->invalidarSesion((int) $sesion['id'], 'cuenta inactiva, inexistente o con contraseña cambiada');

            return false;
        }

        $_SESSION[self::SESSION_KEY]['huella'] = $huella;

        $admin = $_SESSION[self::CLAVE_IMPERSONACION]['admin'] ?? null;

        if (is_array($admin) && isset($admin['id'])) {
            $huellaAdmin = $this->huellaVigente((int) $admin['id'], $admin['huella'] ?? null);

            if ($huellaAdmin === null) {
                $this->invalidarSesion((int) $admin['id'], 'administrador de la impersonación inactivo o con contraseña cambiada');

                return false;
            }

            $_SESSION[self::CLAVE_IMPERSONACION]['admin']['huella'] = $huellaAdmin;
        }

        return true;
    }

    /** Huella vigente si la cuenta existe, está activa y (si se indica) coincide con la de la sesión. */
    private function huellaVigente(int $userId, ?string $huellaSesion): ?string
    {
        $stmt = Database::getConnection()->prepare('SELECT activo, password FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $fila = $stmt->fetch();

        if ($fila === false || (int) $fila['activo'] !== 1) {
            return null;
        }

        $actual = self::huella((string) $fila['password']);

        if ($huellaSesion !== null && !hash_equals($actual, (string) $huellaSesion)) {
            return null;
        }

        return $actual;
    }

    /**
     * Fallo cerrado: primero se elimina la sesión; el registro de actividad es
     * posterior y su eventual fallo nunca reabre el acceso.
     */
    private function invalidarSesion(int $userId, string $motivo): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            Session::destroy();
        }

        try {
            $stmt = Database::getConnection()->prepare('SELECT 1 FROM users WHERE id = :id');
            $stmt->execute(['id' => $userId]);
            $existe = $stmt->fetchColumn() !== false;

            $this->logActivity(
                $existe ? $userId : null,
                'sesion_invalidada',
                'Sesión cerrada por el servidor (usuario #' . $userId . '): ' . $motivo . '.'
            );
        } catch (\Throwable $e) {
            error_log('[' . date('Y-m-d H:i:s') . '] AuthService: no fue posible registrar una invalidación de sesión: ' . $e::class . "\n", 3, storage_path('logs/app.log'));
        }
    }

    /**
     * @return array{id:int,nombre:string,email:string}|null
     */
    public function user(): ?array
    {
        return $_SESSION[self::SESSION_KEY] ?? null;
    }

    private function logActivity(?int $userId, string $accion, ?string $descripcion): void
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'INSERT INTO actividad_log (user_id, accion, descripcion, ip)
             VALUES (:user_id, :accion, :descripcion, :ip)'
        );

        $stmt->execute([
            'user_id' => $userId,
            'accion' => $accion,
            'descripcion' => $descripcion,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    }

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= password_hash('contraseña-senuelo-para-tiempo-constante', PASSWORD_DEFAULT);
    }
}
