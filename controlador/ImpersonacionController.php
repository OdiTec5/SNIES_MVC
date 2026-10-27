<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\ImpersonacionService;

/**
 * Impersonación de usuarios por el superadministrador (Sprint "Gestión
 * integral de usuarios..."). Toda la autorización se verifica aquí, en el
 * servidor, en cada acción — nunca se confía en que el botón "Ingresar
 * como usuario" esté oculto en la vista para usuarios no autorizados.
 */
class ImpersonacionController extends Controller
{
    /**
     * POST /admin/usuarios/{id}/impersonar — inicia el modo de
     * impersonación sobre el usuario indicado.
     */
    public function iniciar(string $id): void
    {
        require_permission('usuarios.gestionar');
        $this->verifyCsrfOrFail();

        $impersonacion = new ImpersonacionService();

        // No se puede iniciar una impersonación anidada: si la sesión
        // actual YA es una impersonación, se rechaza sin excepción, sin
        // importar qué permisos tenga el usuario objetivo actual.
        if ($impersonacion->activa()) {
            http_response_code(403);
            echo 'No se puede iniciar una impersonación dentro de otra sesión ya impersonada.';

            return;
        }

        $admin = (new AuthService())->user();
        $authz = new AuthorizationService();

        // Solo el rol admin (único rol con privilegio administrativo
        // global real en este proyecto) puede iniciar una impersonación,
        // además del permiso 'usuarios.gestionar' ya exigido arriba.
        if ($admin === null || !$authz->hasRole((int) $admin['id'], 'admin')) {
            http_response_code(403);
            echo 'Solo un administrador puede iniciar una sesión de impersonación.';

            return;
        }

        $objetivoId = (int) $id;
        $objetivo = $this->buscarUsuario($objetivoId);

        if ($objetivo === null) {
            http_response_code(404);
            echo 'Usuario no encontrado.';

            return;
        }

        if ((int) $admin['id'] === $objetivoId) {
            http_response_code(403);
            echo 'No puede impersonarse a sí mismo.';

            return;
        }

        if (!$impersonacion->elegible($objetivo, $authz)) {
            http_response_code(403);
            echo 'Esta cuenta no es elegible para impersonación: debe estar activa y no tener el rol administrativo.';

            return;
        }

        $impersonacion->iniciar($admin, $objetivo);

        redirect('/dashboard');
    }

    /**
     * POST /impersonacion/finalizar — termina la impersonación activa y
     * restaura la identidad original del administrador. Deliberadamente
     * exige solo `require_auth()` (no `require_permission('usuarios.gestionar')`):
     * durante la impersonación la sesión activa es la del usuario objetivo,
     * que normalmente NO tiene ese permiso, y esta es la única acción que
     * la spec exige mantener disponible pase lo que pase (sección 6).
     * La comprobación real de seguridad es que `finalizar()` solo actúa si
     * `$_SESSION` contiene de verdad un estado de impersonación.
     */
    public function finalizar(): void
    {
        require_auth();
        $this->verifyCsrfOrFail();

        $resultado = (new ImpersonacionService())->finalizar();

        if ($resultado === null) {
            http_response_code(409);
            echo 'No hay ninguna sesión de impersonación activa que finalizar.';

            return;
        }

        redirect('/admin/usuarios');
    }

    private function buscarUsuario(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $usuario = $stmt->fetch();

        return $usuario === false ? null : $usuario;
    }
}
