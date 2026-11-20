<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia (Sprint "Ajuste funcional — validación
 * transversal según los campos disponibles en cada plantilla", sección
 * 5): NO representa la plantilla oficial real "Participante" — reproduce
 * deliberadamente su característica real más relevante para este sprint
 * (confirmada en la auditoría: su archivo oficial NO tiene columna
 * ID_PARTICIPANTE) para demostrar, con el flujo HTTP real de
 * carga/prevalidación, que `ParticipanteIncorporacionService` genera el
 * identificador internamente (prefijo `web-` + NUM_DOCUMENTO) cuando la
 * definición no mapea ninguna columna a `incorporar_participante =>
 * 'id_participante'` — ver docblock de esa clase.
 *
 * Entrada NUEVA y aditiva en `DefinicionesPorPlantilla::MAPA`: no modifica
 * `ParticipanteIncorporacionDemoTemplate` (que sí mapea ID_PARTICIPANTE,
 * representando el caso donde la columna existe) ni ninguna plantilla
 * oficial real.
 */
class ParticipanteMaestroSinIdDemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo — Maestra sin ID_PARTICIPANTE',
            'version' => '1.0',
            'incorporar_participantes' => true,

            'sheets' => [
                [
                    'name' => 'PARTICIPANTE_DEMO_SIN_ID',
                    'required' => true,

                    'columns' => [
                        [
                            'name' => 'NUM_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'read_as' => 'text',
                            'incorporar_participante' => 'num_documento',
                        ],
                        [
                            'name' => 'PRIMER_NOMBRE',
                            'type' => 'string',
                            'required' => true,
                            'incorporar_participante' => 'primer_nombre',
                        ],
                        [
                            'name' => 'PRIMER_APELLIDO',
                            'type' => 'string',
                            'required' => true,
                            'incorporar_participante' => 'primer_apellido',
                        ],
                    ],
                ],
            ],
        ];
    }
}
