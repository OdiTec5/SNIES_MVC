<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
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

        $this->view('plantillas_catalogo.publico', [
            'modulos' => $modulos,
        ]);
    }
}
