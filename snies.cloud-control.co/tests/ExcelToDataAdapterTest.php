<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;

/**
 * Prueba pura del adaptador (sin PhpSpreadsheet ni archivos reales): dada
 * la estructura plana que produciría ExcelReader, debe entregar
 * exactamente la forma que espera PrevalidationEngine::validate().
 */
class ExcelToDataAdapterTest extends TestCase
{
    public function test_adapts_headers_and_rows_into_associative_records(): void
    {
        $crudo = [
            'REGISTROS' => [
                'headers' => ['AÑO', 'CODIGO', 'NOMBRE'],
                'rows' => [
                    ['ABC', ' ABC001 ', 'Curso A'],
                    [2026, '', 'Curso B'],
                ],
            ],
            'DETALLE' => [
                'headers' => ['CODIGO', 'VALOR'],
                'rows' => [
                    ['ABC001', 100],
                    ['ABC999', 200],
                ],
            ],
        ];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo);

        self::assertSame([
            'REGISTROS' => [
                ['AÑO' => 'ABC', 'CODIGO' => ' ABC001 ', 'NOMBRE' => 'Curso A'],
                ['AÑO' => 2026, 'CODIGO' => '', 'NOMBRE' => 'Curso B'],
            ],
            'DETALLE' => [
                ['CODIGO' => 'ABC001', 'VALOR' => 100],
                ['CODIGO' => 'ABC999', 'VALOR' => 200],
            ],
        ], $adaptado);
    }

    /**
     * Sprint corrector "Precisión de filas y robustez de metadata", Tarea 1:
     * la fila vacía intermedia se descarta igual que siempre, pero la
     * clave de la fila SIGUIENTE ya no se reindexa secuencialmente — debe
     * conservar su índice ORIGINAL (2, no 1), para que los validadores
     * que calculan `$index + 2` reporten la fila REAL de Excel. Antes de
     * este sprint, esta prueba esperaba la reindexación (clave 1) — eso
     * era precisamente el defecto que desalineaba el número de fila
     * reportado tras un hueco (ver docblock de
     * `ExcelToDataAdapter::adaptarHoja()`).
     */
    public function test_skips_fully_empty_rows(): void
    {
        $crudo = [
            'HOJA' => [
                'headers' => ['A', 'B'],
                'rows' => [
                    ['1', '2'],
                    [null, ''],
                    ['3', '4'],
                ],
            ],
        ];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo);

        self::assertSame([
            0 => ['A' => '1', 'B' => '2'],
            2 => ['A' => '3', 'B' => '4'],
        ], $adaptado['HOJA']);
    }

    public function test_ignores_columns_with_empty_header(): void
    {
        $crudo = [
            'HOJA' => [
                'headers' => ['A', '', 'C'],
                'rows' => [
                    ['1', 'ignorar', '3'],
                ],
            ],
        ];

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo);

        self::assertSame([
            ['A' => '1', 'C' => '3'],
        ], $adaptado['HOJA']);
    }

    /**
     * Sprint 4D — Test 1: una columna declarada `read_as: text` en la
     * definición conserva/produce un valor textual, aunque ExcelReader
     * haya entregado un tipo nativo (int) para esa celda.
     */
    public function test_columna_read_as_text_convierte_valor_numerico_nativo_a_string(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['NUM_DOCUMENTO'],
                'rows' => [
                    [1140821923],
                ],
            ],
        ];

        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['NUM_DOCUMENTO']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        self::assertSame('1140821923', $adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
        self::assertIsString($adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
    }

    /**
     * Sprint 4D — Test 2: dentro del pipeline controlado (adapter), un
     * valor con ceros a la izquierda que YA llega como texto desde
     * ExcelReader (celda de Excel almacenada como texto) no se convierte
     * a entero en ningún punto de adapt().
     */
    public function test_ceros_a_la_izquierda_no_se_pierden_cuando_ya_llegan_como_texto(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['NUM_DOCUMENTO'],
                'rows' => [
                    ['000123456789012345'],
                ],
            ],
        ];

        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['NUM_DOCUMENTO']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        self::assertSame('000123456789012345', $adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
    }

    /**
     * Sprint 4D — Test 3: una columna SIN read_as mantiene exactamente el
     * comportamiento anterior a este sprint (tipo nativo intacto).
     */
    public function test_columna_sin_read_as_mantiene_comportamiento_anterior(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['NUM_DOCUMENTO', 'AÑO'],
                'rows' => [
                    [1140821923, 2026],
                ],
            ],
        ];

        // Definición que declara read_as=text solo para AÑO, no para NUM_DOCUMENTO.
        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['AÑO']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        self::assertSame(1140821923, $adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
        self::assertIsInt($adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
        self::assertSame('2026', $adaptado['PARTICIPANTES'][0]['AÑO']);
    }

    /**
     * Sprint 4D — Test 4: ID_PARTICIPANTE, que ya llega como string desde
     * ExcelReader, se conserva exactamente igual al pasar por read_as=text
     * (la conversión es un no-op para valores que ya son string).
     */
    public function test_id_participante_string_se_conserva_igual_con_read_as_text(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['ID_PARTICIPANTE'],
                'rows' => [
                    ['snies-0000047433'],
                ],
            ],
        ];

        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['ID_PARTICIPANTE']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        self::assertSame('snies-0000047433', $adaptado['PARTICIPANTES'][0]['ID_PARTICIPANTE']);
    }

    /**
     * Sprint 4D — Test 5: un valor grande, representado como float por PHP
     * (p. ej. porque excede PHP_INT_MAX o porque PhpSpreadsheet lo calculó
     * como float), se convierte a texto SIN notación científica.
     */
    public function test_valor_float_grande_no_se_convierte_a_notacion_cientifica(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['NUM_DOCUMENTO'],
                'rows' => [
                    [1.2345678901234E+19],
                ],
            ],
        ];

        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['NUM_DOCUMENTO']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        $valor = $adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO'];

        self::assertIsString($valor);
        self::assertStringNotContainsStringIgnoringCase('E+', $valor);
        self::assertMatchesRegularExpression('/^\d+$/', $valor);
    }

    /**
     * Sprint 4D — Test 6: read_as=text solo cambia la REPRESENTACIÓN del
     * valor; no introduce ninguna regla de validación de contenido. Un
     * valor con letras pasa intacto (la decisión de aceptarlo o
     * rechazarlo pertenece a una capa de validación futura, no al adapter).
     */
    public function test_read_as_text_no_valida_contenido_deja_pasar_valor_con_letras(): void
    {
        $crudo = [
            'PARTICIPANTES' => [
                'headers' => ['NUM_DOCUMENTO'],
                'rows' => [
                    ['1140821923A'],
                ],
            ],
        ];

        $definicion = $this->definicionConReadAsText('PARTICIPANTES', ['NUM_DOCUMENTO']);

        $adaptado = (new ExcelToDataAdapter())->adapt($crudo, $definicion);

        self::assertSame('1140821923A', $adaptado['PARTICIPANTES'][0]['NUM_DOCUMENTO']);
    }

    /**
     * @param list<string> $columnasTexto
     * @return array{sheets: list<array{name: string, columns: list<array{name: string, read_as?: string}>}>}
     */
    private function definicionConReadAsText(string $nombreHoja, array $columnasTexto): array
    {
        return [
            'sheets' => [
                [
                    'name' => $nombreHoja,
                    'columns' => array_map(
                        static fn (string $nombre): array => ['name' => $nombre, 'read_as' => 'text'],
                        $columnasTexto
                    ),
                ],
            ],
        ];
    }
}
