<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 4L — FT-02 (`type: 'alphabetic'`) y FT-03 (`type: 'digits'`),
 * ambos NUEVOS y separados de los tipos `string`/`integer` existentes
 * (ver docblocks de `FormatValidator::esAlfabetico()`/`esSoloDigitos()`
 * para la justificación de por qué no se reutilizó `integer`).
 */
class FormatValidatorAlfaNumericoTest extends TestCase
{
    private function validar(array $columnDefinition, mixed $valor): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['HOJA' => [[$columnDefinition['name'] => $valor]]],
            ['sheets' => [['name' => 'HOJA', 'columns' => [$columnDefinition]]]],
            $resultado
        );

        return $resultado;
    }

    private function tieneErrorDeTipo(PrevalidationResult $resultado): bool
    {
        foreach ($resultado->errors() as $error) {
            if ($error->code === 'FORMAT_INVALID_TYPE') {
                return true;
            }
        }

        return false;
    }

    // ===================== FT-02 — alphabetic =====================

    private function campoAlfabetico(bool $espacios = false, bool $guiones = false): array
    {
        $def = ['name' => 'NOMBRE', 'type' => 'alphabetic'];

        if ($espacios) {
            $def['allow_spaces'] = true;
        }

        if ($guiones) {
            $def['allow_hyphens'] = true;
        }

        return $def;
    }

    public function test_letras_simples_son_validas(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'JUAN')));
    }

    public function test_nombre_con_tildes_es_valido(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'ÁÉÍÓÚ')));
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(espacios: true), 'JOSÉ ANDRÉS')));
    }

    public function test_ene_mayuscula_y_minuscula_son_validas(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'NUÑEZ')));
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'ñoño')));
    }

    public function test_texto_con_numeros_es_rechazado(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'JUAN3')));
    }

    public function test_puntuacion_no_autorizada_es_rechazada(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'JUAN.')));
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), "O'BRIEN")));
    }

    public function test_espacios_no_autorizados_son_rechazados(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'JUAN PEREZ')));
    }

    public function test_espacios_autorizados_son_aceptados(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(espacios: true), 'JUAN PEREZ')));
    }

    public function test_guiones_no_autorizados_son_rechazados(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(), 'MARIA-JOSE')));
    }

    public function test_guiones_autorizados_son_aceptados(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoAlfabetico(guiones: true), 'MARIA-JOSE')));
    }

    public function test_campo_alfabetico_vacio_no_duplica_error_de_completitud(): void
    {
        $resultado = (new PrevalidationEngine())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator())
            ->validate(
                ['HOJA' => [['NOMBRE' => '']]],
                ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'NOMBRE', 'type' => 'alphabetic', 'required' => true]]]]],
                new PrevalidationResult()
            );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
    }

    // ===================== FT-03 — digits =====================

    private function campoDigitos(): array
    {
        return ['name' => 'CODIGO', 'type' => 'digits'];
    }

    public function test_digitos_validos(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '123')));
    }

    /**
     * No solo debe ser "válido": la regex debe aceptar la cadena exacta
     * con sus ceros iniciales (distinta de "123"), confirmando que no hay
     * ninguna normalización/cast a entero antes de validar.
     */
    public function test_ceros_iniciales_en_texto_se_preservan_y_son_validos(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '00123')));
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '0')));
        self::assertFalse($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '000')));
    }

    public function test_decimal_es_rechazado(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '12.3')));
    }

    public function test_coma_es_rechazada(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '1,000')));
    }

    public function test_signo_negativo_es_rechazado(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '-123')));
    }

    public function test_letras_son_rechazadas(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '12A')));
    }

    public function test_espacios_internos_son_rechazados(): void
    {
        self::assertTrue($this->tieneErrorDeTipo($this->validar($this->campoDigitos(), '12 3')));
    }

    public function test_valor_vacio_no_duplica_error_de_obligatoriedad(): void
    {
        $resultado = (new PrevalidationEngine())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator())
            ->validate(
                ['HOJA' => [['CODIGO' => '']]],
                ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'CODIGO', 'type' => 'digits', 'required' => true]]]]],
                new PrevalidationResult()
            );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
    }

    // ===================== Regresión de tipos existentes =====================

    public function test_regresion_string_integer_decimal_date_sin_cambios(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'TEXTO', 'type' => 'string'],
                    ['name' => 'ENTERO', 'type' => 'integer'],
                    ['name' => 'DECIMAL', 'type' => 'decimal'],
                    ['name' => 'FECHA', 'type' => 'date'],
                ],
            ]],
        ];

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['HOJA' => [['TEXTO' => 'cualquier cosa 123 !@#', 'ENTERO' => -5, 'DECIMAL' => '3.14', 'FECHA' => '15/03/1995']]],
            $definicion,
            $resultado
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    /**
     * Regresión explícita del hallazgo de la auditoría 4J: `integer` NO
     * cambió su semántica (sigue aceptando negativos vía `isInteger()`,
     * a diferencia de `digits`).
     */
    public function test_integer_sigue_aceptando_negativos_a_diferencia_de_digits(): void
    {
        self::assertFalse($this->tieneErrorDeTipo($this->validar(['name' => 'N', 'type' => 'integer'], -5)));
        self::assertTrue($this->tieneErrorDeTipo($this->validar(['name' => 'N', 'type' => 'digits'], '-5')));
    }

    /** Un campo sin `type` (default 'string') no se ve afectado por los tipos nuevos. */
    public function test_campo_sin_type_declarado_mantiene_comportamiento_string(): void
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['HOJA' => [['CAMPO' => 'Cualquier texto 123']]],
            ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'CAMPO']]]]],
            $resultado
        );

        self::assertSame(0, $resultado->totalErrors());
    }
}
