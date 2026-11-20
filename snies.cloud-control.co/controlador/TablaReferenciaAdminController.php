<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\DocumentoAyudaService;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fase 2: administración (cargar/renombrar/
 * reemplazar/eliminar) de las tablas de referencia en Excel. Mismo
 * permiso administrativo que el resto de la administración de documentos
 * (`ManualAdminController`): 'configuraciones.ver' para consultar,
 * 'configuraciones.gestionar' para cualquier acción que escriba — nunca
 * se inventa un permiso nuevo. La descarga pública (para cualquier
 * usuario con 'dashboard.ver') vive aparte, en `TablaReferenciaController`.
 */
class TablaReferenciaAdminController extends Controller
{
    public function index(): void
    {
        require_permission('configuraciones.ver');

        $this->renderIndex([], null);
    }

    public function crear(): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->crearTablaReferencia(
                (string) ($_POST['titulo'] ?? ''),
                $_FILES['archivo'] ?? [],
                $usuario['id'] ?? null
            );
        } catch (\RuntimeException $e) {
            $this->renderIndex(['crear' => $e->getMessage()], null);

            return;
        }

        redirect('/admin/tablas-referencia');
    }

    public function renombrar(string $id): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->renombrarTablaReferencia((int) $id, (string) ($_POST['titulo'] ?? ''), $usuario['id'] ?? null);
        } catch (\InvalidArgumentException $e) {
            http_response_code(404);
            echo $e->getMessage();

            return;
        } catch (\RuntimeException $e) {
            $this->renderIndex([(string) $id => $e->getMessage()], (int) $id);

            return;
        }

        redirect('/admin/tablas-referencia');
    }

    public function reemplazar(string $id): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->reemplazarArchivoTablaReferencia((int) $id, $_FILES['archivo'] ?? [], $usuario['id'] ?? null);
        } catch (\InvalidArgumentException $e) {
            http_response_code(404);
            echo $e->getMessage();

            return;
        } catch (\RuntimeException $e) {
            $this->renderIndex([(string) $id => $e->getMessage()], (int) $id);

            return;
        }

        redirect('/admin/tablas-referencia');
    }

    public function eliminar(string $id): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->eliminarTablaReferencia((int) $id, $usuario['id'] ?? null);
        } catch (\InvalidArgumentException $e) {
            http_response_code(404);
            echo $e->getMessage();

            return;
        }

        redirect('/admin/tablas-referencia');
    }

    /**
     * @param array<string,string> $errores clave = 'crear' o el id (como string) de la fila con error.
     */
    private function renderIndex(array $errores, ?int $idConError): void
    {
        $this->view('tablas_referencia_admin.index', [
            'tablas' => (new DocumentoAyudaService())->listarTablasReferencia(),
            'errores' => $errores,
            'idConError' => $idConError,
        ]);
    }
}
