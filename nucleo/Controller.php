<?php

declare(strict_types=1);

namespace Nucleo;

abstract class Controller
{
    protected function view(string $view, array $data = []): void
    {
        View::render($view, $data);
    }

    /**
     * Corta la ejecución con 403 si la petición POST no trae un token
     * CSRF válido. Uso: controladores de administración (CRUD) que no
     * necesitan el manejo especial de AuthController (que re-renderiza
     * el formulario de login con un mensaje en vez de un 403 plano).
     */
    protected function verifyCsrfOrFail(): void
    {
        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            echo 'Solicitud inválida (token CSRF ausente o incorrecto).';
            exit;
        }
    }
}
