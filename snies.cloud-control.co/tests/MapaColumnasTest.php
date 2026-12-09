<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;

/**
 * Sprint 3D — posición física real de los encabezados. Sin BD. La última
 * prueba lee un Excel sintético en el directorio temporal del sistema.
 */
class MapaColumnasTest extends TestCase
{
    private function mapa(array $hojas): MapaColumnas
    {
        return MapaColumnas::desdeHojasCrudas(array_map(static fn (array $h) => ['headers' => $h, 'rows' => []], $hojas));
    }

    public function test_encabezados_consecutivos(): void
    {
        $mapa = $this->mapa(['H' => ['AÑO', 'SEMESTRE', 'CODIGO']]);

        self::assertSame('A2', $mapa->celda('H', 'AÑO', 2));
        self::assertSame('B7', $mapa->celda('H', 'SEMESTRE', 7));
        self::assertSame('C3', $mapa->celda('H', 'CODIGO', 3));
    }

    public function test_encabezado_vacio_intermedio_conserva_la_posicion_fisica(): void
    {
        $mapa = $this->mapa(['H' => ['AÑO', null, 'SEMESTRE']]);

        self::assertSame('C2', $mapa->celda('H', 'SEMESTRE', 2), 'No debe correrse a B.');
    }

    public function test_varias_columnas_vacias_intermedias(): void
    {
        $mapa = $this->mapa(['H' => ['A1', '', null, 'X', null, '', 'Y']]);

        self::assertSame('A2', $mapa->celda('H', 'A1', 2));
        self::assertSame('D2', $mapa->celda('H', 'X', 2));
        self::assertSame('G9', $mapa->celda('H', 'Y', 9));
        self::assertNull($mapa->celda('H', '', 2));
    }

    public function test_columnas_invertidas(): void
    {
        $mapa = $this->mapa(['H' => ['CODIGO_CONVENIO', 'OTRA', 'MOVILIDAD_POR_CONVENIO']]);

        self::assertSame('A4', $mapa->celda('H', 'CODIGO_CONVENIO', 4));
        self::assertSame('C4', $mapa->celda('H', 'MOVILIDAD_POR_CONVENIO', 4));
    }

    public function test_columnas_posteriores_a_z(): void
    {
        $encabezados = array_map(static fn (int $i) => "C{$i}", range(0, 730));
        $mapa = $this->mapa(['H' => $encabezados]);

        self::assertSame('Z2', $mapa->celda('H', 'C25', 2));
        self::assertSame('AA2', $mapa->celda('H', 'C26', 2));
        self::assertSame('AZ2', $mapa->celda('H', 'C51', 2));
        self::assertSame('BA2', $mapa->celda('H', 'C52', 2));
        self::assertSame('ZZ2', $mapa->celda('H', 'C701', 2));
        self::assertSame('AAA2', $mapa->celda('H', 'C702', 2));
        self::assertSame(['A', 'Z', 'AA', 'XFD'], array_map([MapaColumnas::class, 'letraColumna'], [0, 25, 26, 16383]));
    }

    public function test_encabezado_repetido_es_ambiguo_y_no_tiene_coordenada(): void
    {
        $mapa = $this->mapa(['H' => ['X', 'DUP', 'Y', 'DUP', 'DUP']]);

        self::assertNull($mapa->celda('H', 'DUP', 2));
        self::assertSame('C2', $mapa->celda('H', 'Y', 2), 'Las demás columnas no se ven afectadas.');
    }

    public function test_encabezado_u_hoja_inexistentes_o_fila_invalida_devuelven_null(): void
    {
        $mapa = $this->mapa(['H' => ['X']]);

        self::assertNull($mapa->celda('H', 'NO_EXISTE', 2));
        self::assertNull($mapa->celda('OTRA', 'X', 2));
        self::assertNull($mapa->celda('H', 'X', 0));
        self::assertNull($mapa->celda('H', 'x', 2), 'Coincidencia exacta: no se ignoran mayúsculas.');
    }

    public function test_hojas_con_encabezados_iguales_en_posiciones_distintas(): void
    {
        $mapa = $this->mapa(['H1' => ['AÑO', 'CODIGO'], 'H2' => ['CODIGO', null, 'AÑO']]);

        self::assertSame('B2', $mapa->celda('H1', 'CODIGO', 2));
        self::assertSame('A2', $mapa->celda('H2', 'CODIGO', 2));
        self::assertSame('A5', $mapa->celda('H1', 'AÑO', 5));
        self::assertSame('C5', $mapa->celda('H2', 'AÑO', 5));
    }

    public function test_normalizacion_igual_a_la_del_adaptador(): void
    {
        // Encabezado numérico: el adaptador lo usa como (string); el mapa también.
        $mapa = $this->mapa(['H' => ['AÑO', 2026, null, '0']]);

        self::assertSame('B2', $mapa->celda('H', '2026', 2));
        self::assertSame('D2', $mapa->celda('H', '0', 2), '"0" es un encabezado válido, no vacío.');
    }

    public function test_no_modifica_los_datos_recibidos(): void
    {
        $crudo = ['H' => ['headers' => ['A', null, 'B'], 'rows' => [['1', 'x', '2']]]];
        $copia = $crudo;
        MapaColumnas::desdeHojasCrudas($crudo);

        self::assertSame($copia, $crudo);
    }

    public function test_excel_real_con_columnas_vacias_y_filas_vacias_coincide_con_la_fila_y_columna_fisicas(): void
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('H');
        // A=AÑO, B y C sin encabezado, D=SEMESTRE; fila 3 vacía; dato en fila 4.
        $hoja->fromArray([['AÑO', null, null, 'SEMESTRE'], ['2026', 'x', null, '1'], [null, null, null, null], ['2025', null, 'y', '2']], null, 'A1', true);
        $ruta = sys_get_temp_dir() . '/snies_phpunit_mapa_' . uniqid('', true) . '.xlsx';
        (new Xlsx($libro))->save($ruta);

        try {
            $crudo = (new ExcelReader())->read($ruta);
            $datos = (new ExcelToDataAdapter())->adapt($crudo);
            $mapa = MapaColumnas::desdeHojasCrudas($crudo);

            self::assertSame([0, 2], array_keys($datos['H']), 'La fila vacía no rompe la numeración (índice + 2).');

            foreach ($datos['H'] as $indice => $fila) {
                $celda = $mapa->celda('H', 'SEMESTRE', $indice + 2);
                self::assertSame($fila['SEMESTRE'], (string) $hoja->getCell($celda)->getValue(), "Celda {$celda}");
            }

            self::assertSame('D4', $mapa->celda('H', 'SEMESTRE', 4));
        } finally {
            @unlink($ruta);
        }
    }
}
