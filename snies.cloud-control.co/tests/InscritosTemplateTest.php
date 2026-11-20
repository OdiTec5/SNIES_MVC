<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;

/**
 * Sprint "Corrección de configuración transversal y definiciones de
 * plantillas" — confirma que la definición curada de "Actualizar
 * documento inscritos" (slug `inscritos`) representa EXACTAMENTE los 6
 * campos oficiales reales, en la hoja real `ACTUALIZAR_DOCUMENTO_INSCRITO`,
 * y que NO incorpora la validación transversal de participantes (alcance
 * explícito del encargo: esta plantilla no debe tenerla).
 *
 * No requiere MariaDB: no se incluyen ParticipantesValidator/
 * ParticipanteDatosValidator.
 */
class InscritosTemplateTest extends TestCase
{
    private function motor(): \Servicio\Prevalidacion\PrevalidationEngine
    {
        return (new \Servicio\Prevalidacion\PrevalidationEngine())
            ->addValidator(new StructureValidator())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator());
    }

    private function filaBase(array $sobrescribir = []): array
    {
        return array_merge([
            'AÑO' => 2026,
            'SEMESTRE' => 1,
            'ID_TIPO_DOCUMENTO_ANTERIOR' => 'CC',
            'NUM_DOCUMENTO_ANTERIOR' => '12345678',
            'ID_TIPO_DOCUMENTO_NUEVO' => 'TI',
            'NUM_DOCUMENTO_NUEVO' => '87654321',
        ], $sobrescribir);
    }

    public function test_declara_exactamente_los_seis_campos_oficiales_en_el_orden_real(): void
    {
        $definicion = InscritosTemplate::get();

        self::assertCount(1, $definicion['sheets']);
        self::assertSame('ACTUALIZAR_DOCUMENTO_INSCRITO', $definicion['sheets'][0]['name']);

        $nombres = array_map(static fn (array $c) => $c['name'], $definicion['sheets'][0]['columns']);

        self::assertSame([
            'AÑO',
            'SEMESTRE',
            'ID_TIPO_DOCUMENTO_ANTERIOR',
            'NUM_DOCUMENTO_ANTERIOR',
            'ID_TIPO_DOCUMENTO_NUEVO',
            'NUM_DOCUMENTO_NUEVO',
        ], $nombres);
    }

    public function test_ninguna_columna_declara_validacion_transversal_de_participantes(): void
    {
        $definicion = InscritosTemplate::get();

        foreach ($definicion['sheets'][0]['columns'] as $columna) {
            self::assertArrayNotHasKey('participante_ref', $columna);
            self::assertArrayNotHasKey('comparar_con_participante', $columna);
        }
    }

    public function test_fila_completamente_valida_no_genera_errores(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase()]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    public function test_anio_y_semestre_son_opcionales_segun_el_comentario_real(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase(['AÑO' => '', 'SEMESTRE' => ''])]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }

    public function test_tipo_documento_anterior_vacio_genera_completeness_required_empty(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase(['ID_TIPO_DOCUMENTO_ANTERIOR' => ''])]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('ID_TIPO_DOCUMENTO_ANTERIOR', $resultado->errors()[0]->column);
    }

    public function test_num_documento_nuevo_vacio_genera_completeness_required_empty(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase(['NUM_DOCUMENTO_NUEVO' => ''])]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('NUM_DOCUMENTO_NUEVO', $resultado->errors()[0]->column);
    }

    public function test_codigo_de_tipo_documento_no_permitido_genera_format_invalid_value(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase(['ID_TIPO_DOCUMENTO_NUEVO' => 'XX'])]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(1, $resultado->totalErrors());
        self::assertSame('FORMAT_INVALID_VALUE', $resultado->errors()[0]->code);
        self::assertSame('ID_TIPO_DOCUMENTO_NUEVO', $resultado->errors()[0]->column);
    }

    public function test_num_documento_anterior_que_supera_la_longitud_maxima_genera_format_max_length(): void
    {
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase(['NUM_DOCUMENTO_ANTERIOR' => str_repeat('1', 31)])]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(['FORMAT_MAX_LENGTH'], array_map(static fn ($e) => $e->code, $resultado->errors()));
        self::assertSame('NUM_DOCUMENTO_ANTERIOR', $resultado->errors()[0]->column);
    }

    public function test_hoja_info_no_declarada_no_genera_error_de_estructura(): void
    {
        // La definición no declara la hoja INFO (igual que el resto de
        // definiciones del proyecto): el motor nunca la exige.
        $resultado = $this->motor()->validate(
            ['ACTUALIZAR_DOCUMENTO_INSCRITO' => [$this->filaBase()]],
            InscritosTemplate::get(),
            new PrevalidationResult()
        );

        self::assertSame(0, $resultado->totalErrors());
    }
}
