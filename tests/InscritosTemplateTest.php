<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;

/**
 * Sprint 4N — confirma que FC-03 (ID_TIPO_DOCUMENTO) realmente se EJECUTA
 * durante la prevalidación real usando `InscritosTemplate::get()` tal
 * cual, no una definición de prueba aparte — es la diferencia entre
 * "se declaró `allowed_values`" y "se comprobó que el motor la aplica".
 * No requiere MariaDB: no se incluye ParticipantesValidator/
 * ParticipanteDatosValidator (que sí la necesitan).
 */
class InscritosTemplateTest extends TestCase
{
    private function motor(): PrevalidationEngine
    {
        return (new PrevalidationEngine())
            ->addValidator(new StructureValidator())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator());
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
            InscritosTemplate::get(),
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
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
    }

    /** Regresión: una fila completamente válida sigue sin errores tras los cambios de Sprint 4N. */
    public function test_fila_completamente_valida_no_genera_errores(): void
    {
        $resultado = $this->motor()->validate(
            ['INSCRITO' => [$this->filaBase()]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }
}
