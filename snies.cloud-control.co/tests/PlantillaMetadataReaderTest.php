<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\PlantillaMetadataReader;

/**
 * Prueba con un archivo pequeño construido a propósito (no el archivo real
 * de Inscritos): reproduce las DOS ortografías reales de "obligatorio"
 * encontradas en la plantilla oficial, una columna opcional (sin esa
 * palabra) y una columna sin ningún comentario.
 */
class PlantillaMetadataReaderTest extends TestCase
{
    private string $ruta;

    private string $marcaAmbigua;

    protected function setUp(): void
    {
        $this->marcaAmbigua = 'marca-ambigua-' . bin2hex(random_bytes(8));

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('HOJA');
        $sheet->fromArray(['CAMPO_A', 'CAMPO_B', 'CAMPO_C', 'CAMPO_D', 'CAMPO_E', 'CAMPO_F', 'CAMPO_G', 'CAMPO_H', 'CAMPO_I'], null, 'A1');

        $sheet->getComment('A1')->getText()->createTextRun('Obligatorio, alfabético (10).');
        $sheet->getComment('B1')->getText()->createTextRun('Obligatario, numérico (5).'); // ortografía real con "A"
        $sheet->getComment('C1')->getText()->createTextRun('Alfabético (20). Campo libre.');
        // CAMPO_D no tiene comentario.
        // CAMPO_E: redacción real de la plantilla oficial "Cupos proyectados y
        // matrícula esperada" ("Campo obligatario. Código SNIES...") — la
        // palabra no está al inicio del comentario (ver docblock de la clase).
        $sheet->getComment('E1')->getText()->createTextRun('Campo obligatario. Código SNIES del programa académico.');
        // CAMPO_F: redacción real (plantilla "Proyectos de investigación") de
        // un comentario de fecha — nunca debe confundirse "dd/mm/aaaa" con
        // una longitud, porque no hay palabra de tipo alfanumérico/alfabético/
        // numérico pegada al paréntesis.
        $sheet->getComment('F1')->getText()->createTextRun('Obligatario, tipo fecha (dd/mm/aaaa o dd-mm-aaaa)');
        // CAMPO_G: hallazgo real auditado (plantillas "Proyectos de extensión"
        // y "Servicios de extensión", columna ID_ENTIDAD_NACIONAL): el mismo
        // número "(2)" aparece repetido por un error de captura del propio
        // archivo oficial ("numérico (2). | ... | Obligatario, numérico (2)
        // | 1 ... | 2 ..."), siempre con el MISMO valor — no es ambiguo, solo
        // redundante, así que debe tomarse ese valor sin lanzar error.
        $sheet->getComment('G1')->getText()->createTextRun(
            'Obligatario, numérico (2). Entidad Nacional. Los valores válidos son: Obligatario, numérico (2). 1 Opción uno.'
        );
        // CAMPO_H: caso HIPOTÉTICO (nunca observado en las 22 plantillas
        // reales auditadas, Sprint corrector "Precisión de filas y
        // robustez de metadata", Tarea 2) — dos números DISTINTOS, ambos
        // pegados a una palabra de tipo, en el mismo comentario. Incluye
        // una marca única para poder localizar la advertencia técnica
        // real que esto debe generar en storage/logs/prueba.log.
        $sheet->getComment('H1')->getText()->createTextRun(
            "Obligatario, alfanumérico (30). También numérico (99) para otro caso. [{$this->marcaAmbigua}]"
        );
        // CAMPO_I: números en la descripción que NO corresponden al
        // patrón "tipo(N)" (una enumeración de valores válidos, como las
        // que sí aparecen en comentarios reales) — nunca deben
        // interpretarse como longitud.
        $sheet->getComment('I1')->getText()->createTextRun(
            'Obligatario, numérico (2). Tipo de dato. Los valores válidos son: | 1 Opción uno | 2 Opción dos | 3 Opción tres'
        );

        // CAMPO_J: nota condicional real (Sprint 6.2). El lector la informa
        // literalmente; la clasificación vive en ObligatoriedadDocumental.
        $sheet->setCellValue('J1', 'CAMPO_J');
        $sheet->getComment('J1')->getText()->createTextRun('Obligatorio para fuente internacional, numérico (3). País financiador.');

        $this->ruta = sys_get_temp_dir() . '/phpunit_metadata_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($this->ruta);
    }

    protected function tearDown(): void
    {
        @unlink($this->ruta);
    }

    public function test_detecta_las_dos_ortografias_reales_de_obligatorio(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertTrue($meta['CAMPO_A']['required']);
        self::assertTrue($meta['CAMPO_B']['required']);
    }

    public function test_comentario_sin_la_palabra_obligatorio_es_opcional(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertFalse($meta['CAMPO_C']['required']);
    }

