<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\ImpersonacionService;

/**
 * "Mi perfil": datos propios de solo lectura (nombre, correo,
 * institución, dependencia, roles) + cambio de la propia contraseña.
 * No reutiliza el formulario administrativo de usuarios.gestionar:
 * aquí un usuario cualquiera actúa solo sobre sí mismo, exigiendo su
 * contraseña actual, en vez del flujo de un administrador sobre otros.
 */
class PerfilController extends Controller
{
    /**
     * Corrección puntual "Unificación de longitud mínima de contraseña":
     * mínimo unificado en 8 caracteres en los 4 procesos de creación/
     * modificación/recuperación de contraseña del proyecto (registro,
     * creación y restablecimiento administrativos, cambio propio y
     * recuperación por correo) — el valor de 12 que había aquí (de un
     * sprint de seguridad anterior) quedó inconsistente con
     * AuthController.php tras un merge y nunca se propagó a los demás.
     * No se tocan contraseñas ya existentes, solo la validación de
     * contraseñas NUEVAS.
     */
    private const PASSWORD_MIN = 8;

    public function mostrar(): void
    {
        require_auth();

        $usuario = $this->usuarioActual();

        $this->view('perfil.index', [
            'usuario' => $usuario,
            'roles' => (new AuthorizationService())->rolesFor((int) $usuario['id']),
            'errores' => [],
        ]);
    }

    public function actualizarPassword(): void
    {
        require_auth();

        // Sprint de impersonación, sección 5: durante una impersonación,
        // `$_SESSION['auth_user']` ES el usuario objetivo — sin este
        // bloqueo, el administrador podría cambiar la contraseña del
        // objetivo a través de "Mi perfil" en vez de la suya propia. Se
        // bloquea explícitamente, sin importar qué usuario esté activo.
        if ((new ImpersonacionService())->activa()) {
            http_response_code(403);
            echo 'No se puede cambiar la contraseña del usuario objetivo durante una sesión de impersonación.';

            return;
        }

        $this->verifyCsrfOrFail();

        $usuario = $this->usuarioActual();

        $actual = (string) ($_POST['password_actual'] ?? '');
        $nueva = (string) ($_POST['password_nueva'] ?? '');
        $confirmacion = (string) ($_POST['password_confirmacion'] ?? '');

        $errores = [];

        if (!password_verify($actual, $usuario['password'])) {
            $errores['password_actual'] = 'La contraseña actual no es correcta.';
        }

        if (mb_strlen($nueva) < self::PASSWORD_MIN) {
            $errores['password_nueva'] = 'La nueva contraseña debe tener al menos ' . self::PASSWORD_MIN . ' caracteres.';
        } elseif ($nueva !== $confirmacion) {
            $errores['password_nueva'] = 'Las contraseñas no coinciden.';
        }

        if ($errores !== []) {
            $this->view('perfil.index', [
                'usuario' => $usuario,
                'roles' => (new AuthorizationService())->rolesFor((int) $usuario['id']),
                'errores' => $errores,
            ]);

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE users SET password = :password WHERE id = :id')
            ->execute(['password' => password_hash($nueva, PASSWORD_DEFAULT), 'id' => $usuario['id']]);

        // SEC-003: esta sesión continúa (huella e ID nuevos); las demás sesiones
        // de la cuenta quedan invalidadas en su siguiente petición.
        (new AuthService())->renovarSesionTrasCambioDeContrasena();

        ActivityLogger::log(
            (int) $usuario['id'],
            'user_password_reset',
            'users',
            (int) $usuario['id'],
            'Contraseña actualizada por el propio usuario desde "Mi perfil".'
        );

        redirect('/perfil');
    }

    /**
     * @return array<string,mixed>
     */
    private function usuarioActual(): array
    {
        $user = (new AuthService())->user();

        $stmt = Database::getConnection()->prepare(
            'SELECT u.*, i.nombre AS institucion_nombre, d.nombre AS dependencia_nombre
             FROM users u
             LEFT JOIN instituciones i ON i.id = u.institucion_id
             LEFT JOIN dependencias d ON d.id = u.dependencia_id
             WHERE u.id = :id'
        );
        $stmt->execute(['id' => $user['id']]);

        return $stmt->fetch();
    }
}
