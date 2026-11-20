<?php

declare(strict_types=1);

namespace Controlador;

use Servicio\DocumentoAyudaService;

/**
 * Descarga de los manuales de usuario. Gated por 'dashboard.ver'
 * deliberadamente — es el mismo permiso que ya exige el panel principal,
 * y lo tienen TODOS los roles existentes: "cualquier usuario autorizado a
 * entrar al dashboard" se traduce literalmente en reutilizar ese permiso,
 * sin crear uno administrativo nuevo ni exigir ninguno de gestión.
 *
 * El manual del prevalidador (manual_prevalidador.html) es un documento
 * ESTÁTICO generado por la propia aplicación a partir de funcionalidad
 * verificada — no pasa por DocumentoAyudaService ni por la administración
 * de documentos (sprint "Gestión administrativa de los dos manuales
 * SNIES"), que gestiona los dos manuales oficiales (validación y
 * conceptos) cargados por un administrador vía ManualAdminController.
 *
 * Ninguno de los dos manuales oficiales se incluye en el repositorio: no
 * existe hoy ningún documento oficial dentro del proyecto. En vez de
 * inventar un enlace o etiquetar un archivo cualquiera como "oficial",
 * estas rutas comprueban en tiempo real si un administrador ya cargó el
 * documento (DocumentoAyudaService::disponible()); si no, responden 404
 * con un mensaje explícito — nunca generan ni simulan el documento.
 */
class ManualController
{
    private const RUTA_PREVALIDADOR = 'storage/manuals/manual_prevalidador.html';

    public function descargarPrevalidador(): void
    {
        require_permission('dashboard.ver');

        $ruta = base_path(self::RUTA_PREVALIDADOR);

        if (!is_file($ruta)) {
            http_response_code(404);
            echo 'El manual del prevalidador todavía no está disponible.';

            return;
        }

        $this->descargar($ruta, 'Manual_Prevalidador_SNIES_HECAA.html');
    }

    public function descargarValidacion(): void
    {
        $this->descargarDocumentoAyuda(DocumentoAyudaService::TIPO_VALIDACION, 'Manual_Validacion_SNIES');
    }

    public function descargarConceptos(): void
    {
        $this->descargarDocumentoAyuda(DocumentoAyudaService::TIPO_CONCEPTOS, 'Manual_Conceptos_SNIES');
    }

    /**
     * Ajuste 5 (sprint correctivo "Ajustes funcionales..."): descarga de
     * cada una de las 3 Resoluciones de la tarjeta "Normatividad" —
     * mismo mecanismo exacto que los 2 manuales, gated por el mismo
     * permiso ('dashboard.ver', que tienen todos los roles).
     */
    public function descargarResolucion1(): void
    {
        $this->descargarDocumentoAyuda(DocumentoAyudaService::TIPO_RESOLUCION_1, 'Resolucion_1');
    }

    public function descargarResolucion2(): void
    {
        $this->descargarDocumentoAyuda(DocumentoAyudaService::TIPO_RESOLUCION_2, 'Resolucion_2');
    }

    public function descargarResolucion3(): void
    {
        $this->descargarDocumentoAyuda(DocumentoAyudaService::TIPO_RESOLUCION_3, 'Resolucion_3');
    }

    private function descargarDocumentoAyuda(string $tipo, string $nombreBase): void
    {
        require_permission('dashboard.ver');

        $servicio = new DocumentoAyudaService();
        $documento = $servicio->obtener($tipo);

        if ($documento === null || $documento['archivo_path'] === null
            || !is_file($servicio->absolutePath((string) $documento['archivo_path']))) {
            http_response_code(404);
            echo DocumentoAyudaService::etiqueta($tipo) . ' todavía no está disponible: un administrador debe '
                . 'cargarlo desde Configuración > Manuales.';

            return;
        }

        $extension = pathinfo((string) $documento['archivo_path'], PATHINFO_EXTENSION);
        $this->descargar(
            $servicio->absolutePath((string) $documento['archivo_path']),
            $nombreBase . '.' . $extension
        );
    }

    private function descargar(string $rutaAbsoluta, string $nombreDescarga): void
    {
        $tipos = [
            'pdf' => 'application/pdf',
            'html' => 'text/html; charset=UTF-8',
            'htm' => 'text/html; charset=UTF-8',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'odt' => 'application/vnd.oasis.opendocument.text',
        ];
        $extension = strtolower(pathinfo($rutaAbsoluta, PATHINFO_EXTENSION));
        $tipo = $tipos[$extension] ?? 'application/octet-stream';

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . $tipo);
        header('Content-Length: ' . (string) filesize($rutaAbsoluta));
        header('Content-Disposition: attachment; filename="' . $nombreDescarga . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        readfile($rutaAbsoluta);
        exit;
    }
}
