<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\StrictStructureValidator;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar", Regla 2. A diferencia de `StructureValidator`
 * (lo que falta), esta clase detecta lo que SOBRA respecto a la definición
 * oficial efectiva.
 */
class StrictStructureValidatorTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'DATOS',
                    'columns' => [
                        ['name' => 'CODIGO'],
                        ['name' => 'NOMBRE'],
                    ],
                ],
                // "INFO" declarada opcional, sin columnas obligatorias —
                // igual que AutoDefinicionService la genera siempre (ver su
                // docblock): nunca debe rechazarse solo por existir.
                [
                    'name' => 'INFO',
                    'columns' => [
                        ['name' => 'Información de Control. No editar, mover o eliminar esta hoja.'],
                    ],
                ],
            ],
        ];
    }

    public function test_hoja_no_declarada_se_reporta(): void
    {
        $data = [
            'DATOS' => [['CODIGO' => 'X', 'NOMBRE' => 'Y']],
            'HOJA_AJENA' => [['A' => 1]],
        ];

        $resultado = new PrevalidationResult();
        (new StrictStructureValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        self::assertSame('STRUCTURE_UNEXPECTED_SHEET', $resultado->errors()[0]->code);
        self::assertSame('HOJA_AJENA', $resultado->errors()[0]->sheet);
    }

    public function test_columna_no_declarada_se_reporta_con_su_letra_real(): void
    {
        $data = [
            'DATOS' => [['CODIGO' => 'X', 'NOMBRE' => 'Y', 'EXTRA_NO_OFICIAL' => 'Z']],
        ];

        $resultado = new PrevalidationResult();
        (new StrictStructureValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(1, $resultado->errors());
        $error = $resultado->errors()[0];
        self::assertSame('STRUCTURE_UNEXPECTED_COLUMN', $error->code);
        self::assertSame('EXTRA_NO_OFICIAL', $error->column);
        self::assertSame('C1', $error->cell); // 3ra columna (índice 2) -> letra C
    }

    public function test_hoja_de_control_info_declarada_nunca_se_rechaza(): void
    {
        $data = [
            'DATOS' => [['CODIGO' => 'X', 'NOMBRE' => 'Y']],
            'INFO' => [], // AutoDefinicionService nunca tiene filas de datos reales aquí
        ];

        $resultado = new PrevalidationResult();
        (new StrictStructureValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    public function test_estructura_exactamente_igual_a_la_oficial_no_reporta_nada(): void
    {
        $data = [
            'DATOS' => [['CODIGO' => 'X', 'NOMBRE' => 'Y']],
        ];

        $resultado = new PrevalidationResult();
        (new StrictStructureValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors());
    }

    public function test_hoja_faltante_no_se_reporta_aqui_es_responsabilidad_de_structurevalidator(): void
    {
        $data = []; // ninguna hoja presente en absoluto

        $resultado = new PrevalidationResult();
        (new StrictStructureValidator())->validate($data, $this->definicion(), $resultado);

        self::assertCount(0, $resultado->errors(), 'Lo que falta es responsabilidad de StructureValidator, no de esta regla.');
    }
}
