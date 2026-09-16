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
            ['A' => '1', 'B' => '2'],
            ['A' => '3', 'B' => '4'],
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
}
