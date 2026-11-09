<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Sprint "Rediseño institucional del login...", Funcionalidad C:
 * recuperación de contraseña por correo. Única pieza de este sprint que
 * necesitó autorización explícita del usuario para crear una tabla
 * nueva (`password_resets`) — el esquema no tenía ninguna reutilizable
 * (ver AUDITORÍA previa a esta implementación).
 *
 * Reglas de seguridad de esta clase (todas del propio encargo):
 *  - Nunca revela si un correo está registrado: `solicitar()` hace
 *    exactamente el mismo trabajo visible (desde fuera) exista o no la
 *    cuenta; el llamador (AuthController) siempre muestra el mismo
 *    mensaje genérico sin importar el resultado.
 *  - El token es aleatorio (random_bytes, 32 bytes = 256 bits) y de un
 *    solo uso: se marca `used_at` al consumirse y una nueva solicitud
 *    invalida (no borra, por trazabilidad) cualquier token anterior sin
 *    usar del mismo correo.
 *  - Solo se guarda el HASH (sha256) del token — el valor real solo
 *    viaja en el enlace de correo y en memoria durante la petición que
 *    lo genera o lo valida.
 *  - Expiración corta (ver VENTANA_MINUTOS) validada en el servidor en
 *    cada lectura, nunca confiando en el cliente.
 *  - La contraseña nueva se valida y se guarda exactamente igual que en
 *    el resto del proyecto (password_hash()/PASSWORD_DEFAULT, mismo
 *    mínimo de caracteres que PerfilController/UsuarioController — ver
 *    nota en AuthController sobre la discrepancia con el enunciado del
 *    sprint, que asumía un mínimo de 12 que no existe en este código).
 */
class PasswordResetService
{
    private const VENTANA_MINUTOS = 60;

    public function solicitar(string $email, ?string $ip): void
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :email AND activo = 1 LIMIT 1');
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if ($user === false) {
            // Ningún efecto observable: ni fila nueva, ni correo, ni
            // diferencia de comportamiento respecto al caso "sí existe"
            // desde el punto de vista del llamador.
            return;
        }

        $pdo->prepare(
            'UPDATE password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL'
        )->execute(['email' => $email]);

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $pdo->prepare(
            'INSERT INTO password_resets (email, token_hash, ip, expires_at)
             VALUES (:email, :token_hash, :ip, DATE_ADD(NOW(), INTERVAL :ventana MINUTE))'
        )->execute([
            'email' => $email,
            'token_hash' => $tokenHash,
            'ip' => $ip,
            'ventana' => self::VENTANA_MINUTOS,
        ]);

        $enlace = url('login/restablecer') . '?token=' . $token;

        (new MailService())->enviar(
            $email,
            'Recuperación de contraseña — Prevalidador SNIES/HECAA',
            "Se solicitó restablecer la contraseña de esta cuenta.\n\n"
                . "Si usted hizo esta solicitud, use el siguiente enlace (válido por "
                . self::VENTANA_MINUTOS . " minutos, un solo uso):\n{$enlace}\n\n"
                . "Si usted no la solicitó, ignore este mensaje: su contraseña actual sigue siendo válida."
        );

        ActivityLogger::log(
            (int) $user['id'],
            'password_reset_solicitado',
            'users',
            (int) $user['id'],
            'Solicitud de recuperación de contraseña por correo.'
        );
    }

    /**
     * @return array{email:string}|null
     */
    public function validarToken(string $token): ?array
    {
        $tokenHash = hash('sha256', $token);

        $stmt = Database::getConnection()->prepare(
            'SELECT pr.email
             FROM password_resets pr
             INNER JOIN users u ON u.email = pr.email AND u.activo = 1
             WHERE pr.token_hash = :token_hash
               AND pr.used_at IS NULL
               AND pr.expires_at > NOW()
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $fila = $stmt->fetch();

        return $fila === false ? null : ['email' => $fila['email']];
    }

    public function restablecer(string $token, string $nuevaPassword): bool
    {
        $pdo = Database::getConnection();
        $datos = $this->validarToken($token);

        if ($datos === null) {
            return false;
        }

        $tokenHash = hash('sha256', $token);

        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'UPDATE password_resets SET used_at = NOW()
                 WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > NOW()'
            );
            $stmt->execute(['token_hash' => $tokenHash]);

            if ($stmt->rowCount() !== 1) {
                // Otra petición concurrente ya consumió este mismo token
                // entre la validación y este UPDATE — se trata igual que
                // un token inválido, nunca se actualiza la contraseña.
                $pdo->rollBack();

                return false;
            }

            $userStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email AND activo = 1 LIMIT 1');
            $userStmt->execute(['email' => $datos['email']]);
            $user = $userStmt->fetch();

            if ($user === false) {
                $pdo->rollBack();

                return false;
            }

            $pdo->prepare('UPDATE users SET password = :password WHERE id = :id')->execute([
                'password' => password_hash($nuevaPassword, PASSWORD_DEFAULT),
                'id' => $user['id'],
            ]);

            // Invalida cualquier otro token sin usar del mismo correo:
            // tras un restablecimiento exitoso, un enlace anterior no
            // debe seguir siendo válido.
            $pdo->prepare(
                'UPDATE password_resets SET used_at = NOW() WHERE email = :email AND used_at IS NULL'
            )->execute(['email' => $datos['email']]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        ActivityLogger::log(
            (int) $user['id'],
            'password_reset_completado',
            'users',
            (int) $user['id'],
            'Contraseña restablecida mediante enlace de recuperación por correo.'
        );

        return true;
    }
}
