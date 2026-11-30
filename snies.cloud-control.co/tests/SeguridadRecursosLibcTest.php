<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelLimiteException;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelReadException;

/**
 * LIB-C (auditoría técnica final): SEG-005, SEG-006, SEG-007, PER-001 y
 * PER-002 con archivos sintéticos. Sin base de datos.
 */
class SeguridadRecursosLibcTest extends TestCase
{
    /** @var list<string> */
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            if (is_dir($ruta)) {
                foreach (glob($ruta . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                @rmdir($ruta);
            } elseif (is_file($ruta)) {
                @unlink($ruta);
            }
        }
    }

    private function ruta(string $sufijo = '.xlsx'): string
    {
        return $this->temporales[] = sys_get_temp_dir() . '/libc_' . bin2hex(random_bytes(6)) . $sufijo;
    }

    /** @param callable(Spreadsheet): void $preparar */
    private function libro(callable $preparar): string
    {
        $libro = new Spreadsheet();
        $libro->getActiveSheet()->setTitle('DATOS');
        $libro->getActiveSheet()->fromArray([['COD', 'NOMBRE'], ['001', 'ANA']]);
        $preparar($libro);
        $ruta = $this->ruta();
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    // ===================== SEG-007 / PER-001: límites del lector =====================

    public function test_libro_normal_se_lee_igual_y_pasa_los_limites(): void
    {
        $ruta = $this->libro(static fn () => null);
        (new ExcelReader())->comprobarLimites($ruta);

        $hojas = (new ExcelReader())->read($ruta);
        self::assertSame(['COD', 'NOMBRE'], $hojas['DATOS']['headers']);
        self::assertSame([['001', 'ANA']], $hojas['DATOS']['rows'], 'Ceros iniciales y valores intactos.');
    }

    public function test_celda_aislada_en_xfd1048576_se_rechaza_antes_de_materializar(): void
    {
        $ruta = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValueExplicit('XFD1048576', 'x', DataType::TYPE_STRING));
        $inicio = hrtime(true);

        try {
            (new ExcelReader())->read($ruta);
            self::fail('Debió rechazarse.');
        } catch (ExcelLimiteException $e) {
            self::assertStringContainsString('«DATOS» llega hasta la columna XFD', $e->getMessage());
            self::assertStringNotContainsString(sys_get_temp_dir(), $e->getMessage(), 'Sin rutas físicas.');
        }

        self::assertLessThan(5.0, (hrtime(true) - $inicio) / 1e9, 'Rechazo temprano (antes tardaba ~116 s).');
    }

    public function test_limites_de_celdas_columnas_y_hojas(): void
    {
        // Celdas: 2 columnas × 75.001 filas declaradas = 150.002 > 150.000, con solo 5 celdas reales.
        $celdas = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValueExplicit('B75001', 'x', DataType::TYPE_STRING));
        $this->assertRechazo($celdas, 'ocupa 150.002 celdas');

