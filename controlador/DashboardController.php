<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthorizationService;
use Servicio\AuthService;

class DashboardController extends Controller
{
    public function index(): void
    {
        require_permission('dashboard.ver');

        $user = (new AuthService())->user();
        $roles = (new AuthorizationService())->rolesFor((int) $user['id']);

        $this->view('dashboard.index', [
            'user' => $user,
            'roles' => $roles,
        ]);
    }
}
