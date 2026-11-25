<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\MapaColumnas;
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
     * el contexto de la carga): no se asume ninguna discrepancia, pero
     * (Sprint 3B, requisito 4.1) la regla tampoco se omite en silencio —
     * un único error de contexto por hoja y campo informado.
     */
    public function test_periodo_desconocido_no_inventa_discrepancias_pero_informa_la_falta_de_contexto(): void
    {
        $resultado = $this->validar(
            $this->definicionConAnioYSemestre(),
            [
                ['AÑO' => 1999, 'SEMESTRE' => 1, 'OTRO_CAMPO' => 'x'],
                ['AÑO' => 2026, 'SEMESTRE' => 2, 'OTRO_CAMPO' => 'y'],
            ],
            null,
            null
        );

        self::assertSame(['PERIODO_CONTEXTO_NO_DISPONIBLE', 'PERIODO_CONTEXTO_NO_DISPONIBLE'], $this->codigos($resultado));
        self::assertSame(['AÑO', 'SEMESTRE'], array_map(static fn ($e) => $e->column, $resultado->errors()));
    }

    /** Sin contexto pero sin valores informados: no hay nada que validar. */
    public function test_periodo_desconocido_con_campos_vacios_no_genera_errores(): void
    {
        $resultado = $this->validar($this->definicionConAnioYSemestre(), [['AÑO' => '', 'SEMESTRE' => null]], null, null);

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

    // ===================== Sprint 3B: formato y correspondencia (requisito 4.3) =====================

    /** Definición como la que genera AutoDefinicionService + ReglasNegocioDefinicion: texto, sin `type`. */
    private function definicionAutomatica(bool $anioObligatorio = false): array
    {
        return [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'AÑO', 'required' => $anioObligatorio, 'read_as' => 'text', 'periodo_ref' => 'anio'],
                    ['name' => 'SEMESTRE', 'required' => false, 'read_as' => 'text', 'periodo_ref' => 'semestre'],
                ],
            ]],
        ];
    }

    public static function casosPeriodo20261(): array
    {
        return [
            'año y semestre correctos' => ['2026', '1', []],
            'año incorrecto' => ['2025', '1', ['PERIODO_ANIO_NO_CORRESPONDE']],
            'semestre incorrecto' => ['2026', '2', ['PERIODO_SEMESTRE_NO_CORRESPONDE']],
            'ambos incorrectos' => ['2025', '2', ['PERIODO_ANIO_NO_CORRESPONDE', 'PERIODO_SEMESTRE_NO_CORRESPONDE']],
            'semestre 0' => ['2026', '0', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre 3' => ['2026', '3', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre 01' => ['2026', '01', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre decimal 1.0' => ['2026', '1.0', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre decimal 1.5' => ['2026', '1.5', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre alfabético' => ['2026', 'A', ['PERIODO_SEMESTRE_INVALIDO']],
            'semestre negativo' => ['2026', '-1', ['PERIODO_SEMESTRE_INVALIDO']],
            'año 2026.00' => ['2026.00', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año 2,026' => ['2,026', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año 2026,0' => ['2026,0', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año 2026.5' => ['2026.5', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año ABC' => ['ABC', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año negativo' => ['-2026', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año con signo +' => ['+2026', '1', ['PERIODO_ANIO_NO_ENTERO']],
            'año y semestre enteros nativos' => [2026, 1, []],
            'año float nativo' => [2026.0, '1', ['PERIODO_ANIO_NO_ENTERO']],
            'espacios, tratamiento existente' => [' 2026 ', ' 1', []],
            'año con espacios e incorrecto' => [' 2025', '1', ['PERIODO_ANIO_NO_CORRESPONDE']],
            'formato inválido en ambos' => ['20X6', '9', ['PERIODO_ANIO_NO_ENTERO', 'PERIODO_SEMESTRE_INVALIDO']],
        ];
    }

    /** @param list<string> $esperados */
    #[DataProvider('casosPeriodo20261')]
    public function test_formato_y_correspondencia_con_el_periodo_2026_1(mixed $anio, mixed $semestre, array $esperados): void
    {
        $resultado = $this->validar($this->definicionAutomatica(), [['AÑO' => $anio, 'SEMESTRE' => $semestre]], 2026, 1);

        self::assertSame($esperados, $this->codigos($resultado));
    }

    public function test_formato_invalido_se_clasifica_como_formato_y_no_se_compara(): void
    {
        $resultado = $this->validar($this->definicionAutomatica(), [['AÑO' => '2025.0', 'SEMESTRE' => '3']], 2026, 1);
        $errores = $resultado->errors();

        self::assertCount(2, $errores, 'Un único error por valor: el de formato, sin comparación engañosa.');
        self::assertSame(['formato', 'formato'], [$errores[0]->category, $errores[1]->category]);
        self::assertSame('El año informado en AÑO (2025.0) no es válido: debe contener únicamente dígitos.', $errores[0]->message);
        self::assertSame('El semestre informado en SEMESTRE (3) no es válido: debe ser 1 o 2.', $errores[1]->message);
    }

    public function test_error_de_correspondencia_indica_valor_encontrado_esperado_y_ubicacion(): void
    {
        $resultado = $this->validar($this->definicionAutomatica(), [4 => ['AÑO' => '2025', 'SEMESTRE' => '1']], 2026, 1);
        $error = $resultado->errors()[0];

        self::assertSame('periodo', $error->category);
        self::assertSame(['HOJA', 6, 'AÑO', '2025'], [$error->sheet, $error->row, $error->column, $error->value]);
        self::assertSame(
            'El año informado (2025) no corresponde al año del periodo seleccionado para esta carga (2026).',
            $error->message
        );
    }

    public function test_campo_obligatorio_vacio_no_genera_error_de_periodo(): void
    {
        // El error de completitud lo emite CompletenessValidator, no este validador.
        $resultado = $this->validar($this->definicionAutomatica(true), [['AÑO' => '', 'SEMESTRE' => '  ']], 2026, 1);

        self::assertSame([], $this->codigos($resultado));
    }

    public function test_dos_cargas_con_periodos_distintos_se_validan_cada_una_contra_el_suyo(): void
    {
        $fila = [['AÑO' => '2026', 'SEMESTRE' => '2']];

        self::assertSame(['PERIODO_SEMESTRE_NO_CORRESPONDE'], $this->codigos($this->validar($this->definicionAutomatica(), $fila, 2026, 1)));
        self::assertSame([], $this->codigos($this->validar($this->definicionAutomatica(), $fila, 2026, 2)));
    }

    // ===================== Sprint 3D: coordenadas =====================

    public function test_con_mapa_los_errores_por_fila_llevan_la_celda_fisica_y_el_de_contexto_no(): void
    {
        // A=OTRO, B sin encabezado, C=AÑO, D sin encabezado, E=SEMESTRE.
        $mapa = MapaColumnas::desdeHojasCrudas(['HOJA' => ['headers' => ['OTRO', null, 'AÑO', '', 'SEMESTRE'], 'rows' => []]]);
        $filas = [0 => ['AÑO' => '2025', 'SEMESTRE' => '2'], 2 => ['AÑO' => '20X6', 'SEMESTRE' => '3']];

        $resultado = new PrevalidationResult();
        (new PeriodoValidator(2026, 1, $mapa))->validate(['HOJA' => $filas], $this->definicionAutomatica(), $resultado);

        self::assertSame([
            ['PERIODO_ANIO_NO_CORRESPONDE', 2, 'C2'],
            ['PERIODO_SEMESTRE_NO_CORRESPONDE', 2, 'E2'],
            ['PERIODO_ANIO_NO_ENTERO', 4, 'C4'],
            ['PERIODO_SEMESTRE_INVALIDO', 4, 'E4'],
        ], array_map(static fn ($e) => [$e->code, $e->row, $e->cell], $resultado->errors()));

        $sinContexto = new PrevalidationResult();
        (new PeriodoValidator(null, null, $mapa))->validate(['HOJA' => $filas], $this->definicionAutomatica(), $sinContexto);

        foreach ($sinContexto->errors() as $error) {
            self::assertSame('PERIODO_CONTEXTO_NO_DISPONIBLE', $error->code);
            self::assertNull($error->row);
            self::assertNull($error->cell, 'El error de contexto no representa una fila concreta.');
        }
    }

    public function test_sin_mapa_los_errores_de_periodo_no_llevan_celda(): void
    {
        $resultado = $this->validar($this->definicionAutomatica(), [['AÑO' => '2025', 'SEMESTRE' => '1']], 2026, 1);

        self::assertNull($resultado->errors()[0]->cell);
    }

    /**
     * Columna curada con `type => integer` (relacion, inscritos): cuando el
     * valor no supera ese tipo, FormatValidator ya emite FORMAT_INVALID_TYPE;
     * aquí no se duplica el error ni se compara.
     */
    public function test_columna_curada_entera_no_duplica_el_error_de_tipo(): void
    {
        foreach (['2026.00', '2,026', 'ABC', '01'] as $valor) {
            $resultado = $this->validar($this->definicionConAnioYSemestre(), [['AÑO' => $valor, 'SEMESTRE' => $valor]], 2026, 1);
            self::assertSame([], $this->codigos($resultado), "Valor {$valor}");
        }

        // Supera el tipo entero, pero no la regla del periodo: sí se reporta aquí (una sola vez).
        $resultado = $this->validar($this->definicionConAnioYSemestre(), [['AÑO' => '-2026', 'SEMESTRE' => '3']], 2026, 1);
        self::assertSame(['PERIODO_ANIO_NO_ENTERO', 'PERIODO_SEMESTRE_INVALIDO'], $this->codigos($resultado));
    }
}
