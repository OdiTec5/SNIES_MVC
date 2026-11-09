<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\RepeatedHeaderRowValidator;

/** Sprint "Ajuste final — Detección de encabezados repetidos en filas de datos". */
class RepeatedHeaderRowValidatorTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'PROYECTOS_INVESTIGACION',
                    'columns' => [
                        ['name' => 'CODIGO_PROYECTO'],
                        ['name' => 'NOMBRE_PROYECTO'],
                        ['name' => 'DURACION_PROYECTO'],
                    ],
                ],
                [
                    'name' => 'PROY_INVEST_CENTRO',
                    'columns' => [
                        ['name' => 'CODIGO_PROYECTO'],
                        ['name' => 'CODIGO_CENTRO'],
                    ],
                ],
            ],
        ];
    }

    // 1. Fila idéntica a los encabezados -> error.
    public function test_fila_identica_a_los_encabezados_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO' => 'NOMBRE_PROYECTO', 'DURACION_PROYECTO' => 'DURACION_PROYECTO'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame('STRUCTURE_REPEATED_HEADER_ROW', $resultado->errors()[0]->code);
    }

    // 2. Un solo valor diferente -> sin error.
    public function test_fila_con_un_solo_valor_diferente_no_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO' => 'NOMBRE_PROYECTO', 'DURACION_PROYECTO' => '12'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 3. Mismos valores en orden diferente (entre columnas) -> sin error.
    public function test_mismos_valores_en_orden_diferente_no_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            // El valor de CODIGO_PROYECTO es el encabezado de NOMBRE_PROYECTO, y viceversa: ninguna columna coincide con su propio nombre.
            ['CODIGO_PROYECTO' => 'NOMBRE_PROYECTO', 'NOMBRE_PROYECTO' => 'CODIGO_PROYECTO', 'DURACION_PROYECTO' => 'DURACION_PROYECTO'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 4. Fila completamente vacía -> sin error (nunca llega siquiera al validador).
    public function test_fila_completamente_vacia_no_genera_error(): void
    {
        $crudo = ['PROYECTOS_INVESTIGACION' => ['headers' => ['CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO'], 'rows' => [
            [null, null, null],
        ]]];
        $data = (new ExcelToDataAdapter())->adapt($crudo, null);

        self::assertArrayNotHasKey(0, $data['PROYECTOS_INVESTIGACION'] ?? [], 'La fila vacía debe haber sido descartada por el adaptador.');

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 5. Fila legítima de datos -> sin error.
    public function test_fila_legitima_de_datos_no_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'PI-001', 'NOMBRE_PROYECTO' => 'Estudio de calidad del agua', 'DURACION_PROYECTO' => '12'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 6. La comparación es independiente por hoja.
    public function test_la_comparacion_es_independiente_por_hoja(): void
    {
        $data = [
            // PROYECTOS_INVESTIGACION: fila legítima, no repite encabezados.
            'PROYECTOS_INVESTIGACION' => [
                ['CODIGO_PROYECTO' => 'PI-001', 'NOMBRE_PROYECTO' => 'Proyecto real', 'DURACION_PROYECTO' => '12'],
            ],
            // PROY_INVEST_CENTRO: SÍ repite sus propios encabezados.
            'PROY_INVEST_CENTRO' => [
                ['CODIGO_PROYECTO' => 'CODIGO_PROYECTO', 'CODIGO_CENTRO' => 'CODIGO_CENTRO'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame('PROY_INVEST_CENTRO', $resultado->errors()[0]->sheet);
    }

    // 7. Código legítimo que coincide con el nombre de UNA columna (pero no todas) -> sin error.
    public function test_codigo_que_coincide_con_el_nombre_de_una_columna_no_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            // CODIGO_PROYECTO vale literalmente "NOMBRE_PROYECTO" (coincidencia real del código con el nombre de OTRA columna),
            // pero las demás columnas tienen datos legítimos: no todas coinciden con su propio nombre.
            ['CODIGO_PROYECTO' => 'NOMBRE_PROYECTO', 'NOMBRE_PROYECTO' => 'Estudio real', 'DURACION_PROYECTO' => '12'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 8. El error identifica hoja y número real de fila (tras un hueco intercalado).
    public function test_el_error_identifica_hoja_y_fila_real_tras_hueco_intercalado(): void
    {
        $crudo = ['PROY_INVEST_CENTRO' => ['headers' => ['CODIGO_PROYECTO', 'CODIGO_CENTRO'], 'rows' => [
            ['PI-001', 'C-01'],                          // índice 0 -> fila Excel 2, válida
            [null, null],                                 // índice 1 -> fila Excel 3, vacía
            ['CODIGO_PROYECTO', 'CODIGO_CENTRO'],          // índice 2 -> fila Excel 4, encabezados repetidos reales
        ]]];
        $data = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame('PROY_INVEST_CENTRO', $error->sheet);
        self::assertSame(4, $error->row, 'Debe señalar la fila 4 real de Excel, no la 3 (desplazada por el hueco).');
    }

    // 10. Filas adicionales legítimas de registros (en volumen) siguen permitidas.
    public function test_filas_adicionales_legitimas_en_volumen_siguen_permitidas(): void
    {
        $filas = [];
        for ($i = 1; $i <= 50; $i++) {
            $filas[] = ['CODIGO_PROYECTO' => "PI-$i", 'NOMBRE_PROYECTO' => "Proyecto $i", 'DURACION_PROYECTO' => (string) $i];
        }

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate(['PROYECTOS_INVESTIGACION' => $filas], $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 9. El Excel anotado resalta la fila correcta.
    public function test_el_excel_anotado_resalta_la_fila_correcta(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('PROYECTOS_INVESTIGACION');
        $sheet->fromArray(['CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO'], null, 'A1');
        $sheet->fromArray(['PI-001', 'Proyecto real', '12'], null, 'A2'); // fila 2: legítima
        $sheet->fromArray(['CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO'], null, 'A3'); // fila 3: encabezados repetidos

        $rutaOriginal = sys_get_temp_dir() . '/phpunit_encabezados_origen_' . uniqid() . '.xlsx';
        $rutaDestino = sys_get_temp_dir() . '/phpunit_encabezados_destino_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($rutaOriginal);

        $hojas = (new ExcelReader())->read($rutaOriginal);
        $datos = (new ExcelToDataAdapter())->adapt($hojas, $this->definicion());

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($datos, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame(3, $error->row);

        $detalles = [[
            'tipo' => 'error',
            'codigo' => $error->code,
            'categoria' => $error->category,
            'hoja' => $error->sheet,
            'fila' => $error->row,
            'celda' => $error->cell,
            'columna' => $error->column,
            'campo' => $error->column,
            'mensaje' => $error->message,
            'valor_actual' => $error->value,
        ]];

        (new ExcelAnnotator())->anotar($rutaOriginal, $detalles, $rutaDestino);

        $anotado = IOFactory::load($rutaDestino);
        $hojaAnotada = $anotado->getSheetByName('PROYECTOS_INVESTIGACION');

        self::assertSame('FFC7CE', $hojaAnotada->getStyle('A3')->getFill()->getStartColor()->getRGB(), 'Debe resaltarse la fila 3 real (celda A3), la que repite los encabezados.');
        self::assertNotSame('FFC7CE', $hojaAnotada->getStyle('A2')->getFill()->getStartColor()->getRGB(), 'La fila 2 es legítima: no debe resaltarse.');

        @unlink($rutaOriginal);
        @unlink($rutaDestino);
    }

    // ===================== Hallazgo 4 (sprint de seguridad): mayúsculas =====================

    // 11. Fila con los encabezados repetidos pero en minúsculas -> SÍ genera error.
    public function test_fila_con_encabezados_en_minusculas_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'codigo_proyecto', 'NOMBRE_PROYECTO' => 'nombre_proyecto', 'DURACION_PROYECTO' => 'duracion_proyecto'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame('STRUCTURE_REPEATED_HEADER_ROW', $resultado->errors()[0]->code);
    }

    // 12. Fila con mezcla de mayúsculas/minúsculas distintas por columna -> SÍ genera error (sigue siendo TODAS, solo que ahora sin distinguir mayúsculas).
    public function test_fila_con_mayusculas_mixtas_por_columna_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'Codigo_Proyecto', 'NOMBRE_PROYECTO' => 'NOMBRE_PROYECTO', 'DURACION_PROYECTO' => 'duracion_proyecto'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
    }

    // 13. Si SOLO UNA columna coincide salvo mayúsculas pero las demás son datos reales -> sin error (sigue exigiendo que TODAS coincidan).
    public function test_una_sola_columna_coincide_salvo_mayusculas_no_genera_error(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => 'codigo_proyecto', 'NOMBRE_PROYECTO' => 'Estudio real de laboratorio', 'DURACION_PROYECTO' => '12'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 14. No es un comparador difuso: espacios extra o texto parcial NUNCA cuentan como coincidencia, ni con el cambio de mayúsculas.
    public function test_espacios_extra_o_coincidencia_parcial_nunca_cuentan_como_repetido(): void
    {
        $data = ['PROYECTOS_INVESTIGACION' => [
            ['CODIGO_PROYECTO' => ' codigo_proyecto', 'NOMBRE_PROYECTO' => 'nombre_proyecto ', 'DURACION_PROYECTO' => 'DURACION_PROYECT'],
        ]];

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors(), 'Espacios extra o un nombre incompleto nunca deben tratarse como coincidencia — solo mayúsculas/minúsculas se ignoran, nada más.');
    }

    // 15. Un valor NO textual (numérico/nulo) nunca puede "coincidir" con el nombre de una columna, sea cual sea su mayúscula/minúscula.
    public function test_valor_no_textual_nunca_coincide_con_el_nombre_de_una_columna(): void
    {
        $crudo = ['PROYECTOS_INVESTIGACION' => ['headers' => ['CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO'], 'rows' => [
            [123, 'nombre_proyecto', 'duracion_proyecto'],
        ]]];
        $data = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    // 16. Integración real: el Excel anotado también resalta la fila correcta cuando los encabezados repetidos están en mayúsculas distintas.
    public function test_el_excel_anotado_resalta_la_fila_correcta_con_mayusculas_distintas(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('PROYECTOS_INVESTIGACION');
        $sheet->fromArray(['CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO'], null, 'A1');
        $sheet->fromArray(['PI-001', 'Proyecto real', '12'], null, 'A2'); // fila 2: legítima
        $sheet->fromArray(['codigo_proyecto', 'NOMBRE_proyecto', 'Duracion_Proyecto'], null, 'A3'); // fila 3: encabezados repetidos, mayúsculas distintas

        $rutaOriginal = sys_get_temp_dir() . '/phpunit_encabezados_mayus_origen_' . uniqid() . '.xlsx';
        $rutaDestino = sys_get_temp_dir() . '/phpunit_encabezados_mayus_destino_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($rutaOriginal);

        $hojas = (new ExcelReader())->read($rutaOriginal);
        $datos = (new ExcelToDataAdapter())->adapt($hojas, $this->definicion());

        $resultado = new PrevalidationResult();
        (new RepeatedHeaderRowValidator())->validate($datos, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame(3, $error->row);

        $detalles = [[
            'tipo' => 'error',
            'codigo' => $error->code,
            'categoria' => $error->category,
            'hoja' => $error->sheet,
            'fila' => $error->row,
            'celda' => $error->cell,
            'columna' => $error->column,
            'campo' => $error->column,
            'mensaje' => $error->message,
            'valor_actual' => $error->value,
        ]];

        (new ExcelAnnotator())->anotar($rutaOriginal, $detalles, $rutaDestino);

        $anotado = IOFactory::load($rutaDestino);
        $hojaAnotada = $anotado->getSheetByName('PROYECTOS_INVESTIGACION');

        self::assertSame('FFC7CE', $hojaAnotada->getStyle('A3')->getFill()->getStartColor()->getRGB());

        @unlink($rutaOriginal);
        @unlink($rutaDestino);
    }

    // No alterar el contenido del archivo original.
    public function test_no_altera_el_contenido_del_archivo_original(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('H');
        $sheet->fromArray(['CODIGO_PROYECTO'], null, 'A1');
        $sheet->fromArray(['CODIGO_PROYECTO'], null, 'A2');

        $ruta = sys_get_temp_dir() . '/phpunit_encabezados_intacto_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $hashAntes = hash_file('sha256', $ruta);

        $hojas = (new ExcelReader())->read($ruta);
        $def = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'CODIGO_PROYECTO']]]]];
        $datos = (new ExcelToDataAdapter())->adapt($hojas, $def);
        (new RepeatedHeaderRowValidator())->validate($datos, $def, new PrevalidationResult());

        self::assertSame($hashAntes, hash_file('sha256', $ruta), 'Validar nunca debe modificar el archivo original.');

        @unlink($ruta);
    }
}
