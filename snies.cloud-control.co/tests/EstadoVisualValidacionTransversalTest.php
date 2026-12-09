<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Session;
use Nucleo\View;
use PHPUnit\Framework\TestCase;

/**
 * Sprint "Corrección de estado visual de validación transversal" —
 * pruebas de los puntos 6-8 del encargo (los puntos 1-5 ya están cubiertos
 * en `AutoDefinicionServiceTest`/`TransversalParticipantesSaneadorTest`; el
 * punto 9 — las 4 validaciones generales siguen funcionando — no se repite
 * aquí: lo confirma la suite completa, sin cambios en Structure/
 * Completeness/Format/Consistency).
 *
 * Puntos 7-8 (vista de resultado) se prueban renderizando la vista REAL
 * (`Nucleo\View::render()`, el mismo mecanismo que usa el controlador) con
 * datos SINTÉTICOS — no se inserta ningún registro en `cargas` ni
 * `prevalidaciones` (restricción explícita del encargo: "No crear
 * registros sintéticos en tablas reales"). `vista/partials/nav.php` se
 * incluye tal cual (no se modifica ni se mockea): se inicia una sesión PHP
 * real vacía (sin usuario autenticado) para que `AuthService::user()` y
 * `ImpersonacionService::activa()` resuelvan sin tocar la base de datos,
 * exactamente la misma rama de código que ya ejercita cualquier visitante
 * no autenticado en producción.
 */
class EstadoVisualValidacionTransversalTest extends TestCase
{
    protected function setUp(): void
    {
        Session::start();
        $_SESSION = [];
    }

    // ===================== Caso 6: ambos controladores usan el mismo criterio =====================

    /**
     * No se invoca la pila HTTP completa de ambos controladores (requeriría
     * sesión autenticada + permisos + fixtures de módulo/plantilla real, sin
     * aportar ninguna garantía adicional sobre lo que aquí se verifica): los
     * dos controladores asignan la insignia con una única línea que llama al
     * mismo método estático central, así que la igualdad de criterio se
     * demuestra confirmando que AMBOS archivos invocan exactamente
     * `DefinicionesPorPlantilla::tieneValidacionTransversalActiva(` y que
     * NINGUNO sigue usando el criterio antiguo (`paraSlug(...) !== null`)
     * para calcular este estado.
     */
    public function test_ambos_controladores_usan_el_mismo_metodo_central(): void
    {
        $plantillaController = file_get_contents(base_path('controlador/PlantillaController.php'));
        $miModuloController = file_get_contents(base_path('controlador/MiModuloController.php'));

        self::assertStringContainsString(
            'DefinicionesPorPlantilla::tieneValidacionTransversalActiva(',
            $plantillaController
        );
        self::assertStringContainsString(
            'DefinicionesPorPlantilla::tieneValidacionTransversalActiva(',
            $miModuloController
        );

        // El criterio antiguo (confundía "tiene definición curada" con
        // "tiene la transversal activa") no debe seguir usándose para esto.
        self::assertStringNotContainsString("paraSlug(\$plantilla['slug']) !== null", $plantillaController);
        self::assertStringNotContainsString("paraSlug(\$plantilla['slug']) !== null", $miModuloController);
    }

    /** Ambos controladores asignan el mismo nombre de clave al array de la plantilla, consumido por ambas vistas. */
    public function test_ambos_controladores_asignan_la_misma_clave_de_estado(): void
    {
        $plantillaController = file_get_contents(base_path('controlador/PlantillaController.php'));
        $miModuloController = file_get_contents(base_path('controlador/MiModuloController.php'));

        self::assertStringContainsString("['tiene_validacion_transversal_activa']", $plantillaController);
        self::assertStringContainsString("['tiene_validacion_transversal_activa']", $miModuloController);
    }

    // ===================== Casos 7-8: vista de resultado de prevalidación =====================

    private function datosBase(array $sobrescribir = []): array
    {
        return array_merge([
            'carga' => [
                'id' => 999999,
                'nombre_archivo_original' => 'archivo_prueba.xlsx',
                'plantilla_nombre' => 'Plantilla de prueba (fixture aislado)',
                'version' => '1.0',
                'periodo_nombre' => '2026-1',
            ],
            'prevalidacion' => [
                // LIB-C (SEG-004): la vista enlaza la descarga de ESTA ejecución por su id.
                'id' => 1,
                'estado' => 'COMPLETADA',
                'total_errores' => 0,
                'total_advertencias' => 0,
                'created_at' => '2026-11-03 00:00:00',
                'version_motor' => 'test',
                'duracion_ms' => 1,
            ],
            'detalles' => [],
            'origenDefinicion' => 'auto',
            'tieneValidacionTransversalActiva' => false,
        ], $sobrescribir);
    }

    private function renderizar(array $datos): string
    {
        ob_start();

        try {
            View::render('prevalidacion.resultado', $datos);
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        // El HTML real reparte el texto del aviso en varias líneas; se
        // normaliza el espacio en blanco para poder buscar la frase
        // completa sin depender de los saltos de línea exactos del template.
        return (string) preg_replace('/\s+/', ' ', $html);
    }

    private const TEXTO_AVISO = 'no contó con validación transversal de participantes';

    /** Caso 7: la vista muestra el aviso honesto cuando la validación transversal NO está activa. */
    public function test_vista_muestra_el_aviso_cuando_no_hay_validacion_transversal_activa(): void
    {
        $html = $this->renderizar($this->datosBase(['tieneValidacionTransversalActiva' => false]));

        self::assertStringContainsString(self::TEXTO_AVISO, $html);
    }

    /** Caso 8: la vista NO muestra el aviso de ausencia cuando sí existe configuración transversal activa. */
    public function test_vista_no_muestra_el_aviso_cuando_la_validacion_transversal_esta_activa(): void
    {
        $html = $this->renderizar($this->datosBase(['tieneValidacionTransversalActiva' => true]));

        self::assertStringNotContainsString(self::TEXTO_AVISO, $html);
    }

    /** El aviso ya no depende del origen de la definición (antes, 'curada' nunca lo mostraba aunque no tuviera transversal real). */
    public function test_el_aviso_se_muestra_para_definicion_curada_sin_transversal_activa(): void
    {
        $html = $this->renderizar($this->datosBase([
            'origenDefinicion' => 'curada',
            'tieneValidacionTransversalActiva' => false,
        ]));

        self::assertStringContainsString(self::TEXTO_AVISO, $html);
    }
}
