<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\LoginIntentosService;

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

    /**
     * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
     * duplicadas y encabezados repetidos", Hallazgo 2 (y su fase
     * correctiva de denegación de servicio dirigida): el límite se
     * comprueba ANTES de verificar CSRF/credenciales (para no gastar un
     * password_verify() real en una petición ya bloqueada) y se
     * registra un fallo en las mismas condiciones en que ya se contaba
     * como fallido antes de este sprint (CSRF inválido no cuenta como
     * intento de credenciales — es un problema de formulario, no de
     * fuerza bruta). El mensaje de bloqueo es idéntico exista o no la
     * cuenta: nunca revela si un correo está registrado.
     *
     * El bloqueo se comprueba SOLO por IP (ver
     * `LoginIntentosService::minutosRestantesDeBloqueo()`): el correo ya
     * nunca puede bloquear el acceso, para que nadie pueda impedir
     * deliberadamente que otra persona inicie sesión solo conociendo su
     * correo.
     */
    public function login(): void
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $emailCrudo = trim((string) ($_POST['email'] ?? ''));
        $limitador = new LoginIntentosService();

        $minutosRestantes = $limitador->minutosRestantesDeBloqueo($ip);

        if ($minutosRestantes !== null) {
            http_response_code(429);
            $this->view('login.index', [
                'error' => "Demasiados intentos fallidos. Intente de nuevo en {$minutosRestantes} minuto(s).",
            ]);

            return;
        }

        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            $this->view('login.index', [
                'error' => 'La sesión del formulario expiró. Intente nuevamente.',
            ]);

            return;
        }

        $email = $emailCrudo;
        $password = (string) ($_POST['password'] ?? '');

        if ($email === '' || $password === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->view('login.index', [
                'error' => 'Ingrese un correo y una contraseña válidos.',
            ]);

            return;
        }

        $authenticated = (new AuthService())->login($email, $password);

        if (!$authenticated) {
            $limitador->registrarFallo($email, $ip);

            $this->view('login.index', [
                'error' => 'Credenciales incorrectas.',
            ]);

            return;
        }

        $limitador->registrarExito($email);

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
