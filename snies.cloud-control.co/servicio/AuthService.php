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
        ];

        $this->logActivity((int) $user['id'], 'login_exitoso', null);

        return true;
    }

    public function logout(): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->logActivity($user['id'], 'logout', null);
        }

        Session::destroy();
    }

    public function check(): bool
    {
        return isset($_SESSION[self::SESSION_KEY]);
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
