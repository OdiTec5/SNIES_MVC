<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 4K — corrige FT-04 (fechas). `FormatValidator::isDate()` ya no usa
 * `strtotime()` (que interpreta fechas ambiguas como mm/dd/aaaa,
 * invirtiendo día y mes en silencio — ver auditoría Sprint 4J) sino
 * `DateTime::createFromFormat()` con formatos explícitos dd/mm/aaaa y
 * dd-mm-aaaa, más una verificación estricta de formato y de
 * `getLastErrors()` para detectar fechas inexistentes que PHP normaliza
 * en silencio (p. ej. "31/02/1995" -> 1995-03-03 sin devolver `false`).
 */
class FormatValidatorFechaTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'HOJA',
                    'columns' => [
                        ['name' => 'FECHA', 'type' => 'date', 'required' => true],
                    ],
                ],
            ],
        ];
    }

    private function validar(mixed $valor): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['HOJA' => [['FECHA' => $valor]]], $this->definicion(), $resultado);

        return $resultado;
    }

    private function sinErrorDeFormato(PrevalidationResult $resultado): bool
    {
        foreach ($resultado->errors() as $error) {
            if ($error->code === 'FORMAT_INVALID_TYPE') {
                return false;
            }
        }

        return true;
    }

    /** Caso 1: fecha válida dd/mm/aaaa. */
    public function test_fecha_valida_con_barra(): void
    {
        self::assertTrue($this->sinErrorDeFormato($this->validar('15/03/1995')));
    }

    /** Caso 2: fecha válida dd-mm-aaaa. */
    public function test_fecha_valida_con_guion(): void
    {
        self::assertTrue($this->sinErrorDeFormato($this->validar('15-03-1995')));
    }

    /**
     * Caso 3: día y mes ambiguos (ambos ≤ 12) — demuestra que NO se
     * invierten. "03/02/1995" debe interpretarse como 3 de febrero, no
     * como el 2 de marzo que producía la implementación anterior con
     * strtotime().
     */
    public function test_dia_y_mes_ambiguos_no_se_invierten(): void
    {
        self::assertTrue($this->sinErrorDeFormato($this->validar('03/02/1995')));

        // Verificación directa de la interpretación, no solo de que "pase".
        $fecha = \DateTime::createFromFormat('!d/m/Y', '03/02/1995');
        self::assertSame('1995-02-03', $fecha->format('Y-m-d'));
    }

    /** Caso 4: día inexistente (31 de febrero no existe). */
    public function test_dia_inexistente_es_invalida(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('31/02/1995')));
    }

    /** Caso 5: mes fuera de rango (13). */
    public function test_mes_fuera_de_rango_es_invalida(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('15/13/1995')));
    }

    /** Caso 6: año bisiesto, 29 de febrero válido. */
    public function test_29_febrero_en_anio_bisiesto_es_valida(): void
    {
        self::assertTrue($this->sinErrorDeFormato($this->validar('29/02/2024')));
    }

    /** Caso 7: año NO bisiesto, 29 de febrero inválido. */
    public function test_29_febrero_en_anio_no_bisiesto_es_invalida(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('29/02/2023')));
    }

    /** Caso 8: texto adicional después de la fecha. */
    public function test_fecha_con_texto_adicional_es_invalida(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('15/03/1995 extra')));
    }

    /** Caso 9: formato no autorizado (ISO aaaa/mm/dd). */
    public function test_formato_no_autorizado_es_invalida(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('1995/03/15')));
    }

    /**
     * Hallazgo adicional de esta auditoría (no listado explícitamente en
     * el sprint, pero cubierto por "no aceptar interpretaciones
     * ambiguas"): un año de 2 dígitos se aceptaba en silencio como año de
     * 2 dígitos literal ("15/03/95" -> año 95, no 1995), sin ningún
     * warning de DateTime. También un día/mes de un solo dígito sin cero
     * a la izquierda, que no es literalmente "dd/mm/aaaa".
     */
    public function test_anio_de_dos_digitos_es_invalido(): void
    {
        self::assertFalse($this->sinErrorDeFormato($this->validar('15/03/95')));
    }

    /** INC-009 (sustituye la exigencia de dos dígitos): día y mes con uno o dos dígitos; nunca tres. */
    public function test_dia_o_mes_de_un_solo_digito_es_valido_y_tres_digitos_no(): void
    {
        self::assertTrue($this->sinErrorDeFormato($this->validar('5/3/1995')));
        self::assertFalse($this->sinErrorDeFormato($this->validar('005/3/1995')));
        self::assertFalse($this->sinErrorDeFormato($this->validar('5/003/1995')));
    }

    /**
     * Caso 10: campo vacío respeta la lógica existente de obligatoriedad
     * (CompletenessValidator) y NO genera, además, un error de formato
     * duplicado — mismo criterio ya usado para espacios (Sprint 4H.2).
     */
    public function test_campo_fecha_obligatorio_vacio_no_duplica_error(): void
    {
        $resultado = new PrevalidationResult();
        $motor = (new PrevalidationEngine())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator());

        $resultado = $motor->validate(['HOJA' => [['FECHA' => '']]], $this->definicion(), $resultado);

        $codigos = array_map(static fn ($e) => $e->code, $resultado->errors());

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], $codigos);
    }

    /** Caso 11 (regresión): los demás tipos de dato no se ven afectados. */
    public function test_regresion_tipos_string_integer_decimal_sin_cambios(): void
    {
        $definicion = [
            'sheets' => [
                [
                    'name' => 'HOJA',
                    'columns' => [
                        ['name' => 'TEXTO', 'type' => 'string'],
                        ['name' => 'ENTERO', 'type' => 'integer'],
                        ['name' => 'DECIMAL', 'type' => 'decimal'],
                    ],
                ],
            ],
        ];

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['HOJA' => [['TEXTO' => 'abc', 'ENTERO' => 10, 'DECIMAL' => 10.5]]],
            $definicion,
            $resultado
        );

        self::assertSame(0, $resultado->totalErrors());

        $resultadoInvalido = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['HOJA' => [['TEXTO' => 'abc', 'ENTERO' => 'no-es-entero', 'DECIMAL' => 10.5]]],
            $definicion,
            $resultadoInvalido
        );

        self::assertSame(1, $resultadoInvalido->totalErrors());
        self::assertSame('FORMAT_INVALID_TYPE', $resultadoInvalido->errors()[0]->code);
        self::assertSame('ENTERO', $resultadoInvalido->errors()[0]->column);
    }
}
