<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\TransversalParticipantesSaneador;

/**
 * Sprint "Corrección de configuración transversal y definiciones de
 * plantillas" + "Ajuste funcional — validación transversal según los
 * campos disponibles en cada plantilla" — prueba el saneador central en
 * aislamiento, con definiciones sintéticas (no requiere MariaDB: el
 * saneador es puro, no consulta la base de datos; solo decide qué claves
 * conservar/eliminar antes de que el motor las use).
 *
 * Desde el ajuste funcional, NUM_DOCUMENTO es el ancla obligatoria por
 * hoja; PRIMER_NOMBRE/PRIMER_APELLIDO se conservan tal cual estén
 * presentes (ninguno, uno, o los dos) — ya no se exige "todo o nada".
 */
class TransversalParticipantesSaneadorTest extends TestCase
{
    private function definicionCompleta(string $hoja = 'HOJA'): array
    {
        return [
            'sheets' => [
                [
                    'name' => $hoja,
                    'columns' => [
                        ['name' => 'NUM_DOCUMENTO', 'required' => true, 'participante_ref' => 'num_documento'],
                        ['name' => 'PRIMER_NOMBRE', 'required' => true, 'comparar_con_participante' => 'primer_nombre'],
                        ['name' => 'PRIMER_APELLIDO', 'required' => true, 'comparar_con_participante' => 'primer_apellido'],
                    ],
                ],
            ],
        ];
    }

    private function tieneAlgunaClaveTransversal(array $definicion): bool
    {
        foreach ($definicion['sheets'] as $hoja) {
            foreach ($hoja['columns'] as $columna) {
                if (array_key_exists('participante_ref', $columna) || array_key_exists('comparar_con_participante', $columna)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function columnaPorNombre(array $definicionSaneada, string $hoja, string $nombreColumna): ?array
    {
        foreach ($definicionSaneada['sheets'] as $h) {
            if ($h['name'] !== $hoja) {
                continue;
            }

            foreach ($h['columns'] as $columna) {
                if ($columna['name'] === $nombreColumna) {
                    return $columna;
                }
            }
        }

        return null;
    }

    /** Caso D: plantilla autorizada con los 3 campos en la misma hoja activa la validación (se conservan las claves). */
    public function test_caso_d_los_tres_campos_en_la_misma_hoja_activa_la_validacion_completa(): void
    {
        $saneada = TransversalParticipantesSaneador::sanear($this->definicionCompleta(), 'autorizada-en-prueba');

        self::assertTrue($this->tieneAlgunaClaveTransversal($saneada));
        self::assertSame('num_documento', $saneada['sheets'][0]['columns'][0]['participante_ref']);
        self::assertSame('primer_nombre', $saneada['sheets'][0]['columns'][1]['comparar_con_participante']);
        self::assertSame('primer_apellido', $saneada['sheets'][0]['columns'][2]['comparar_con_participante']);
    }

    /** Caso A: solo NUM_DOCUMENTO (sin nombre ni apellido) activa la validación por existencia de documento. */
    public function test_caso_a_solo_documento_activa_la_validacion_por_existencia(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'OTRO', 'required' => true],
                ],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'autorizada-en-prueba');

        self::assertTrue(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
        self::assertSame('num_documento', $this->columnaPorNombre($saneada, 'HOJA', 'NUM_DOCUMENTO')['participante_ref']);
        self::assertArrayNotHasKey('comparar_con_participante', $this->columnaPorNombre($saneada, 'HOJA', 'OTRO') ?? []);
        self::assertTrue($this->columnaPorNombre($saneada, 'HOJA', 'OTRO')['required']); // otras claves no se tocan
    }

    /** Caso B: documento + primer nombre (sin apellido) se conservan ambos, sin inventar el apellido. */
    public function test_caso_b_documento_y_primer_nombre_se_conservan_sin_apellido(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                    ['name' => 'OTRO_CAMPO'],
                ],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'autorizada-en-prueba');

        self::assertTrue(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
        self::assertSame('num_documento', $this->columnaPorNombre($saneada, 'HOJA', 'NUM_DOCUMENTO')['participante_ref']);
        self::assertSame('primer_nombre', $this->columnaPorNombre($saneada, 'HOJA', 'PRIMER_NOMBRE')['comparar_con_participante']);
        self::assertArrayNotHasKey('comparar_con_participante', $this->columnaPorNombre($saneada, 'HOJA', 'OTRO_CAMPO'));
    }

    /** Caso C: documento + primer apellido (sin nombre) se conservan ambos. */
    public function test_caso_c_documento_y_primer_apellido_se_conservan_sin_nombre(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                ],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'autorizada-en-prueba');

        self::assertTrue(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
        self::assertSame('primer_apellido', $this->columnaPorNombre($saneada, 'HOJA', 'PRIMER_APELLIDO')['comparar_con_participante']);
    }

