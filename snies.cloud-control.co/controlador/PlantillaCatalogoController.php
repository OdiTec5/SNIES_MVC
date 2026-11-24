<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\PlantillaCatalogoService;

/**
 * Pantallas de CONSULTA agrupada por módulo (administrativa y de
 * usuario). No crea/edita nada por sí mismo: las acciones de gestión
 * (crear módulo/plantilla/versión, activar, descargar) siguen siendo las
 * rutas ya existentes de Fase 4 — esta pantalla solo enlaza a ellas.
 */
class PlantillaCatalogoController extends Controller
{
    /**
     * GET /admin/plantillas — pantalla ADMINISTRATIVA: catálogo completo
     * (incluye módulos y plantillas inactivos) con controles de gestión.
     * Exige la capacidad de gestión real, no solo de consulta — esta es
     * la separación explícita entre administración y uso operativo.
     */
    public function admin(): void
    {
        require_permission('plantillas_versiones.gestionar');

        $modulos = (new PlantillaCatalogoService())->modulosConPlantillas(soloActivos: false);

        $this->view('plantillas_catalogo.admin', [
            'modulos' => $modulos,
            'puedeGestionar' => true,
        ]);
    }

    /**
     * GET /plantillas — catálogo público/operativo: solo módulos y
     * plantillas activos, sin ningún control de administración.
     */
    public function publico(): void
    {
        require_permission('plantillas.ver');

        $modulos = (new PlantillaCatalogoService())->modulosConPlantillas(soloActivos: true);

        // Sprint 2: un usuario NO administrador no ve las plantillas que
        // la lista cerrada de su módulo no permite (p. ej. "Empresas de la
        // IES" en Participantes) — misma regla que ya aplica el backend
        // en AuthorizationService::estaAutorizadoParaPlantilla(), que
        // sigue protegiendo la descarga aunque alguien llegue por URL
        // directa. Esto solo evita mostrar tarjetas inaccesibles; los
        // contadores del módulo se recalculan sobre lo visible.
        $userId = (int) (new AuthService())->user()['id'];
        $authz = new AuthorizationService();

        if (!$authz->hasRole($userId, 'admin')) {
            foreach ($modulos as &$modulo) {
                $visibles = array_values(array_filter(
                    $modulo['plantillas'],
                    static fn (array $p): bool => $authz->plantillaPermitidaPorModulo($modulo['slug'], $p['slug'])
                ));
                $cargadas = count(array_filter($visibles, static fn (array $p): bool => $p['version_activa_id'] !== null));

                $modulo['plantillas'] = $visibles;
                $modulo['total_plantillas'] = count($visibles);
                $modulo['plantillas_cargadas'] = $cargadas;
                $modulo['plantillas_pendientes'] = count($visibles) - $cargadas;
            }
            unset($modulo);
        }

        $this->view('plantillas_catalogo.publico', [
            'modulos' => $modulos,
        ]);
    }
}
