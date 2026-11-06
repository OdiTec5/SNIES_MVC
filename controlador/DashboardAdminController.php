<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\Dashboard\ProgresoReinicioService;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fase 5: única acción administrativa — "Reiniciar
 * progreso de plantillas". Separado de `DashboardController` (que solo
 * LEE y presenta) a propósito, igual que `ManualAdminController` está
 * separado de `ManualController`: este sí escribe.
 *
 * Protegido en backend con 'configuraciones.gestionar' (no solo
 * ocultando el botón en la vista) — un operador que intente esta ruta
 * directamente recibe 403, igual que cualquier otra acción administrativa
 * de este proyecto.
 */
class DashboardAdminController extends Controller
{
    public function reiniciarProgreso(): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $usuario = (new AuthService())->user();
        (new ProgresoReinicioService())->reiniciar($usuario['id'] ?? null);

        redirect('/dashboard');
    }
}
