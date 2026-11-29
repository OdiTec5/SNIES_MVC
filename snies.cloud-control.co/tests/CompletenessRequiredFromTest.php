<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 6.2 — `required_from`: obligatoriedad desde un periodo de reporte,
 * evaluada contra el periodo de la carga. Sin BD.
 */
class CompletenessRequiredFromTest extends TestCase
{
    private function definicion(array $desde): array
    {
        return ['sheets' => [[
            'name' => 'HOJA',
            'columns' => [
                ['name' => 'FIJO', 'required' => true],
                ['name' => 'DESDE', 'required' => false, 'condicional_documental' => 'A', 'required_from' => $desde, 'max_length' => 1],
                ['name' => 'CONDICIONAL', 'required' => false, 'condicional_documental' => 'B', 'max_length' => 3, 'type' => 'integer'],
            ],
        ]]];
    }

    /** @return list<string> "CODIGO|fila|columna" */
    private function errores(?int $anio, ?int $semestre, array $fila, array $desde = ['anio' => 2022, 'semestre' => 1], bool $conFormato = false): array
    {
        $resultado = new PrevalidationResult();
        (new CompletenessValidator(null, $anio, $semestre))->validate(['HOJA' => [$fila]], $this->definicion($desde), $resultado);

        if ($conFormato) {
            (new FormatValidator())->validate(['HOJA' => [$fila]], $this->definicion($desde), $resultado);
        }

        return array_map(static fn ($e) => "{$e->code}|{$e->row}|{$e->column}", $resultado->errors());
    }

    private function fila(?string $desde, ?string $condicional = null): array
    {
        return ['FIJO' => 'x', 'DESDE' => $desde, 'CONDICIONAL' => $condicional];
    }

    public function test_antes_del_periodo_de_inicio_el_vacio_no_es_error(): void
    {
        self::assertSame([], $this->errores(2021, 2, $this->fila('')));
        self::assertSame([], $this->errores(2021, 1, $this->fila(null)));
    }

    public function test_en_el_periodo_de_inicio_el_vacio_es_error_con_mensaje_del_periodo(): void
    {
        $resultado = new PrevalidationResult();
        (new CompletenessValidator(null, 2022, 1))->validate(['HOJA' => [$this->fila('  ')]], $this->definicion(['anio' => 2022, 'semestre' => 1]), $resultado);

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|DESDE'], array_map(static fn ($e) => "{$e->code}|{$e->row}|{$e->column}", $resultado->errors()));
        self::assertSame('El campo DESDE es obligatorio a partir del periodo 2022-1 y está vacío.', $resultado->errors()[0]->message);
    }

    public function test_despues_del_periodo_de_inicio_el_vacio_es_error(): void
    {
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|DESDE'], $this->errores(2022, 2, $this->fila('')));
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|DESDE'], $this->errores(2026, 1, $this->fila('')));
    }

    /** Inicio en segundo semestre (1337 ID_ESTRATO, 2021-2): el cambio de año también cuenta. */
    public function test_inicio_en_segundo_semestre_y_cambio_de_anio(): void
    {
        $desde = ['anio' => 2021, 'semestre' => 2];

        self::assertSame([], $this->errores(2021, 1, $this->fila(''), $desde));
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|DESDE'], $this->errores(2021, 2, $this->fila(''), $desde));
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|DESDE'], $this->errores(2022, 1, $this->fila(''), $desde));
        self::assertSame([], $this->errores(2020, 2, $this->fila(''), $desde));
    }

    public function test_valor_informado_nunca_es_error_de_completitud(): void
    {
        self::assertSame([], $this->errores(2026, 1, $this->fila('3')));
        self::assertSame([], $this->errores(2021, 1, $this->fila('3')));
    }

    /** Sin periodo de carga no se supone ninguno (ni la fecha del servidor): no se exige. */
    public function test_sin_periodo_de_carga_no_se_exige(): void
    {
        self::assertSame([], $this->errores(null, null, $this->fila('')));
        self::assertSame([], $this->errores(2026, null, $this->fila('')));
    }

    public function test_la_obligatoriedad_absoluta_sigue_igual(): void
    {
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|2|FIJO'], $this->errores(2021, 1, ['FIJO' => '', 'DESDE' => null, 'CONDICIONAL' => null]));
    }

    /** `required_when` (reglas R0x) prevalece si una columna tuviera ambas claves. */
    public function test_required_when_prevalece_sobre_required_from(): void
    {
        $definicion = ['sheets' => [['name' => 'HOJA', 'columns' => [
            ['name' => 'CONTROL', 'required' => false],
            ['name' => 'X', 'required' => false, 'required_when' => ['column' => 'CONTROL', 'in' => ['S']], 'required_from' => ['anio' => 2022, 'semestre' => 1]],
        ]]]];
        $resultado = new PrevalidationResult();
        (new CompletenessValidator(null, 2026, 1))->validate(['HOJA' => [['CONTROL' => 'N', 'X' => '']]], $definicion, $resultado);

        self::assertSame([], $resultado->errors());
    }

    /** Independencia: la columna condicional vacía no da error; diligenciada conserva tipo y longitud. */
    public function test_condicional_conserva_formato_y_longitud_cuando_esta_diligenciada(): void
    {
        self::assertSame([], $this->errores(2026, 1, $this->fila('1', ''), conFormato: true));
        self::assertSame(['FORMAT_INVALID_TYPE|2|CONDICIONAL'], $this->errores(2026, 1, $this->fila('1', 'AB'), conFormato: true));
        self::assertSame(['FORMAT_MAX_LENGTH|2|CONDICIONAL'], $this->errores(2026, 1, $this->fila('1', '1234'), conFormato: true));
        self::assertSame(['FORMAT_MAX_LENGTH|2|DESDE'], $this->errores(2026, 1, $this->fila('12'), conFormato: true));
    }
}
