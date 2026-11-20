<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Definiciones\RelacionInscritosTemplate;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\PeriodoValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;

/**
 * Sprint 4N — confirma que FC-03 (ID_TIPO_DOCUMENTO) realmente se EJECUTA
 * durante la prevalidación real usando `RelacionInscritosTemplate::get()` tal
 * cual, no una definición de prueba aparte — es la diferencia entre
 * "se declaró `allowed_values`" y "se comprobó que el motor la aplica".
 * No requiere MariaDB: no se incluye ParticipantesValidator/
 * ParticipanteDatosValidator (que sí la necesitan).
 */
class RelacionInscritosTemplateTest extends TestCase
{
    private function motor(): PrevalidationEngine
    {
        return (new PrevalidationEngine())
            ->addValidator(new StructureValidator())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator());
    }

    /** Igual que motor(), con PeriodoValidator añadido para las pruebas de periodo. */
    private function motorConPeriodo(?int $anio, ?int $semestre): PrevalidationEngine
    {
        return $this->motor()->addValidator(new PeriodoValidator($anio, $semestre));
    }

    private function filaBase(array $sobrescribir = []): array
    {
        return array_merge([
            'AÑO' => 2026,
            'SEMESTRE' => 1,
            'ID_TIPO_DOCUMENTO' => 'CC',
            'NUM_DOCUMENTO' => '12345678',
            'PRIMER_NOMBRE' => 'JUAN',
            'SEGUNDO_NOMBRE' => '',
            'PRIMER_APELLIDO' => 'PEREZ',
            'SEGUNDO_APELLIDO' => '',
            'ID_SEXO_BIOLOGICO' => '1',
        ], $sobrescribir);
    }

    private function validarTipoDocumento(string $valor): PrevalidationResult
    {
        return $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['ID_TIPO_DOCUMENTO' => $valor])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );
    }

    #[DataProvider('codigosValidos')]
    public function test_cada_codigo_del_catalogo_oficial_es_valido(string $codigo): void
    {
        $resultado = $this->validarTipoDocumento($codigo);

        self::assertSame(0, $resultado->totalErrors(), "El código $codigo debería ser válido");
    }

    public static function codigosValidos(): array
    {
        return array_map(static fn (string $c) => [$c], ['CC', 'DE', 'CE', 'TI', 'PS', 'CA', 'PT']);
    }

    public function test_codigo_no_permitido_genera_format_invalid_value(): void
    {
        $resultado = $this->validarTipoDocumento('XX');

        self::assertSame(1, $resultado->totalErrors());
        self::assertSame('FORMAT_INVALID_VALUE', $resultado->errors()[0]->code);
        self::assertSame('ID_TIPO_DOCUMENTO', $resultado->errors()[0]->column);
    }

    public function test_valor_vacio_respeta_obligatoriedad_sin_duplicar_con_allowed_values(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['ID_TIPO_DOCUMENTO' => ''])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
    }

    /** Regresión: una fila completamente válida sigue sin errores tras los cambios de Sprint 4N. */
    public function test_fila_completamente_valida_no_genera_errores(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase()]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    // ===================== FC-04: NUM_DOCUMENTO (max_length real = 30) =====================

    /**
     * Usa la configuración REAL de NUM_DOCUMENTO (`max_length: 30` en
     * RelacionInscritosTemplate) — no se impone que el documento sea solo
     * dígitos, solo se ejercita la longitud. Un valor de exactamente 30
     * caracteres está en el límite permitido y no debe generar error.
     */
    public function test_num_documento_en_el_limite_de_longitud_maxima_no_genera_error(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['NUM_DOCUMENTO' => str_repeat('1', 30)])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    /** Un valor de 31 caracteres supera el límite real de 30 y debe generar FORMAT_MAX_LENGTH. */
    public function test_num_documento_que_supera_la_longitud_maxima_genera_format_max_length(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['NUM_DOCUMENTO' => str_repeat('1', 31)])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['FORMAT_MAX_LENGTH'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('NUM_DOCUMENTO', $resultado->errors()[0]->column);
    }

    // ===================== FC-12: PRIMER_NOMBRE / PRIMER_APELLIDO obligatorios =====================

    /** PRIMER_NOMBRE vacío, resto de campos obligatorios válidos: solo debe fallar PRIMER_NOMBRE. */
    public function test_primer_nombre_vacio_genera_completeness_required_empty(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['PRIMER_NOMBRE' => ''])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('PRIMER_NOMBRE', $resultado->errors()[0]->column);
    }

    /** PRIMER_APELLIDO vacío, resto de campos obligatorios válidos: solo debe fallar PRIMER_APELLIDO. */
    public function test_primer_apellido_vacio_genera_completeness_required_empty(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase(['PRIMER_APELLIDO' => ''])]],
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('PRIMER_APELLIDO', $resultado->errors()[0]->column);
    }

    // ===================== Periodo (AÑO/SEMESTRE vs. periodo seleccionado) =====================

    /**
     * Confirma que `PeriodoValidator`, declarado solo con `periodo_ref` en
     * RelacionInscritosTemplate (ver su docblock), realmente se EJECUTA sobre la
     * plantilla real cuando AÑO y SEMESTRE coinciden con el periodo
     * seleccionado para la carga.
     */
    public function test_anio_y_semestre_coincidentes_con_el_periodo_no_generan_error(): void
    {
        $resultado = $this->motorConPeriodo(2026, 1)->validate(
            ['INSCRITO' => [$this->filaBase()]], // filaBase: AÑO=2026, SEMESTRE=1
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    public function test_anio_incompatible_con_el_periodo_genera_error_sobre_la_plantilla_real(): void
    {
        $resultado = $this->motorConPeriodo(2025, 1)->validate(
            ['INSCRITO' => [$this->filaBase()]], // AÑO=2026 en el archivo, periodo=2025
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['PERIODO_ANIO_NO_CORRESPONDE'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('AÑO', $resultado->errors()[0]->column);
    }

    public function test_semestre_incompatible_con_el_periodo_genera_error_sobre_la_plantilla_real(): void
    {
        $resultado = $this->motorConPeriodo(2026, 2)->validate(
            ['INSCRITO' => [$this->filaBase()]], // SEMESTRE=1 en el archivo, periodo=semestre 2
            RelacionInscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(
            ['PERIODO_SEMESTRE_NO_CORRESPONDE'],
            array_map(static fn ($e) => $e->code, $resultado->errors())
        );
        self::assertSame('SEMESTRE', $resultado->errors()[0]->column);
    }
}