    public function test_columna_sin_comentario_no_asume_ni_obligatorio_ni_opcional(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertNull($meta['CAMPO_D']['required']);
        self::assertNull($meta['CAMPO_D']['comentario']);
    }

    /**
     * Sprint 6.2: el lector no interpreta condiciones (sin heurística de
     * calificadores); conserva la señal de la nota y la longitud.
     */
    public function test_nota_condicional_se_informa_literalmente_con_su_longitud(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertTrue($meta['CAMPO_J']['required']);
        self::assertSame(3, $meta['CAMPO_J']['max_length']);
        self::assertStringStartsWith('Obligatorio para fuente internacional', (string) $meta['CAMPO_J']['comentario']);
    }

    /** Hallazgo real (plantilla "Cupos proyectados"): "obligat" no siempre está al inicio del comentario. */
    public function test_detecta_obligatorio_cuando_la_palabra_no_esta_al_inicio(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertTrue($meta['CAMPO_E']['required']);
    }

    /** Regla 3 (sprint "Nuevas reglas de validación..."): "tipo (N)" -> max_length = N. */
    public function test_extrae_la_longitud_maxima_del_comentario(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertSame(10, $meta['CAMPO_A']['max_length']);
        self::assertSame(5, $meta['CAMPO_B']['max_length']);
        self::assertSame(20, $meta['CAMPO_C']['max_length']);
    }

    public function test_columna_sin_comentario_no_tiene_longitud_maxima(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertNull($meta['CAMPO_D']['max_length']);
    }

    /** Un comentario de fecha nunca debe interpretarse como una longitud. */
    public function test_comentario_de_fecha_no_se_confunde_con_longitud_maxima(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertNull($meta['CAMPO_F']['max_length']);
    }

    /** Hallazgo real: número repetido pero concordante -> se usa igual, sin ambigüedad. */
    public function test_numero_repetido_pero_concordante_no_lanza_error(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertSame(2, $meta['CAMPO_G']['max_length']);
    }

    /**
     * Sprint corrector "Precisión de filas y robustez de metadata", Tarea 2:
     * dos números DISTINTOS -> no se asigna arbitrariamente ninguno
     * (max_length = null, igual que "sin límite" — nunca bloquea nada ni
     * aparece como error de validación) y se registra una advertencia
     * técnica identificable.
     */
    public function test_dos_limites_distintos_producen_null_y_una_advertencia_tecnica(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA', 'Plantilla de prueba');

        self::assertNull($meta['CAMPO_H']['max_length']);

        $evento = $this->buscarEventoDePruebaLogPorMarca($this->marcaAmbigua);

        self::assertNotNull($evento, 'Debe registrarse una advertencia técnica localizable en storage/logs/prueba.log.');
        self::assertSame('WARNING', $evento['nivel']);
        self::assertSame('plantillas', $evento['modulo']);
        self::assertSame('max_length.ambiguo', $evento['operacion']);
        self::assertSame('Plantilla de prueba', $evento['plantilla']);
        self::assertSame('HOJA', $evento['hoja']);
        self::assertSame('CAMPO_H', $evento['columna']);
        self::assertSame([30, 99], $evento['valores_encontrados']);
    }

    /** Sin plantilla conocida por el llamador (parámetro opcional ausente), la advertencia igual se registra con lo disponible. */
    public function test_la_advertencia_se_registra_aunque_no_se_conozca_la_plantilla(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertNull($meta['CAMPO_H']['max_length']);

        $evento = $this->buscarEventoDePruebaLogPorMarca($this->marcaAmbigua);

        self::assertNotNull($evento);
        self::assertNull($evento['plantilla']);
    }

    /** Una ambigüedad de metadata nunca debe aparecer como error de validación visible para el operador. */
    public function test_la_advertencia_tecnica_nunca_se_expone_como_max_length(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertNull($meta['CAMPO_H']['max_length'], 'Debe comportarse exactamente como "sin límite configurado", nunca como un error.');
    }

    /** Números de una enumeración de valores válidos (sin la palabra de tipo pegada) nunca se confunden con la longitud. */
    public function test_numeros_de_una_enumeracion_no_se_interpretan_como_longitud(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertSame(2, $meta['CAMPO_I']['max_length'], 'Solo el "numérico (2)" inicial cuenta; "1 Opción uno | 2 Opción dos" no debe alterar el resultado.');
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buscarEventoDePruebaLogPorMarca(string $marca): ?array
    {
        $ruta = storage_path('logs/prueba.log');

        if (!is_file($ruta)) {
            return null;
        }

        $lineas = file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        foreach (array_reverse($lineas) as $linea) {
            if (!str_contains($linea, $marca)) {
                continue;
            }

            $evento = json_decode($linea, true);

            if (is_array($evento) && str_contains((string) ($evento['comentario'] ?? ''), $marca)) {
                return $evento;
            }
        }

        return null;
    }
}
