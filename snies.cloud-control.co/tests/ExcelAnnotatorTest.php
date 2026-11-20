<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;

/**
 * Prueba con un archivo .xlsx real pequeño (generado en setUp), no con el
 * archivo maestro de 170K filas ni con un archivo de carga real — el
 * rendimiento con el archivo real grande (15.651 filas / 14.779 errores)
 * ya se midió por separado: 17.6s / 208MB, dentro del límite de
 * max_execution_time del proyecto (120s).
 */
class ExcelAnnotatorTest extends TestCase
{
    private string $rutaOriginal;

    private string $rutaDestino;

    protected function setUp(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('DATOS');
        $sheet->fromArray(['NOMBRE', 'DOCUMENTO'], null, 'A1');
        $sheet->fromArray(['Juan', '123'], null, 'A2');
        $sheet->fromArray([' Pedro', '456'], null, 'A3');

        $this->rutaOriginal = sys_get_temp_dir() . '/phpunit_annotator_origen_' . uniqid() . '.xlsx';
        $this->rutaDestino = sys_get_temp_dir() . '/phpunit_annotator_destino_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($this->rutaOriginal);
    }

    protected function tearDown(): void
    {
        @unlink($this->rutaOriginal);
        @unlink($this->rutaDestino);
    }

    public function test_celda_con_error_queda_resaltada_y_con_comentario(): void
    {
        $detalles = [
            [
                'tipo' => 'error',
                'codigo' => 'FORMAT_UNNECESSARY_SPACES',
                'categoria' => 'formato',
                'hoja' => 'DATOS',
                'fila' => 3,
                'celda' => 'A3',
                'columna' => 'NOMBRE',
                'campo' => 'NOMBRE',
                'mensaje' => 'El campo NOMBRE contiene un espacio al inicio.',
                'valor_actual' => ' Pedro',
            ],
        ];

        (new ExcelAnnotator())->anotar($this->rutaOriginal, $detalles, $this->rutaDestino);

        $sp = IOFactory::load($this->rutaDestino);
        $sheet = $sp->getSheetByName('DATOS');

        self::assertSame('FFC7CE', $sheet->getStyle('A3')->getFill()->getStartColor()->getRGB());
        self::assertSame(
            'El campo NOMBRE contiene un espacio al inicio.',
            $sheet->getComment('A3')->getText()->getPlainText()
        );

        // La celda sin error no debe quedar resaltada.
        self::assertNotSame('FFC7CE', $sheet->getStyle('A2')->getFill()->getStartColor()->getRGB());
    }

    public function test_advertencia_usa_color_distinto_al_de_error(): void
    {
        $detalles = [
            ['tipo' => 'advertencia', 'codigo' => 'X', 'categoria' => 'formato', 'hoja' => 'DATOS', 'fila' => 2, 'celda' => 'B2', 'mensaje' => 'aviso'],
        ];

        (new ExcelAnnotator())->anotar($this->rutaOriginal, $detalles, $this->rutaDestino);

        $sp = IOFactory::load($this->rutaDestino);
        self::assertSame('FFEB9C', $sp->getSheetByName('DATOS')->getStyle('B2')->getFill()->getStartColor()->getRGB());
    }

    public function test_hoja_errores_incluye_detalles_sin_celda_calculada(): void
    {
        $detalles = [
            [
                'tipo' => 'error',
                'codigo' => 'STRUCTURE_MISSING_SHEET',
                'categoria' => 'estructura',
                'hoja' => 'OTRA_HOJA',
                'fila' => null,
                'celda' => null,
                'columna' => null,
                'campo' => null,
                'mensaje' => 'Falta la hoja obligatoria: OTRA_HOJA.',
                'valor_actual' => null,
            ],
        ];

        (new ExcelAnnotator())->anotar($this->rutaOriginal, $detalles, $this->rutaDestino);

        $sp = IOFactory::load($this->rutaDestino);
        self::assertContains('Errores', $sp->getSheetNames());

        $errores = $sp->getSheetByName('Errores');
        self::assertSame('STRUCTURE_MISSING_SHEET', $errores->getCell('B2')->getValue());
        self::assertSame('Falta la hoja obligatoria: OTRA_HOJA.', $errores->getCell('H2')->getValue());
    }

    public function test_sin_detalles_genera_hoja_errores_vacia_sin_tocar_datos(): void
    {
        (new ExcelAnnotator())->anotar($this->rutaOriginal, [], $this->rutaDestino);

        $sp = IOFactory::load($this->rutaDestino);
        $sheet = $sp->getSheetByName('DATOS');

        self::assertSame('Juan', $sheet->getCell('A2')->getValue());
        self::assertNotSame('FFC7CE', $sheet->getStyle('A2')->getFill()->getStartColor()->getRGB());
        self::assertContains('Errores', $sp->getSheetNames());
    }

    public function test_archivo_original_no_se_modifica(): void
    {
        $hashAntes = hash_file('sha256', $this->rutaOriginal);

        (new ExcelAnnotator())->anotar($this->rutaOriginal, [
            ['tipo' => 'error', 'codigo' => 'X', 'categoria' => 'formato', 'hoja' => 'DATOS', 'fila' => 2, 'celda' => 'A2', 'mensaje' => 'x'],
        ], $this->rutaDestino);

        self::assertSame($hashAntes, hash_file('sha256', $this->rutaOriginal));
    }

    /**
     * Sprint "Nuevas reglas de validación...", Regla 2: verifica la
     * compatibilidad real descarga -> reincorporación con el Excel
     * anotado. `ExcelReader::read()` (el mismo lector que usa el flujo
     * real de prevalidación) debe excluir la hoja "Errores" que acabamos
     * de generar, para que un `StrictStructureValidator` posterior nunca
     * la rechace si el usuario descarga este archivo y lo vuelve a subir.
     */
    public function test_la_hoja_errores_generada_se_reconoce_al_releer_el_archivo_anotado(): void
    {
        (new ExcelAnnotator())->anotar($this->rutaOriginal, [
            ['tipo' => 'error', 'codigo' => 'X', 'categoria' => 'formato', 'hoja' => 'DATOS', 'fila' => 2, 'celda' => 'A2', 'mensaje' => 'x'],
        ], $this->rutaDestino);

        $hojas = (new ExcelReader())->read($this->rutaDestino);

        self::assertArrayHasKey('DATOS', $hojas, 'La hoja de datos original sí debe seguir presente.');
        self::assertArrayNotHasKey('Errores', $hojas, 'La hoja de anotación del propio sistema nunca debe llegar al motor de prevalidación.');
    }

    /**
     * Una hoja oficial real que, por casualidad, se llamara literalmente
     * "Errores" (sin haber sido generada por `ExcelAnnotator`) NO debe
     * excluirse: el reconocimiento es por el rango con nombre real que
     * solo esta clase crea, nunca por coincidencia de título.
     */
    public function test_una_hoja_oficial_llamada_errores_sin_el_marcador_real_no_se_excluye(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('DATOS');
        $otra = $spreadsheet->createSheet();
        $otra->setTitle('Errores');
        $otra->setCellValue('A1', 'dato legítimo, no generado por el sistema');

        $ruta = sys_get_temp_dir() . '/phpunit_errores_legitima_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);

        $hojas = (new ExcelReader())->read($ruta);
        @unlink($ruta);

        self::assertArrayHasKey('Errores', $hojas, 'Sin el marcador real (rango con nombre), una hoja "Errores" legítima debe tratarse como cualquier otra.');
    }
}
