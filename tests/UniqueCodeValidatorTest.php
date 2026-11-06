<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\UniqueCodeValidator;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar", Regla 1. Reproduce, con una definición mínima
 * construida a propósito, la estructura real auditada de "proyectos de
 * investigación": CODIGO_PROYECTO único en la hoja principal, repetible
 * como referencia en una hoja de relación — ver docblock de
 * `CodigosUnicosPorPlantilla`.
 */
class UniqueCodeValidatorTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'PROYECTOS_INVESTIGACION',
                    'columns' => [
                        ['name' => 'CODIGO_PROYECTO', 'unique_within_sheet' => true],
                        ['name' => 'NOMBRE_PROYECTO'],
                    ],
                ],
                [
                    'name' => 'PROY_INVEST_CENTRO',
                    'columns' => [
                        ['name' => 'CODIGO_PROYECTO'], // referencia repetible: SIN la clave unique_within_sheet
                        ['name' => 'CODIGO_CENTRO'],
                    ],
                ],
            ],
        ];
    }

    public function test_valor_repetido_en_columna_unica_se_reporta_una_vez_por_duplicado(): void
    {
        $data = [
            'PROYECTOS_INVESTIGACION' => [
                ['CODIGO_PROYECTO' => 'P-001', 'NOMBRE_PROYECTO' => 'Uno'],
                ['CODIGO_PROYECTO' => 'P-002', 'NOMBRE_PROYECTO' => 'Dos'],
                ['CODIGO_PROYECTO' => 'P-001', 'NOMBRE_PROYECTO' => 'Repetido'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame('DUPLICATE_UNIQUE_CODE', $error->code);
        self::assertSame('PROYECTOS_INVESTIGACION', $error->sheet);
        self::assertSame('CODIGO_PROYECTO', $error->column);
        self::assertSame(4, $error->row); // fila 2 del array (índice 2) + 2 = fila 4 de Excel
        self::assertStringContainsString('fila 2', $error->message); // referencia a la primera aparición (índice 0 -> excelRow 2)
    }

    public function test_el_mismo_codigo_repetido_como_referencia_en_otra_hoja_nunca_se_reporta(): void
    {
        $data = [
            'PROYECTOS_INVESTIGACION' => [
                ['CODIGO_PROYECTO' => 'P-001', 'NOMBRE_PROYECTO' => 'Uno'],
            ],
            // La misma plantilla real: CODIGO_PROYECTO se repite legítimamente
            // en la hoja de relación (una fila por centro vinculado).
            'PROY_INVEST_CENTRO' => [
                ['CODIGO_PROYECTO' => 'P-001', 'CODIGO_CENTRO' => 'C-01'],
                ['CODIGO_PROYECTO' => 'P-001', 'CODIGO_CENTRO' => 'C-02'],
                ['CODIGO_PROYECTO' => 'P-001', 'CODIGO_CENTRO' => 'C-03'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors(), 'CODIGO_PROYECTO en la hoja de relación no está declarado como único: nunca debe flaguearse.');
    }

    public function test_valores_vacios_nunca_se_consideran_duplicados(): void
    {
        $data = [
            'PROYECTOS_INVESTIGACION' => [
                ['CODIGO_PROYECTO' => '', 'NOMBRE_PROYECTO' => 'Uno'],
                ['CODIGO_PROYECTO' => null, 'NOMBRE_PROYECTO' => 'Dos'],
                ['CODIGO_PROYECTO' => '   ', 'NOMBRE_PROYECTO' => 'Tres'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    public function test_num_documento_nunca_se_valida_como_unico_aunque_se_repita(): void
    {
        $definicion = [
            'sheets' => [
                [
                    'name' => 'PROY_INVESTIGAD_INTERNOS_IES',
                    'columns' => [
                        ['name' => 'CODIGO_PROYECTO', 'unique_within_sheet' => true],
                        ['name' => 'NUM_DOCUMENTO'], // nunca declarado único: un investigador participa en varios proyectos
                    ],
                ],
            ],
        ];

        $data = [
            'PROY_INVESTIGAD_INTERNOS_IES' => [
                ['CODIGO_PROYECTO' => 'P-001', 'NUM_DOCUMENTO' => '12345'],
                ['CODIGO_PROYECTO' => 'P-002', 'NUM_DOCUMENTO' => '12345'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $definicion, $resultado);

        self::assertCount(0, $resultado->errors());
    }

    public function test_valores_con_espacios_al_margen_se_comparan_recortados(): void
    {
        $data = [
            'PROYECTOS_INVESTIGACION' => [
                ['CODIGO_PROYECTO' => 'P-001', 'NOMBRE_PROYECTO' => 'Uno'],
                ['CODIGO_PROYECTO' => ' P-001', 'NOMBRE_PROYECTO' => 'Dos'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame(' P-001', $resultado->errors()[0]->value, 'El valor reportado debe ser el original, sin recortar.');
    }

    public function test_codigo_unidad_organizacional_jamas_declarado_unico_no_se_reporta(): void
    {
        // CodigosUnicosPorPlantilla nunca incluye CODIGO_UNIDAD_ORGANIZACIONAL
        // (ver su docblock); esta prueba fija ese comportamiento a nivel del
        // validador genérico: sin la clave, da igual cuántas veces se repita.
        $definicion = [
            'sheets' => [
                [
                    'name' => 'ACTIVIDAD_BIENESTAR',
                    'columns' => [
                        ['name' => 'CODIGO_UNIDAD_ORGANIZACIONAL'],
                        ['name' => 'CODIGO_ACTIVIDAD', 'unique_within_sheet' => true],
                    ],
                ],
            ],
        ];

        $data = [
            'ACTIVIDAD_BIENESTAR' => [
                ['CODIGO_UNIDAD_ORGANIZACIONAL' => 'U-1', 'CODIGO_ACTIVIDAD' => 'A-1'],
                ['CODIGO_UNIDAD_ORGANIZACIONAL' => 'U-1', 'CODIGO_ACTIVIDAD' => 'A-2'],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new UniqueCodeValidator())->validate($data, $definicion, $resultado);

        self::assertCount(0, $resultado->errors());
    }
}