    /** Caso E: sin NUM_DOCUMENTO en la hoja, no se activa nada — ni siquiera si hay nombre/apellido aislados. */
    public function test_caso_e_sin_documento_no_activa_nada_aunque_haya_nombre_y_apellido(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                    ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                ],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'autorizada-en-prueba');

        self::assertFalse($this->tieneAlgunaClaveTransversal($saneada));
        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
    }

    /**
     * Campos repartidos en hojas distintas: cada hoja se evalúa por
     * separado, nunca se combinan. HOJA_A tiene documento + nombre -> caso
     * B, se activa solo con esos dos. HOJA_B solo tiene apellido, sin
     * documento en esa misma hoja -> caso E, se elimina.
     */
    public function test_campos_en_hojas_distintas_se_evaluan_por_hoja_sin_combinarse(): void
    {
        $definicion = [
            'sheets' => [
                [
                    'name' => 'HOJA_A',
                    'columns' => [
                        ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                        ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                    ],
                ],
                [
                    'name' => 'HOJA_B',
                    'columns' => [
                        ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                    ],
                ],
            ],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'autorizada-en-prueba');

        self::assertSame('num_documento', $this->columnaPorNombre($saneada, 'HOJA_A', 'NUM_DOCUMENTO')['participante_ref']);
        self::assertSame('primer_nombre', $this->columnaPorNombre($saneada, 'HOJA_A', 'PRIMER_NOMBRE')['comparar_con_participante']);
        self::assertArrayNotHasKey('comparar_con_participante', $this->columnaPorNombre($saneada, 'HOJA_B', 'PRIMER_APELLIDO'));
    }

    /** Caso 6: las 6 exclusiones aprobadas desactivan la validación incluso si contienen los 3 campos completos. */
    public function test_las_seis_exclusiones_desactivan_la_validacion_aunque_tengan_los_tres_campos(): void
    {
        $excluidas = [
            'relacion',
            'programa',
            'complementaria',
            'convenios int',
            'derechos pecuniarios hasta 2017',
            'valor matrícula por programa hasta 2017',
        ];

        foreach ($excluidas as $slug) {
            $saneada = TransversalParticipantesSaneador::sanear($this->definicionCompleta(), $slug);

            self::assertFalse(
                $this->tieneAlgunaClaveTransversal($saneada),
                "El slug '$slug' debería quedar excluido de la validación transversal."
            );
        }
    }

    /** Las 6 exclusiones también desactivan el caso A (solo documento) — la exclusión es incondicional. */
    public function test_las_seis_exclusiones_desactivan_tambien_cuando_solo_hay_documento(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento']],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'relacion');

        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
    }

    /** Caso 5: 'relacion' específicamente permanece excluida (requerido explícito del encargo). */
    public function test_relacion_permanece_excluida_de_la_validacion_transversal(): void
    {
        $saneada = TransversalParticipantesSaneador::sanear($this->definicionCompleta('INSCRITO'), 'relacion');

        self::assertFalse($this->tieneAlgunaClaveTransversal($saneada));
        self::assertTrue(TransversalParticipantesSaneador::estaExcluida('relacion'));
    }

    /** Caso 7: las plantillas excluidas conservan las demás claves (validaciones generales) intactas. */
    public function test_plantilla_excluida_conserva_las_claves_de_las_validaciones_generales(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    [
                        'name' => 'NUM_DOCUMENTO',
                        'required' => true,
                        'type' => 'string',
                        'max_length' => 30,
                        'allowed_values' => ['A', 'B'],
                        'participante_ref' => 'num_documento',
                    ],
                ],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'programa');

        $columna = $saneada['sheets'][0]['columns'][0];
        self::assertArrayNotHasKey('participante_ref', $columna);
        self::assertTrue($columna['required']);
        self::assertSame('string', $columna['type']);
        self::assertSame(30, $columna['max_length']);
        self::assertSame(['A', 'B'], $columna['allowed_values']);
    }

    /** No excluida y sin ninguna clave transversal declarada: no debe fallar ni inventar nada. */
    public function test_definicion_sin_ninguna_clave_transversal_queda_intacta(): void
    {
        $definicion = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [['name' => 'CAMPO', 'required' => true]],
            ]],
        ];

        $saneada = TransversalParticipantesSaneador::sanear($definicion, 'cualquier-slug-no-excluido');

        self::assertSame($definicion, $saneada);
    }

    public function test_slug_nulo_no_se_considera_excluido(): void
    {
        self::assertFalse(TransversalParticipantesSaneador::estaExcluida(null));
    }

    /** `tieneValidacionActiva()` es verdadero para cualquiera de los casos A-D, siempre que haya documento. */
    public function test_tiene_validacion_activa_es_verdadero_cuando_el_saneador_conserva_el_documento(): void
    {
        $saneada = TransversalParticipantesSaneador::sanear($this->definicionCompleta(), 'autorizada-en-prueba');

        self::assertTrue(TransversalParticipantesSaneador::tieneValidacionActiva($saneada));
    }

    /** Excluida, o sin documento en ninguna hoja: `tieneValidacionActiva()` debe ser falso. */
    public function test_tiene_validacion_activa_es_falso_cuando_el_saneador_elimino_la_configuracion(): void
    {
        $excluida = TransversalParticipantesSaneador::sanear($this->definicionCompleta(), 'relacion');
        $sinDocumento = TransversalParticipantesSaneador::sanear([
            'sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre']]]],
        ], 'no-excluida-en-prueba');

        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva($excluida));
        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva($sinDocumento));
    }

    /** Una definición sin ninguna hoja (o sin la clave 'sheets') no debe producir error, solo "no activa". */
    public function test_tiene_validacion_activa_es_falso_con_definicion_sin_hojas(): void
    {
        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva([]));
        self::assertFalse(TransversalParticipantesSaneador::tieneValidacionActiva(['sheets' => []]));
    }
}
