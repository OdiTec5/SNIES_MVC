<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\PeriodoValidator;

/**
 * Pruebas del mecanismo GENÉRICO de `PeriodoValidator` (sprint de
 * generalización transversal de reglas de formato). Usa definiciones
 * SINTÉTICAS construidas solo para ejercitar la aplicabilidad declarativa
 * (`periodo_ref`), NO la plantilla oficial `Inscritos` — esta NO es una
 * plantilla real, es un fixture de prueba, igual que `DemoTemplate` ya
 * existente para otros validadores genéricos.
 *
 * No requiere MariaDB: `PeriodoValidator` recibe el periodo esperado por
 * constructor, no consulta la base de datos.
 */
class PeriodoValidatorTest extends TestCase
{
    private function validar(array $definicion, array $filas, ?int $anio, ?int $semestre): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new PeriodoValidator($anio, $semestre))->validate(
            ['HOJA' => $filas],
            $definicion,
            $resultado
        );

        return $resultado;
    }

    private function codigos(PrevalidationResult $resultado): array
    {
        return array_map(static fn ($e) => $e->code, $resultado->errors());
    }

    private function definicionConAnioYSemestre(): array
    {
        return [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'AÑO', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'anio'],
                    ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'semestre'],
                    ['name' => 'OTRO_CAMPO', 'type' => 'string', 'required' => false],
                ],
            ]],
        ];
    }

    /** 1/2. AÑO y SEMESTRE coinciden con el periodo seleccionado: sin errores. */
    public function test_anio_y_semestre_coincidentes_con_el_periodo_no_generan_error(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 2026, 'SEMESTRE' => 2, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertSame([], $this->codigos($resultado));
    }

    /** 2. SEMESTRE=1 también es válido cuando el periodo seleccionado es semestre 1. */
    public function test_semestre_uno_es_valido_cuando_el_periodo_es_semestre_uno(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 2026, 'SEMESTRE' => 1, 'OTRO_CAMPO' => 'x']],
            2026,
            1
        );

        self::assertSame([], $this->codigos($resultado));
    }

    /** 3. Un AÑO incompatible con el periodo genera el error identificando el campo. */
    public function test_anio_incompatible_con_el_periodo_genera_error_especifico(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 2025, 'SEMESTRE' => 2, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertSame(['PERIODO_ANIO_NO_CORRESPONDE'], $this->codigos($resultado));
        self::assertSame('AÑO', $resultado->errors()[0]->column);
    }

    /** 3. Un SEMESTRE incompatible con el periodo genera el error identificando el campo. */
    public function test_semestre_incompatible_con_el_periodo_genera_error_especifico(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 2026, 'SEMESTRE' => 1, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertSame(['PERIODO_SEMESTRE_NO_CORRESPONDE'], $this->codigos($resultado));
        self::assertSame('SEMESTRE', $resultado->errors()[0]->column);
    }

    /** 3 (combinado). AÑO y SEMESTRE incompatibles a la vez generan ambos errores. */
    public function test_anio_y_semestre_incompatibles_generan_ambos_errores(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 2020, 'SEMESTRE' => 1, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertCount(2, $this->codigos($resultado));
        self::assertContains('PERIODO_ANIO_NO_CORRESPONDE', $this->codigos($resultado));
        self::assertContains('PERIODO_SEMESTRE_NO_CORRESPONDE', $this->codigos($resultado));
    }

    /**
     * 4. Una plantilla SIN columna AÑO (ninguna columna declara
     * `periodo_ref => 'anio'`) no genera ningún error relacionado con año,
     * sin importar qué periodo se haya seleccionado. No se exige ni se
     * inventa la columna.
     */
    public function test_plantilla_sin_columna_anio_no_genera_error_de_anio(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'semestre'],
                ],
            ]],
        ];

        $resultado = $this->validar($definicion, [['SEMESTRE' => 2]], 2026, 2);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * 5. Una plantilla SIN columna SEMESTRE (análogo al caso anterior) no
     * genera ningún error relacionado con semestre.
     */
    public function test_plantilla_sin_columna_semestre_no_genera_error_de_semestre(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'AÑO', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'anio'],
                ],
            ]],
        ];

        $resultado = $this->validar($definicion, [['AÑO' => 2026]], 2026, 2);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * 5b. Una plantilla que NO declara `periodo_ref` en absoluto (ninguna
     * columna) tampoco genera ningún error de este validador — confirma
     * que la aplicabilidad depende exclusivamente de la configuración
     * declarativa, no del nombre de la hoja ni de ningún slug.
     */
    public function test_plantilla_sin_ninguna_columna_periodo_ref_no_genera_errores(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'CUALQUIER_CAMPO', 'type' => 'string', 'required' => false],
                ],
            ]],
        ];

        $resultado = $this->validar($definicion, [['CUALQUIER_CAMPO' => 'x']], 2026, 2);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * 6. Un campo con `periodo_ref` que además es OPCIONAL y llega vacío
     * no genera ningún error DE ESTE validador: no se convierte en
     * obligatorio solo por declarar `periodo_ref`. (La obligatoriedad
     * real, si existiera, es responsabilidad de CompletenessValidator,
     * que no se incluye en esta prueba porque no es lo que se audita
     * aquí.)
     */
    public function test_campo_opcional_con_periodo_ref_vacio_no_genera_error_de_periodo(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => '', 'SEMESTRE' => 2, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * Periodo desconocido (ambos valores null, p. ej. no se pudo resolver
     * el contexto de la carga): no se asume ninguna discrepancia.
     */
    public function test_periodo_desconocido_no_genera_ningun_error(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 1999, 'SEMESTRE' => 1, 'OTRO_CAMPO' => 'x']],
            null,
            null
        );

        self::assertSame([], $this->codigos($resultado));
    }

    /** Un valor no numérico (responsabilidad de FormatValidator) no se reporta aquí ni rompe la ejecución. */
    public function test_valor_no_numerico_no_genera_error_de_periodo_ni_rompe_la_validacion(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [['AÑO' => 'no-es-un-numero', 'SEMESTRE' => 2, 'OTRO_CAMPO' => 'x']],
            2026,
            2
        );

        self::assertSame([], $this->codigos($resultado));
    }
}
