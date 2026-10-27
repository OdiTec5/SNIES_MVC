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

    protected function setUp(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('HOJA');
        $sheet->fromArray(['CAMPO_A', 'CAMPO_B', 'CAMPO_C', 'CAMPO_D', 'CAMPO_E'], null, 'A1');

        $sheet->getComment('A1')->getText()->createTextRun('Obligatorio, alfabético (10).');
        $sheet->getComment('B1')->getText()->createTextRun('Obligatario, numérico (5).'); // ortografía real con "A"
        $sheet->getComment('C1')->getText()->createTextRun('Alfabético (20). Campo libre.');
        // CAMPO_D no tiene comentario.
        // CAMPO_E: redacción real de la plantilla oficial "Cupos proyectados y
        // matrícula esperada" ("Campo obligatario. Código SNIES...") — la
        // palabra no está al inicio del comentario (ver docblock de la clase).
        $sheet->getComment('E1')->getText()->createTextRun('Campo obligatario. Código SNIES del programa académico.');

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

    /** Hallazgo real (plantilla "Cupos proyectados"): "obligat" no siempre está al inicio del comentario. */
    public function test_detecta_obligatorio_cuando_la_palabra_no_esta_al_inicio(): void
    {
        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($this->ruta, 'HOJA');

        self::assertTrue($meta['CAMPO_E']['required']);
    }
}
