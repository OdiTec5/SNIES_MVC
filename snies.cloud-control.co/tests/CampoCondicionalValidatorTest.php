<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CampoCondicionalValidator;

/**
 * Sprint 3B — consistencia condicional (`empty_when`). Sin BD.
 */
class CampoCondicionalValidatorTest extends TestCase
{
    private function definicion(): array
    {
        return ['sheets' => [[
            'name' => 'HOJA',
            'columns' => [
                ['name' => 'MOVILIDAD_POR_CONVENIO', 'required' => true],
                [
                    'name' => 'CODIGO_CONVENIO',
                    'required' => true,
                    'required_when' => ['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['S']],
                    'empty_when' => ['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['N']],
                ],
            ],
        ]]];
    }

    private function resultado(array $filas, string $hoja = 'HOJA'): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new CampoCondicionalValidator())->validate([$hoja => $filas], $this->definicion(), $resultado);

        return $resultado;
    }

    private function codigos(array $filas): array
    {
        return array_map(static fn ($e) => $e->code, $this->resultado($filas)->errors());
    }

    public function test_n_con_codigo_genera_error_de_consistencia_con_ubicacion_y_valor(): void
    {
        $errores = $this->resultado([['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'CONV001']])->errors();

        self::assertCount(1, $errores);
        self::assertSame('CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY', $errores[0]->code);
        self::assertSame('consistencia', $errores[0]->category);
        self::assertSame('HOJA', $errores[0]->sheet);
        self::assertSame(2, $errores[0]->row);
        self::assertSame('CODIGO_CONVENIO', $errores[0]->column);
        self::assertSame('CONV001', $errores[0]->value);
        self::assertNull($errores[0]->cell, 'Sin certeza de la posición física no se informa celda.');
        self::assertSame(
            'El campo CODIGO_CONVENIO debe estar vacío cuando MOVILIDAD_POR_CONVENIO es N (valor encontrado: CONV001).',
            $errores[0]->message
        );
    }

    public function test_n_con_codigo_cero_es_un_valor_informado(): void
    {
        self::assertSame(['CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY'], $this->codigos([['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => '0']]));
        self::assertSame(['CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY'], $this->codigos([['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 0]]));
    }

    public function test_casos_sin_error_de_consistencia(): void
    {
        foreach ([
            ['N', ''], ['N', null], ['N', '  '], ['S', 'CONV001'], ['S', ''],
            ['n', 'CONV001'], ['X', 'CONV001'], ['', 'CONV001'],
        ] as [$movilidad, $codigo]) {
            self::assertSame(
                [],
                $this->codigos([['MOVILIDAD_POR_CONVENIO' => $movilidad, 'CODIGO_CONVENIO' => $codigo]]),
                "Movilidad '{$movilidad}' con código " . var_export($codigo, true)
            );
        }
    }

    public function test_filas_consecutivas_se_evaluan_por_separado_con_numero_real(): void
    {
        $filas = [
            0 => ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'A'],
            1 => ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => 'B'],
            4 => ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'C'],
        ];

        self::assertSame([2, 6], array_map(static fn ($e) => $e->row, $this->resultado($filas)->errors()));
    }

    public function test_columna_ausente_u_hoja_ausente_no_se_evaluan(): void
    {
        self::assertSame([], $this->codigos([['MOVILIDAD_POR_CONVENIO' => 'N']]));
        self::assertSame([], $this->resultado([['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'A']], 'OTRA')->errors());
    }

    // ===================== Sprint 3D: coordenadas =====================

    public function test_con_mapa_el_error_lleva_la_celda_fisica_real(): void
    {
        // A=MOVILIDAD, B y C sin encabezado, D=CODIGO_CONVENIO.
        $mapa = MapaColumnas::desdeHojasCrudas(['HOJA' => ['headers' => ['MOVILIDAD_POR_CONVENIO', null, '', 'CODIGO_CONVENIO'], 'rows' => []]]);
        $resultado = new PrevalidationResult();
        (new CampoCondicionalValidator($mapa))->validate(
            ['HOJA' => [2 => ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'CONV001']]],
            $this->definicion(),
            $resultado
        );

        self::assertSame([4, 'D4'], [$resultado->errors()[0]->row, $resultado->errors()[0]->cell]);
    }

    public function test_con_mapa_ambiguo_no_se_inventa_celda(): void
    {
        $mapa = MapaColumnas::desdeHojasCrudas(['OTRA_HOJA' => ['headers' => ['CODIGO_CONVENIO'], 'rows' => []]]);
        $resultado = new PrevalidationResult();
        (new CampoCondicionalValidator($mapa))->validate(
            ['HOJA' => [['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'X']]],
            $this->definicion(),
            $resultado
        );

        self::assertSame('CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY', $resultado->errors()[0]->code);
        self::assertNull($resultado->errors()[0]->cell, 'Hoja no presente en el mapa: sin coordenada.');
    }

    public function test_definicion_sin_empty_when_no_genera_nada(): void
    {
        $resultado = new PrevalidationResult();
        (new CampoCondicionalValidator())->validate(
            ['HOJA' => [['A' => 'N', 'B' => 'x']]],
            ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'A'], ['name' => 'B', 'required' => true]]]]],
            $resultado
        );

        self::assertSame([], $resultado->errors());
    }
}
