<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia (Sprint "Activación y cobertura real de
 * la validación transversal de participantes"), análoga a `DemoTemplate` y
 * `ParticipantesRefDemoTemplate`: NO representa ninguna plantilla
 * SNIES/HECAA real. Su único propósito es demostrar, con datos reales y
 * sobre el flujo HTTP real de carga/prevalidación, que la regla transversal
 * COMPLETA (los tres campos conjuntos — no solo existencia de documento,
 * que ya demuestra `ParticipantesRefDemoTemplate`) se activa correctamente
 * tras pasar por `TransversalParticipantesSaneador`.
 *
 * Auditoría de esta misma tarea: de las 51 plantillas oficiales reales,
 * ninguna plantilla DEPENDIENTE (descontando la maestra `participante` y
 * la excluida `relacion`) tiene hoy los tres campos de identidad
 * (NUM_DOCUMENTO + PRIMER_NOMBRE + PRIMER_APELLIDO) en la misma hoja
 * referenciando genuinamente a un participante que debería estar ya
 * registrado — ver el informe de esa tarea para la evidencia completa
 * (incluye por qué las plantillas "Movilidad ... del exterior hacia
 * Colombia", que sí tienen los tres nombres de columna, se descartaron:
 * sus comentarios reales confirman que son personas EXTRANJERAS, no
 * participantes que deban preexistir en el maestro nacional). Por
 * decisión explícita del usuario, la demostración end-to-end de esta
 * tarea se hace con esta plantilla demo (aditiva, NUEVA entrada en
 * `DefinicionesPorPlantilla::MAPA`, slug `participante-datos-ref-demo`),
 * nunca activando la regla sobre una plantilla oficial real sin evidencia
 * suficiente.
 */
class ParticipanteDatosRefDemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo — Validación conjunta de Participantes',
            'version' => '1.0',

            'sheets' => [
                [
                    'name' => 'REFERENCIAS',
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
                        [
                            'name' => 'PRIMER_APELLIDO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 100,
                            'comparar_con_participante' => 'primer_apellido',
                        ],
                    ],
                ],
            ],
        ];
    }
}
