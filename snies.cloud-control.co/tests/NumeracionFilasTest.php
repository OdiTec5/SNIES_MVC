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
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\UniqueCodeValidator;

/**
 * Sprint corrector "Precisión de filas y robustez de metadata", Tarea 1.
 *
 * Antes de este sprint, `ExcelToDataAdapter::adaptarHoja()` reindexaba
 * secuencialmente (`$registros[] = ...`) las filas que sobrevivían al
 * filtro de `filaVacia()`. Si el usuario dejaba una fila completamente
 * vacía intercalada (no al final), todas las filas posteriores a ese
 * hueco quedaban "corridas" un puesto, y cada validador que calcula
 * `$index + 2` reportaba un número de fila de Excel distinto al real.
 *
 * El cambio corrige esto conservando el índice ORIGINAL de cada fila como
 * clave del array (ver docblock de `adaptarHoja()`), sin tocar ningún
 * validador que solo recorra `$rows` con `foreach ($rows as $index =>
 * $row)` — exactamente el patrón que ya usan `CompletenessValidator`,
 * `FormatValidator` y `UniqueCodeValidator`.
 */
class NumeracionFilasTest extends TestCase
{
    // ===================== Nivel adaptador (sin Excel real) =====================

    public function test_fila_vacia_intercalada_no_desplaza_el_indice_de_las_filas_posteriores(): void
    {
        $crudo = ['H' => ['headers' => ['CODIGO'], 'rows' => [
            ['C1'],       // índice 0 -> fila Excel 2
            [null],       // índice 1 -> fila Excel 3 (vacía, se descarta)
            ['C2'],       // índice 2 -> fila Excel 4
        ]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        self::assertSame([0, 2], array_keys($adaptado['H']), 'La clave debe ser el índice ORIGINAL, no una renumeración secuencial.');
        self::assertSame('C1', $adaptado['H'][0]['CODIGO']);
        self::assertSame('C2', $adaptado['H'][2]['CODIGO']);
    }

    public function test_filas_vacias_al_final_no_alteran_el_resultado(): void
    {
        $crudo = ['H' => ['headers' => ['CODIGO'], 'rows' => [
            ['C1'],  // índice 0 -> fila Excel 2
            ['C2'],  // índice 1 -> fila Excel 3
            [null],  // índice 2 -> vacía, al final
            [null],  // índice 3 -> vacía, al final
        ]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        self::assertSame([0, 1], array_keys($adaptado['H']));
        self::assertCount(2, $adaptado['H']);
    }

    /** Comportamiento anterior conservado: sin huecos, la cuenta de fila sigue siendo exactamente la de siempre. */
    public function test_sin_filas_vacias_intercaladas_conserva_el_comportamiento_anterior(): void
    {
        $crudo = ['H' => ['headers' => ['CODIGO'], 'rows' => [
            ['C1'], // índice 0 -> fila Excel 2
            ['C1'], // índice 1 -> fila Excel 3 (duplicado inmediato, sin huecos)
        ]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($adaptado, $this->definicionConCodigoUnico(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame(3, $resultado->errors()[0]->row, 'Sin huecos, la fila duplicada reportada debe seguir siendo la 3, igual que antes de este sprint.');
    }

    // ===================== Prueba obligatoria 1: UniqueCodeValidator =====================

    public function test_dos_codigos_duplicados_separados_por_fila_vacia_senalan_las_filas_reales(): void
    {
        $crudo = ['H' => ['headers' => ['CODIGO'], 'rows' => [
            ['C1'],  // índice 0 -> fila Excel 2 (primera aparición)
            [null],  // índice 1 -> fila Excel 3 (vacía)
            ['C1'],  // índice 2 -> fila Excel 4 (duplicado real)
        ]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($adaptado, $this->definicionConCodigoUnico(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame(4, $error->row, 'La fila con el duplicado real es la 4 de Excel, no la 3.');
        self::assertStringContainsString('fila 2', $error->message, 'La primera aparición real está en la fila 2 de Excel, no en la 1.');
    }

    // ===================== Prueba obligatoria 2: CompletenessValidator =====================

    public function test_campo_obligatorio_vacio_despues_de_fila_vacia_intercalada_senala_la_fila_real(): void
    {
        $crudo = ['H' => ['headers' => ['CODIGO', 'NOMBRE'], 'rows' => [
            ['C1', 'Juan'], // índice 0 -> fila Excel 2, válida
            [null, null],   // índice 1 -> fila Excel 3, vacía
            ['C2', ''],     // índice 2 -> fila Excel 4, NOMBRE vacío (real)
        ]]];

        $definicion = ['sheets' => [['name' => 'H', 'columns' => [
            ['name' => 'CODIGO', 'required' => true],
            ['name' => 'NOMBRE', 'required' => true],
        ]]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new CompletenessValidator())->validate($adaptado, $definicion, $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame(4, $resultado->errors()[0]->row, 'El campo vacío real está en la fila 4 de Excel, no en la 3.');
    }

    // ===================== Prueba obligatoria 3: FormatValidator (max_length) =====================

    public function test_valor_que_excede_max_length_despues_de_fila_vacia_intercalada_senala_la_fila_real(): void
    {
        $crudo = ['H' => ['headers' => ['CAMPO'], 'rows' => [
            ['ABCDE'],  // índice 0 -> fila Excel 2, 5 caracteres, dentro del límite
            [null],     // índice 1 -> fila Excel 3, vacía
            ['ABCDEF'], // índice 2 -> fila Excel 4, 6 caracteres, excede el límite real
        ]]];

        $definicion = ['sheets' => [['name' => 'H', 'columns' => [
            ['name' => 'CAMPO', 'max_length' => 5],
        ]]]];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, null);

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate($adaptado, $definicion, $resultado);

        $erroresLongitud = array_values(array_filter($resultado->errors(), static fn ($e) => $e->code === 'FORMAT_MAX_LENGTH'));

        self::assertCount(1, $erroresLongitud);
        self::assertSame(4, $erroresLongitud[0]->row, 'El valor que excede la longitud está en la fila 4 de Excel, no en la 3.');
    }

    // ===================== Prueba obligatoria 6: Excel anotado resalta la celda real =====================

    /**
     * Usa `FormatValidator` (no `CompletenessValidator`): es el único de
     * los dos que calcula `cell` — `CompletenessValidator` nunca lo
     * calcula (limitación preexistente, no introducida por este sprint),
     * así que sus errores nunca resaltan una celda, solo aparecen listados
     * en la hoja "Errores". Esta prueba exige, por diseño, un error CON
     * celda calculada, para probar el resaltado real.
     */
    public function test_excel_anotado_resalta_la_celda_real_tras_fila_vacia_intercalada(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('H');
        $sheet->fromArray(['CODIGO', 'CAMPO'], null, 'A1');
        $sheet->fromArray(['C1', 'ABCDE'], null, 'A2');   // fila 2: válida (5 caracteres, dentro del límite)
        // fila 3: se deja completamente vacía a propósito (ninguna celda escrita).
        $sheet->fromArray(['C2', 'ABCDEF'], null, 'A4');  // fila 4: CAMPO excede el límite real (6 caracteres)

        $rutaOriginal = sys_get_temp_dir() . '/phpunit_numeracion_origen_' . uniqid() . '.xlsx';
        $rutaDestino = sys_get_temp_dir() . '/phpunit_numeracion_destino_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($rutaOriginal);

        $definicion = ['sheets' => [['name' => 'H', 'columns' => [
            ['name' => 'CODIGO'],
            ['name' => 'CAMPO', 'max_length' => 5],
        ]]]];

        $hojas = (new ExcelReader())->read($rutaOriginal);
        $datos = (new ExcelToDataAdapter())->adapt($hojas, $definicion);

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate($datos, $definicion, $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame('FORMAT_MAX_LENGTH', $error->code);
        self::assertSame(4, $error->row);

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
        $hojaAnotada = $anotado->getSheetByName('H');

        // La celda real con el problema es B4 (CAMPO, fila 4) — nunca B3.
        self::assertSame('FFC7CE', $hojaAnotada->getStyle('B4')->getFill()->getStartColor()->getRGB(), 'Debe resaltarse la celda REAL (B4), no la desplazada (B3).');
        self::assertNotSame('FFC7CE', $hojaAnotada->getStyle('B3')->getFill()->getStartColor()->getRGB(), 'La fila 3 está vacía: no debe resaltarse nada ahí.');

        @unlink($rutaOriginal);
        @unlink($rutaDestino);
    }

    // ===================== Helpers =====================

    private function definicionConCodigoUnico(): array
    {
        return ['sheets' => [['name' => 'H', 'columns' => [
            ['name' => 'CODIGO', 'unique_within_sheet' => true],
        ]]]];
    }
}
