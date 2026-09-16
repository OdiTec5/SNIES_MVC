<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;

class AuthController extends Controller
{
    public function showLogin(): void
    {
        if ((new AuthService())->check()) {
            redirect('/dashboard');
        }

        $this->view('login.index', [
            'error' => null,
        ]);
    }

    public function login(): void
    {
        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            $this->view('login.index', [
                'error' => 'La sesión del formulario expiró. Intente nuevamente.',
            ]);

            return;
        }

        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($email === '' || $password === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->view('login.index', [
                'error' => 'Ingrese un correo y una contraseña válidos.',
            ]);

            return;
        }

        $authenticated = (new AuthService())->login($email, $password);

        if (!$authenticated) {
            $this->view('login.index', [
                'error' => 'Credenciales incorrectas.',
            ]);

            return;
        }

        redirect('/dashboard');
    }

    public function logout(): void
    {
        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            echo 'Solicitud inválida.';

            return;
        }

        (new AuthService())->logout();

        redirect('/login');
    }
}
