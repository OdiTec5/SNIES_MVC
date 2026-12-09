<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\LoginIntentosService;
use Servicio\PasswordResetService;


class AuthController extends Controller
{
    // Mismo mínimo que PerfilController/UsuarioController (8 caracteres)
    // — el enunciado de este sprint asumía un mínimo de 12 "ya
    // establecido en el proyecto", pero no existe tal regla en el código
    // actual; se preserva el mínimo real para no introducir una regla de
    // autenticación nueva fuera del alcance de este sprint.
    private const PASSWORD_MIN = 8;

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

     *
     * Reintegrado en el sprint correctivo "Restauración del control de
     * fuerza bruta..." — recuperado de `origin/main` (commit 1425d61)
     * sin reemplazar el archivo completo: el resto de este controlador
     * (recuperación de contraseña, showLogin(), logout()) es el
     * implementado en el sprint de rediseño del login y queda intacto.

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

    /**
     * INC-005: el token CSRF es único por sesión, así que una página
     * anterior a la sesión actual (sesión expirada en el servidor, cerrada
     * en otra pestaña o segundo envío) trae un token que ya no coincide.
     * Sin sesión autenticada no hay nada que proteger y lo pedido ya se
     * cumple: se envía al login. Con sesión autenticada, un token ausente
     * o incorrecto nunca la cierra (protección CSRF intacta).
     */
    public function logout(): void
    {
        $auth = new AuthService();
        $token = $_POST['_csrf_token'] ?? null;

        if (verify_csrf_token(is_string($token) ? $token : null)) {
            $auth->logout();

            redirect('/login');
        }

        if (!$auth->check()) {
            redirect('/login');
        }

        http_response_code(403);
        echo 'No fue posible cerrar la sesión porque la solicitud ya no es válida. '
            . '<a href="' . e(url('dashboard')) . '">Regrese al panel</a> e intente cerrar sesión nuevamente.';
    }

    /**
     * Sprint "Rediseño institucional del login...", Funcionalidad C:
     * formulario para solicitar el enlace de recuperación. La lógica de
     * seguridad (token, expiración, no revelar existencia de cuenta)
     * vive en PasswordResetService — ver su docblock.
     */
    public function recuperarForm(): void
    {
        $this->view('login.recuperar', ['enviado' => false, 'error' => null]);
    }

    public function recuperarEnviar(): void
    {
        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            $this->view('login.recuperar', [
                'enviado' => false,
                'error' => 'La sesión del formulario expiró. Intente nuevamente.',
            ]);

            return;
        }

        $email = trim((string) ($_POST['email'] ?? ''));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->view('login.recuperar', [
                'enviado' => false,
                'error' => 'Ingrese un correo electrónico válido.',
            ]);

            return;
        }

        // Mismo resultado visible exista o no la cuenta — ver
        // PasswordResetService::solicitar().
        (new PasswordResetService())->solicitar($email, $_SERVER['REMOTE_ADDR'] ?? null);

        $this->view('login.recuperar', ['enviado' => true, 'error' => null]);
    }

    public function restablecerForm(): void
    {
        $token = (string) ($_GET['token'] ?? '');
        $valido = $token !== '' && (new PasswordResetService())->validarToken($token) !== null;

        $this->view('login.restablecer', [
            'token' => $token,
            'valido' => $valido,
            'error' => null,
            'completado' => false,
        ]);
    }

    public function restablecerGuardar(): void
    {
        $token = (string) ($_POST['token'] ?? '');

        if (!verify_csrf_token($_POST['_csrf_token'] ?? null)) {
            http_response_code(403);
            $this->view('login.restablecer', [
                'token' => $token,
                'valido' => false,
                'error' => 'La sesión del formulario expiró. Intente nuevamente.',
                'completado' => false,
            ]);

            return;
        }

        $resetService = new PasswordResetService();
        $datos = $token !== '' ? $resetService->validarToken($token) : null;

        if ($datos === null) {
            $this->view('login.restablecer', [
                'token' => $token,
                'valido' => false,
                'error' => null,
                'completado' => false,
            ]);

            return;
        }

        $nueva = (string) ($_POST['password'] ?? '');
        $confirmacion = (string) ($_POST['password_confirmacion'] ?? '');

        if (mb_strlen($nueva) < self::PASSWORD_MIN) {
            $this->view('login.restablecer', [
                'token' => $token,
                'valido' => true,
                'error' => 'La nueva contraseña debe tener al menos ' . self::PASSWORD_MIN . ' caracteres.',
                'completado' => false,
            ]);

            return;
        }

        if ($nueva !== $confirmacion) {
            $this->view('login.restablecer', [
                'token' => $token,
                'valido' => true,
                'error' => 'Las contraseñas no coinciden.',
                'completado' => false,
            ]);

            return;
        }

        $exito = $resetService->restablecer($token, $nueva);

        $this->view('login.restablecer', [
            'token' => $token,
            'valido' => $exito,
            'error' => $exito ? null : 'Este enlace ya no es válido. Solicite uno nuevo.',
            'completado' => $exito,
        ]);
    }
}
