<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia (sprint "Incorporación acumulativa de
 * participantes"), igual principio que `ParticipantesRefDemoTemplate`
 * (Sprint 4F): NO representa la plantilla SNIES/HECAA oficial
 * «Participante» — esa plantilla real todavía no tiene ningún archivo
 * oficial cargado (ver informe del sprint), así que no hay evidencia real
 * de sus hojas/encabezados reales para construir su definición sin
 * inventar datos.
 *
 * Su único propósito es demostrar, con el flujo HTTP real de
 * prevalidación (`PrevalidacionController::ejecutar()`), que
 * `ParticipanteIncorporacionService` se activa correctamente cuando una
 * definición declara `'incorporar_participantes' => true` y que SOLO se
 * incorpora cuando la prevalidación termina sin errores — nunca con una
 * carga que tenga errores bloqueantes.
 *
 * Entrada NUEVA y aditiva en `DefinicionesPorPlantilla::MAPA`: no toca
 * 'inscritos' ni ninguna otra plantilla real existente.
 */
class ParticipanteIncorporacionDemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo — Incorporación de Participantes',
            'version' => '1.0',
            'incorporar_participantes' => true,

            'sheets' => [
                [
                    'name' => 'PARTICIPANTES_DEMO',
                    'required' => true,

                    'columns' => [
                        [
                            'name' => 'ID_PARTICIPANTE',
                            'type' => 'string',
                            'required' => true,
                            'read_as' => 'text',
                            'incorporar_participante' => 'id_participante',
                        ],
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
