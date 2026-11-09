<?php

declare(strict_types=1);

namespace Controlador;

use Servicio\DocumentoAyudaService;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fase 2: descarga pública de cada tabla de
 * referencia — mismo patrón exacto que `ManualController` para los
 * manuales/Resoluciones (gated por 'dashboard.ver', que tienen todos los
 * roles; la administración —cargar/renombrar/reemplazar/eliminar— vive
 * aparte, en `TablaReferenciaAdminController`, protegida por
 * 'configuraciones.gestionar').
 *
 * A diferencia de los manuales/Resoluciones (un slot fijo por tipo, con
 * una ruta de descarga fija cada uno), aquí el número de documentos es
 * variable, así que la descarga va por `{id}`, no por un segmento fijo.
 */
class TablaReferenciaController
{
    public function descargar(string $id): void
    {
        require_permission('dashboard.ver');

        $servicio = new DocumentoAyudaService();
        $documento = $servicio->obtenerTablaReferencia((int) $id);

        if ($documento === null || $documento['archivo_path'] === null
            || !is_file($servicio->absolutePath((string) $documento['archivo_path']))) {
            http_response_code(404);
            echo 'Esta tabla de referencia ya no está disponible.';

            return;
        }

        $rutaAbsoluta = $servicio->absolutePath((string) $documento['archivo_path']);
        $extension = pathinfo($rutaAbsoluta, PATHINFO_EXTENSION);
        $nombreBase = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $documento['titulo']);
        $nombreBase = $nombreBase !== null && $nombreBase !== '' ? $nombreBase : 'tabla_referencia';

        $tipos = [
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'csv' => 'text/csv',
        ];

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . ($tipos[strtolower($extension)] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($rutaAbsoluta));
        header('Content-Disposition: attachment; filename="' . $nombreBase . '.' . $extension . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        readfile($rutaAbsoluta);
        exit;
    }
}
