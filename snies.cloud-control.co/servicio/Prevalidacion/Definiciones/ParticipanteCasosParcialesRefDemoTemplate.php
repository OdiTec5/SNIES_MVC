<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia (Sprint "Ajuste funcional — validación
 * transversal según los campos disponibles en cada plantilla"): NO
 * representa ninguna plantilla SNIES/HECAA real. Demuestra, con el flujo
 * HTTP real de carga/prevalidación y sobre datos reales del maestro de
 * Participantes, los casos A y B del encargo en una sola carga (dos hojas
 * independientes, cada una evaluada por separado por
 * `TransversalParticipantesSaneador`, sin combinarse entre sí):
 *
 * - `SOLO_DOCUMENTO`: únicamente NUM_DOCUMENTO (caso A) — valida solo
 *   existencia del documento en el maestro.
 * - `DOCUMENTO_Y_NOMBRE`: NUM_DOCUMENTO + PRIMER_NOMBRE (caso B) — valida
 *   existencia y que el primer nombre corresponda al mismo participante,
 *   sin exigir ni comparar apellido.
 *
 * Entrada NUEVA y aditiva en `DefinicionesPorPlantilla::MAPA`.
 */
class ParticipanteCasosParcialesRefDemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo — Casos A y B de validación transversal',
            'version' => '1.0',

            'sheets' => [
                [
                    'name' => 'SOLO_DOCUMENTO',
                    'required' => true,

                    'columns' => [
                        [
                            'name' => 'NUM_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'read_as' => 'text',
                            'participante_ref' => 'num_documento',
                        ],
                    ],
                ],
                [
                    'name' => 'DOCUMENTO_Y_NOMBRE',
                    'required' => true,

                    'columns' => [
                        [
                            'name' => 'NUM_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'read_as' => 'text',
                            'participante_ref' => 'num_documento',
                        ],
                        [
                            'name' => 'PRIMER_NOMBRE',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 100,
                            'comparar_con_participante' => 'primer_nombre',
                        ],
                    ],
                ],
            ],
        ];
    }
}
