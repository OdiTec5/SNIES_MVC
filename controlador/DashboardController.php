<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\DocumentoAyudaService;
use Servicio\PlantillaCatalogoService;

class DashboardController extends Controller
{
    public function index(): void
    {
        require_permission('dashboard.ver');

        $user = (new AuthService())->user();
        $roles = (new AuthorizationService())->rolesFor((int) $user['id']);
        $estadisticas = (new PlantillaCatalogoService())->estadisticasGlobales();
        $documentoAyudaService = new DocumentoAyudaService();

        $this->view('dashboard.index', [
            'user' => $user,
            'roles' => $roles,
            'estadisticas' => $estadisticas,
            'metricasSistema' => $this->metricasSistema(),
            'manualValidacionDisponible' => $documentoAyudaService->disponible(DocumentoAyudaService::TIPO_VALIDACION),
            'manualConceptosDisponible' => $documentoAyudaService->disponible(DocumentoAyudaService::TIPO_CONCEPTOS),
        ]);
    }

    /**
     * Conteos reales adicionales para el panel administrativo. Todos
     * provienen de consultas a la BD — nunca valores fijos.
     *
     * @return array{usuarios:int,usuarios_activos:int,cargas:int,prevalidaciones:int}
     */
    private function metricasSistema(): array
    {
        $pdo = Database::getConnection();

        return [
            'usuarios' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'usuarios_activos' => (int) $pdo->query('SELECT COUNT(*) FROM users WHERE activo = 1')->fetchColumn(),
            'cargas' => (int) $pdo->query('SELECT COUNT(*) FROM cargas')->fetchColumn(),
            'prevalidaciones' => (int) $pdo->query('SELECT COUNT(*) FROM prevalidaciones')->fetchColumn(),
        ];
    }
}
