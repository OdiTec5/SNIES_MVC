<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Servicio\AuthService;
use Servicio\DocumentoAyudaService;

/**
 * Administración de los dos manuales oficiales SNIES descargables desde
 * el dashboard (manual de validación, manual de conceptos). Gated por
 * 'configuraciones.gestionar' — el permiso administrativo existente más
 * cercano (hoy solo lo tiene el rol admin, ver AuthorizationService): se
 * reutiliza en vez de crear un permiso nuevo, siguiendo el mismo criterio
 * que ya exige la sección de Configuración del sistema para cualquier
 * carga/edición administrativa que no encaje en un grupo de permisos más
 * específico (usuarios, roles, instituciones, módulos quedan intactos).
 *
 * No existe un ManualAdminController por tipo ni un formulario que
 * combine ambos documentos en un solo envío: cada acción (index/subir)
 * recibe $tipo como segmento de ruta y lo valida contra la lista blanca
 * DocumentoAyudaService::tiposValidos() antes de tocar la base de datos o
 * el almacenamiento — nunca se confía en el valor crudo de la URL.
 */
class ManualAdminController extends Controller
{
    public function index(): void
    {
        require_permission('configuraciones.ver');

        $servicio = new DocumentoAyudaService();

        $this->view('manuales_admin.index', [
            'documentos' => $this->filasDocumentos($servicio),
            'errores' => [],
            'tipoConError' => null,
        ]);
    }

    /**
     * Fase 3 (sprint "Tablas de referencia..."): edita el nombre visible
     * de un documento (hoy, solo Resolución 1/2/3 —
     * `DocumentoAyudaService::esNombreEditable()` decide cuáles). El
     * contenido/archivo del documento nunca se toca aquí.
     */
    public function renombrar(string $tipo): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->actualizarTitulo($tipo, (string) ($_POST['titulo'] ?? ''), $usuario['id'] ?? null);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->view('manuales_admin.index', [
                'documentos' => $this->filasDocumentos($servicio),
                'errores' => [$tipo => $e->getMessage()],
                'tipoConError' => $tipo,
            ]);

            return;
        }

        redirect('/admin/manuales');
    }

    /**
     * @return list<array{tipo:string,etiqueta:string,registro:array<string,mixed>|null,renombrable:bool}>
     */
    private function filasDocumentos(DocumentoAyudaService $servicio): array
    {
        return array_map(
            static fn (string $tipo): array => [
                'tipo' => $tipo,
                'etiqueta' => $servicio->nombreVisible($tipo),
                'registro' => $servicio->obtener($tipo),
                'renombrable' => DocumentoAyudaService::esNombreEditable($tipo),
            ],
            DocumentoAyudaService::tiposValidos()
        );
    }

    public function subir(string $tipo): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        if (!DocumentoAyudaService::esTipoValido($tipo)) {
            http_response_code(404);
            echo 'Documento no reconocido.';

            return;
        }

        $servicio = new DocumentoAyudaService();
        $usuario = (new AuthService())->user();

        try {
            $servicio->guardar($tipo, $_FILES['archivo'] ?? [], $usuario['id'] ?? null);
        } catch (\RuntimeException $e) {
            $this->view('manuales_admin.index', [
                'documentos' => $this->filasDocumentos($servicio),
                'errores' => [$tipo => $e->getMessage()],
                'tipoConError' => $tipo,
            ]);

            return;
        }

        redirect('/admin/manuales');
    }
}
