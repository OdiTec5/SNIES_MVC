<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 4H.2 — verifica el comportamiento COMBINADO de CompletenessValidator
 * + FormatValidator según la obligatoriedad real de cada columna (matriz de
 * la sección 17/14 del sprint). CompletenessValidator no se modificó (ya
 * usaba correctamente `required`); el cambio real fue en FormatValidator
 * (ver FormatValidatorTest) — esta prueba fija el resultado END-TO-END que
 * un usuario realmente ve.
 */
class ObligatoriedadValidacionTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'HOJA',
                    'columns' => [
                        ['name' => 'OBLIGATORIO', 'type' => 'string', 'required' => true],
                        ['name' => 'OPCIONAL', 'type' => 'string', 'required' => false],
                    ],
                ],
            ],
        ];
    }

    private function motor(): PrevalidationEngine
    {
        return (new PrevalidationEngine())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator());
    }

    private function validar(mixed $valorObligatorio, mixed $valorOpcional): array
    {
        $resultado = $this->motor()->validate([
            'HOJA' => [['OBLIGATORIO' => $valorObligatorio, 'OPCIONAL' => $valorOpcional]],
        ], $this->definicion());

        return array_map(static fn ($e) => $e->code, $resultado->errors());
    }

    /** required=true, value="" → ERROR (completitud). */
    public function test_obligatorio_vacio_es_error(): void
    {
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], $this->validar('', 'x'));
    }

    /** required=true, value="   " → ERROR (completitud), sin duplicar con FORMAT_UNNECESSARY_SPACES. */
    public function test_obligatorio_con_solo_espacios_es_error_unico_de_completitud(): void
    {
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], $this->validar('   ', 'x'));
    }

    /** required=true, value="JUAN" → sin error de obligatoriedad. */
    public function test_obligatorio_con_valor_no_genera_error(): void
    {
        self::assertSame([], $this->validar('JUAN', 'x'));
    }

    /** required=false, value="" → SIN ERROR. */
    public function test_opcional_vacio_no_genera_error(): void
    {
        self::assertSame([], $this->validar('x', ''));
    }

    /** required=false, value="MARIA" → SIN ERROR. */
    public function test_opcional_con_valor_no_genera_error(): void
    {
        self::assertSame([], $this->validar('x', 'MARIA'));
    }

    /**
     * required=false, value="   " (caso real: SEGUNDO_NOMBRE de INSCRITO,
     * filas 3/6/20) → SIN ERROR. Antes de Sprint 4H.2 esto producía
     * FORMAT_UNNECESSARY_SPACES; era el falso positivo reportado.
     */
    public function test_opcional_con_solo_espacios_no_genera_error(): void
    {
        self::assertSame([], $this->validar('x', '   '));
    }

    /**
     * Sprint 4, regla 04 (cambio funcional autorizado): contenido real con
     * espacios ya no es un error de formato, ni en campos opcionales ni en
     * obligatorios. Antes estos casos esperaban FORMAT_UNNECESSARY_SPACES.
     */
    public function test_opcional_con_contenido_real_y_espacios_no_genera_error(): void
    {
        self::assertSame([], $this->validar('x', ' MARIA'));
    }

    public function test_obligatorio_con_contenido_real_y_espacios_no_genera_error(): void
    {
        self::assertSame([], $this->validar(' JUAN', 'x'));
    }

    /** Solo espacios Unicode (no separable, tabulación) cuenta como vacío. */
    public function test_espacios_unicode_cuentan_como_vacio(): void
    {
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], $this->validar("\u{00A0}\t ", 'x'));
        self::assertSame([], $this->validar('x', "\u{00A0}\u{3000}"));
    }
}