        // Justo en el límite (2 × 75.000 = 150.000): se admite.
        $justo = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValueExplicit('B75000', 'x', DataType::TYPE_STRING));
        (new ExcelReader())->comprobarLimites($justo);

        // Columnas: ALM = columna 1.001.
        $columnas = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValueExplicit('ALM1', 'x', DataType::TYPE_STRING));
        $this->assertRechazo($columnas, '1.001 columnas');

        $hojas = $this->libro(static function (Spreadsheet $l): void {
            for ($i = 1; $i <= ExcelReader::MAX_HOJAS; $i++) {
                $l->createSheet()->setTitle('H' . $i);
            }
        });
        $this->assertRechazo($hojas, 'hojas; el máximo');
    }

    public function test_contenido_descomprimido_excesivo_se_rechaza_sin_extraerlo(): void
    {
        $ruta = $this->libro(static fn () => null);
        $zip = new \ZipArchive();
        $zip->open($ruta);
        $zip->addFromString('xl/media/relleno.bin', str_repeat("\0", ExcelReader::MAX_BYTES_DESCOMPRIMIDOS + 1));
        $zip->close();

        $this->assertRechazo($ruta, 'tamaño máximo');
        self::assertLessThan(2 * 1024 * 1024, filesize($ruta), 'El archivo comprimido es pequeño: se mide el contenido real.');
    }

    public function test_archivo_corrupto_sigue_siendo_error_de_lectura_y_no_de_limite(): void
    {
        $ruta = $this->ruta();
        file_put_contents($ruta, "PK\x03\x04" . random_bytes(64));

        try {
            (new ExcelReader())->read($ruta);
            self::fail('Debió fallar.');
        } catch (ExcelReadException $e) {
            self::assertNotInstanceOf(ExcelLimiteException::class, $e);
        }
    }

    private function assertRechazo(string $ruta, string $fragmento): void
    {
        try {
            (new ExcelReader())->comprobarLimites($ruta);
            self::fail("Debió rechazarse: {$fragmento}");
        } catch (ExcelLimiteException $e) {
            self::assertStringContainsString($fragmento, $e->getMessage());
        }
    }

    // ===================== SEG-005 / PER-002: anotado =====================

    /** @return list<array<string,mixed>> */
    private function detalles(): array
    {
        return [
            ['tipo' => 'error', 'codigo' => 'FORMAT_INVALID_TYPE', 'categoria' => 'formato', 'hoja' => 'DATOS', 'fila' => '2', 'celda' => 'B2',
                'columna' => 'NOMBRE', 'campo' => 'NOMBRE', 'mensaje' => '=1+1 mensaje', 'valor_actual' => '=HYPERLINK("http://ejemplo.invalid","x")'],
            ['tipo' => 'error', 'codigo' => 'X', 'categoria' => 'formato', 'hoja' => '@hoja', 'fila' => null, 'celda' => null,
                'columna' => null, 'campo' => null, 'mensaje' => '-2+3', 'valor_actual' => '+cmd|calc!A0'],
        ];
    }

    public function test_la_hoja_errores_escribe_todo_como_texto_y_la_fila_como_numero(): void
    {
        $original = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValue('C2', '=1+1'));
        $destino = $this->ruta();
        (new ExcelAnnotator())->anotar($original, $this->detalles(), $destino);

        $libro = IOFactory::load($destino);
        $errores = $libro->getSheetByName('Errores');

        foreach (['H2', 'I2', 'D3', 'H3', 'I3'] as $celda) {
            self::assertSame(DataType::TYPE_STRING, $errores->getCell($celda)->getDataType(), $celda);
        }
        self::assertSame('=HYPERLINK("http://ejemplo.invalid","x")', $errores->getCell('I2')->getValue());
        self::assertSame(DataType::TYPE_NUMERIC, $errores->getCell('E2')->getDataType(), 'Fila numérica como antes.');
        self::assertSame(2, $errores->getCell('E2')->getValue());
        self::assertSame('', (string) $errores->getCell('E3')->getValue());

        // La fórmula legítima del archivo original se conserva como fórmula.
        self::assertSame(DataType::TYPE_FORMULA, $libro->getSheetByName('DATOS')->getCell('C2')->getDataType());
        self::assertSame('=1+1', $libro->getSheetByName('DATOS')->getCell('C2')->getValue());

        // Volver a subir el anotado: la hoja Errores del sistema sigue excluida.
        self::assertArrayNotHasKey('Errores', (new ExcelReader())->read($destino));
    }

    public function test_escritura_atomica_sin_temporales_y_sin_tocar_el_destino_si_falla(): void
    {
        $original = $this->libro(static fn () => null);
        $directorio = $this->temporales[] = sys_get_temp_dir() . '/libc_dir_' . bin2hex(random_bytes(6));
        mkdir($directorio);

        $destino = $directorio . '/prevalidacion_1.xlsx';
        (new ExcelAnnotator())->anotar($original, $this->detalles(), $destino);
        self::assertSame(['prevalidacion_1.xlsx'], array_values(array_diff(scandir($directorio), ['.', '..'])), 'Sin temporales.');

        // Destino imposible (es un directorio): falla, no deja temporales y no altera nada.
        $bloqueado = $directorio . '/bloqueado.xlsx';
        mkdir($bloqueado);

        try {
            (new ExcelAnnotator())->anotar($original, $this->detalles(), $bloqueado);
            self::fail('Debió fallar.');
        } catch (\Throwable) {
        }

        self::assertTrue(is_dir($bloqueado));
        self::assertSame(['bloqueado.xlsx', 'prevalidacion_1.xlsx'], array_values(array_diff(scandir($directorio), ['.', '..'])));
        @rmdir($bloqueado);
    }

    public function test_el_anotado_aplica_los_mismos_limites_antes_de_cargar(): void
    {
        $bomba = $this->libro(static fn (Spreadsheet $l) => $l->getActiveSheet()->setCellValueExplicit('XFD1048576', 'x', DataType::TYPE_STRING));
        $destino = $this->ruta();

        $this->expectException(ExcelLimiteException::class);

        try {
            (new ExcelAnnotator())->anotar($bomba, [], $destino);
        } finally {
            self::assertFileDoesNotExist($destino);
        }
    }

    public function test_presupuesto_del_anotado_cuenta_celdas_y_hallazgos(): void
    {
        $original = $this->libro(static fn () => null); // 2 columnas × 2 filas = 4 celdas declaradas
        $hallazgo = ['tipo' => 'error', 'codigo' => 'X', 'categoria' => 'formato', 'hoja' => 'DATOS', 'fila' => 2, 'celda' => null,
            'columna' => 'COD', 'campo' => 'COD', 'mensaje' => 'm', 'valor_actual' => 'v'];
        $maximo = intdiv(ExcelAnnotator::MAX_UNIDADES_ANOTADO - 4, ExcelAnnotator::PESO_HALLAZGO);

        $destino = $this->ruta();
        (new ExcelAnnotator())->anotar($original, array_fill(0, 50, $hallazgo), $destino);
        self::assertFileExists($destino, 'Dentro del presupuesto: se genera.');

        $rechazado = $this->ruta();
        $inicio = hrtime(true);

        try {
            (new ExcelAnnotator())->anotar($original, array_fill(0, $maximo + 1, $hallazgo), $rechazado);
            self::fail('Debió rechazarse.');
        } catch (ExcelLimiteException $e) {
            self::assertStringContainsString('hallazgos', $e->getMessage());
        }

        self::assertFileDoesNotExist($rechazado);
        self::assertLessThan(2.0, (hrtime(true) - $inicio) / 1e9, 'Rechazo antes de cargar el libro.');
    }

    // ===================== SEG-006: CSV del maestro =====================

    public function test_neutralizacion_de_formulas_en_el_csv(): void
    {
        $metodo = new \ReflectionMethod(\Controlador\ParticipanteController::class, 'neutralizarFormula');
        $neutralizar = static fn (?string $v): string => $metodo->invoke(new \Controlador\ParticipanteController(), $v);

        foreach (['=1+1', ' =1+1', "\u{00A0}=1", "\t=1", "\r=1", '+57', '-1', '@SUMA', "\x01=1", "\t"] as $peligroso) {
            self::assertSame("'" . $peligroso, $neutralizar($peligroso), var_export($peligroso, true));
        }

        foreach (['ANA', 'DE LA CRUZ', '0012', 'O\'NEIL', 'ÑUÑEZ', '', '1-2', 'a=b'] as $normal) {
            self::assertSame($normal, $neutralizar($normal), $normal);
        }

        self::assertSame('', $neutralizar(null));
    }
}
