<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia (Sprint 4F), análoga a DemoTemplate:
 * NO representa una plantilla SNIES/HECAA real. Su único propósito es
 * demostrar, con datos reales y sobre el flujo HTTP real de prevalidación,
 * que ParticipantesValidator funciona cuando una definición declara
 * `'participante_ref' => 'num_documento'` en una columna.
 *
 * Deliberadamente NO reutiliza el slug 'inscritos' ni modifica
 * DemoTemplate: esta es una entrada NUEVA y aditiva en
 * DefinicionesPorPlantilla::MAPA, para no afectar en absoluto a los
 * usuarios reales que ya suben archivos a la plantilla "Inscritos"
 * existente (carga #105/#106 en la base de datos real).
 */
class ParticipantesRefDemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo — Validación de Participantes',
            'version' => '1.0',

            'sheets' => [
                [
                    'name' => 'INSCRITOS',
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
                            'name' => 'NOMBRE_REPORTADO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 150,
                        ],
                    ],
                ],
            ],
        ];
    }
}
