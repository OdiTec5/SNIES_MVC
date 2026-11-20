<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\MensajeService;

/**
 * Mensajería interna: bandeja de entrada/enviados (al estilo Hotmail,
 * dos pestañas) + composición de mensajes entre usuarios. Cualquier
 * usuario autenticado tiene su propia bandeja (no requiere un permiso
 * granular como las pantallas administrativas: es un recurso personal).
 */
class MensajeController extends Controller
{
    public function recibidos(): void
    {
        require_auth();

        $usuario = (new AuthService())->user();
        $mensajeService = new MensajeService();

        $this->view('mensajeria.index', [
            'pestana' => 'recibidos',
            'mensajes' => $mensajeService->recibidos((int) $usuario['id']),
        ]);
    }

    public function enviados(): void
    {
        require_auth();

        $usuario = (new AuthService())->user();
        $mensajeService = new MensajeService();

        $this->view('mensajeria.index', [
            'pestana' => 'enviados',
            'mensajes' => $mensajeService->enviados((int) $usuario['id']),
        ]);
    }

    public function create(): void
    {
        require_auth();

        $this->view('mensajeria.form', [
            'destinatarios' => $this->destinatariosDisponibles((int) (new AuthService())->user()['id']),
            'valores' => [],
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_auth();
        $this->verifyCsrfOrFail();

        $usuario = (new AuthService())->user();
        $userId = (int) $usuario['id'];

        $destinatarioId = (int) ($_POST['destinatario_id'] ?? 0);
        $asunto = trim((string) ($_POST['asunto'] ?? ''));
        $cuerpo = trim((string) ($_POST['cuerpo'] ?? ''));

        $errores = [];

        if (!$this->esDestinatarioValido($destinatarioId, $userId)) {
            $errores['destinatario_id'] = 'Seleccione un destinatario válido.';
        }

        if ($asunto === '' || mb_strlen($asunto) > 200) {
            $errores['asunto'] = 'El asunto es obligatorio (máximo 200 caracteres).';
        }

        if ($cuerpo === '') {
            $errores['cuerpo'] = 'El mensaje no puede estar vacío.';
        }

        if ($errores !== []) {
            $this->view('mensajeria.form', [
                'destinatarios' => $this->destinatariosDisponibles($userId),
                'valores' => $_POST,
                'errores' => $errores,
            ]);

            return;
        }

        $mensajeId = (new MensajeService())->enviar($userId, $destinatarioId, $asunto, $cuerpo);

        redirect('/mensajeria/' . $mensajeId);
    }

    public function show(string $id): void
    {
        require_auth();

        $mensajeId = (int) $id;
        $mensajeService = new MensajeService();
        $mensaje = $mensajeService->encontrar($mensajeId);

        if ($mensaje === null) {
            http_response_code(404);
            echo 'Mensaje no encontrado.';

            return;
        }

        $usuario = (new AuthService())->user();
        $userId = (int) $usuario['id'];

        if (!$this->puedeAcceder($mensaje, $userId)) {
            http_response_code(403);
            echo 'No tiene permiso para ver este mensaje.';

            return;
        }

        if ((int) $mensaje['destinatario_id'] === $userId && (int) $mensaje['leido'] === 0) {
            $mensajeService->marcarLeido($mensajeId);
            $mensaje['leido'] = 1;
        }

        $this->view('mensajeria.show', ['mensaje' => $mensaje]);
    }

    /**
     * Dueño (remitente o destinatario) o administrador, igual que el
     * resto de recursos "personales" de la aplicación (cargas, etc.).
     */
    private function puedeAcceder(array $mensaje, int $userId): bool
    {
        if ((int) $mensaje['destinatario_id'] === $userId) {
            return true;
        }

        if ($mensaje['remitente_id'] !== null && (int) $mensaje['remitente_id'] === $userId) {
            return true;
        }

        return (new AuthorizationService())->hasRole($userId, 'admin');
    }

    private function esDestinatarioValido(int $destinatarioId, int $remitenteId): bool
    {
        if ($destinatarioId === $remitenteId) {
            return false;
        }

        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM users WHERE id = :id AND activo = 1'
        );
        $stmt->execute(['id' => $destinatarioId]);

        return ((int) $stmt->fetchColumn()) === 1;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function destinatariosDisponibles(int $excluirUserId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, nombre, email FROM users WHERE activo = 1 AND id != :id ORDER BY nombre ASC'
        );
        $stmt->execute(['id' => $excluirUserId]);

        return $stmt->fetchAll();
    }
}
