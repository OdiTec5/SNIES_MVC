<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;

class HomeController extends Controller
{
    public function index(): void
    {
        $this->view('landing.index', [
            'appName' => config('app.name'),
        ]);
    }
}
