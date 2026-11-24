<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\ImpersonacionService;
use Servicio\SolicitudRegistroService;

/**
 * Registro público con aprobación (Sprint "Consolidación de gestión de
 * usuarios"). `crear()`/`store()` son deliberadamente accesibles SIN
 * sesión — es el único punto de entrada de la aplicación que no exige
 * `require_auth()` además de /login — porque una persona sin cuenta
 * todavía no puede autenticarse. El resto de acciones (listar, aprobar,
 * rechazar) sí exige 'usuarios.gestionar', igual que el resto de la
 * administración de cuentas.
 */
class SolicitudRegistroController extends Controller
{
    public function crear(): void
    {
        $servicio = new SolicitudRegistroService();

        $this->view('registro.index', [
            'instituciones' => $servicio->instituciones(),
            'dependencias' => $servicio->dependencias(),
            'errores' => [],
            'valores' => [],
            'enviado' => false,
        ]);
    }

    public function store(): void
    {
        $this->verifyCsrfOrFail();

        $servicio = new SolicitudRegistroService();

        [$valores, $errores] = $servicio->validar($_POST);

        if ($errores !== []) {
            $this->view('registro.index', [
                'instituciones' => $servicio->instituciones(),
                'dependencias' => $servicio->dependencias(),
                'errores' => $errores,
                'valores' => $_POST,
                'enviado' => false,
            ]);

            return;
        }

        // No revelar si el correo ya tenía cuenta o solicitud pendiente:
        // en ambos casos se muestra el mismo mensaje de éxito, pero solo
        // se inserta una fila nueva cuando corresponde según la política
        // de duplicados (ver SolicitudRegistroService).
        if (!$servicio->existeCuentaOSolicitudPendiente($valores['email'])) {
            $servicio->crear($valores);
        }

        $this->view('registro.index', [
            'instituciones' => [],
            'dependencias' => [],
            'errores' => [],
            'valores' => [],
            'enviado' => true,
        ]);
    }

    public function index(): void
    {
        require_permission('usuarios.ver');

        $servicio = new SolicitudRegistroService();

        $this->view('solicitudes_registro.index', [
            'solicitudes' => $servicio->listar(),
        ]);
    }

    public function aprobar(string $id): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        $admin = (new AuthService())->user();
        $servicio = new SolicitudRegistroService();

        try {
            $usuarioId = $servicio->aprobar((int) $id, $admin);
        } catch (\DomainException $e) {
            // Sprint 2: falta el rol predeterminado ("operador"). El
            // servicio ya revirtió la transacción (no se creó la cuenta y
            // la solicitud sigue pendiente); se informa con un mensaje
            // claro en vez del error interno genérico. Solo se captura
            // DomainException: cualquier otro fallo sigue su curso normal.
            http_response_code(409);
            echo e($e->getMessage());

            return;
        }

        if ($usuarioId === null) {
            http_response_code(409);
            echo 'La solicitud no existe o ya fue resuelta.';

            return;
        }

        redirect('/admin/usuarios/' . $usuarioId . '/editar?aprobado=1');
    }

    public function rechazar(string $id): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        $admin = (new AuthService())->user();
        $servicio = new SolicitudRegistroService();

        $motivo = trim((string) ($_POST['motivo_rechazo'] ?? ''));
        $ok = $servicio->rechazar((int) $id, $admin, $motivo === '' ? null : $motivo);

        if (!$ok) {
            http_response_code(409);
            echo 'La solicitud no existe o ya fue resuelta.';

            return;
        }

        redirect('/admin/solicitudes-registro');
    }

    /** Ver UsuarioController::bloquearSiImpersonando() — misma garantía. */
    private function bloquearSiImpersonando(): bool
    {
        if (!(new ImpersonacionService())->activa()) {
            return false;
        }

        http_response_code(403);
        echo 'Esta acción no está disponible durante una sesión de impersonación.';

        return true;
    }
}
