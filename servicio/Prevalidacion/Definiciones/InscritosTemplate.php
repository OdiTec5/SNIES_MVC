<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Definición REAL de la plantilla oficial SNIES "Actualizar documento
 * inscritos" (slug `inscritos`).
 *
 * Creada en el sprint "Corrección de configuración transversal y
 * definiciones de plantillas", para sustituir la asociación anterior
 * (errónea) de este slug a lo que en realidad era la definición de
 * "Inscritos - relación de inscritos" — ver `RelacionInscritosTemplate`,
 * a donde se trasladó esa definición.
 *
 * Construida a partir de la inspección directa del archivo oficial real
 * vigente en `plantillas` id 1 (`storage/templates/ebeb11fcbe3fffa7345292503e4b38f4.xlsx`,
 * copia temporal inspeccionada, NUNCA el original). Hallazgos que
 * sustentan cada regla:
 *
 * - El archivo real tiene las hojas `ACTUALIZAR_DOCUMENTO_INSCRITO`
 *   (datos, 6 columnas) e `INFO` (control/metadatos, "No editar, mover ni
 *   eliminar esta hoja"). Solo `ACTUALIZAR_DOCUMENTO_INSCRITO` se declara
 *   aquí — mismo criterio que el resto de definiciones curadas del
 *   proyecto.
 * - El archivo oficial está vacío de datos (es la plantilla en blanco, sin
 *   ninguna fila diligenciada todavía), así que — a diferencia de
 *   `RelacionInscritosTemplate` — no hay estadísticas reales de
 *   completitud/longitud observada sobre filas propias; toda regla de
 *   `required`/`type`/`max_length`/`allowed_values` de esta clase proviene
 *   EXCLUSIVAMENTE del comentario de Excel real de cada encabezado (fila
 *   1), leído con `Servicio\Prevalidacion\Excel\PlantillaMetadataReader`,
 *   nunca de una inferencia sobre datos.
 * - Textos reales observados en los comentarios de encabezado:
 *     AÑO:                        "Año del reporte de información"            -> sin "obligat..." -> required=false
 *     SEMESTRE:                   "SEMESTRE del reporte de información"       -> sin "obligat..." -> required=false
 *     ID_TIPO_DOCUMENTO_ANTERIOR: "Obligatario, alfabético (2). Tipo de
 *                                  Documento. Los valores válidos son: CC,
 *                                  DE, CE, TI, PS, CA, CO, NP, NU, RC, SE,
 *                                  SNP, TP, VA, PT"                           -> required=true, max_length=2
 *     NUM_DOCUMENTO_ANTERIOR:     "Obligatario, alfanumérico (30). Número
 *                                  del documento anterior del
 *                                  participante."                            -> required=true, max_length=30
 *     ID_TIPO_DOCUMENTO_NUEVO:    (mismo texto que ID_TIPO_DOCUMENTO_ANTERIOR) -> required=true, max_length=2
 *     NUM_DOCUMENTO_NUEVO:        "Obligatario, alfanumérico (30). Número
 *                                  del documento nuevo del inscrito."         -> required=true, max_length=30
 * - `type`: AÑO/SEMESTRE como `integer` (mismo criterio ya usado para estas
 *   dos columnas en el resto de definiciones del proyecto, p. ej.
 *   `RelacionInscritosTemplate`). Las cuatro columnas de tipo/número de
 *   documento son códigos/identificadores alfanuméricos, no cantidades →
 *   `type=string` (mismo criterio ya usado para `ID_TIPO_DOCUMENTO` en
 *   `RelacionInscritosTemplate`: no se usa `alphabetic` para un campo que
 *   en realidad es un código de catálogo).
 * - `allowed_values` en `ID_TIPO_DOCUMENTO_ANTERIOR`/`ID_TIPO_DOCUMENTO_NUEVO`:
 *   el catálogo completo transcrito literalmente del comentario real de
 *   esas columnas (15 códigos: CC, DE, CE, TI, PS, CA, CO, NP, NU, RC, SE,
 *   SNP, TP, VA, PT) — no es el mismo catálogo (más corto, 7 códigos) que
 *   usa `RelacionInscritosTemplate` para su propio `ID_TIPO_DOCUMENTO`: son
 *   columnas y comentarios reales distintos, cada uno con su propio
 *   catálogo documentado, y aquí se transcribe el de ESTE archivo.
 * - `read_as => 'text'` en los dos campos `NUM_DOCUMENTO_*`: mismo criterio
 *   ya aprobado y usado en el proyecto para toda columna de número de
 *   documento (ver `RelacionInscritosTemplate::NUM_DOCUMENTO`), para no
 *   depender de que Excel entregue el valor como texto en una futura carga
 *   real diligenciada.
 *
 * Deliberadamente SIN incluir (alcance explícito de este sprint, sección 2
 * del encargo):
 * - `participante_ref`/`comparar_con_participante`: esta plantilla NO debe
 *   incorporar la validación transversal de participantes — ninguna de
 *   sus 6 columnas representa un documento/nombre/apellido de participante
 *   final (son documentos ANTERIOR/NUEVO de un trámite de actualización,
 *   no identidad de una persona a validar contra el maestro).
 * - `periodo_ref` en AÑO/SEMESTRE: no solicitado por este sprint; aunque es
 *   un mecanismo ya aprobado en el proyecto (`PeriodoValidator`), no se
 *   agrega aquí sin una decisión explícita, para no exceder el alcance
 *   aprobado.
 */
class InscritosTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Actualizar documento inscritos',
            'version' => '1.0',

            'sheets' => [
                [
                    'name' => 'ACTUALIZAR_DOCUMENTO_INSCRITO',
                    'required' => true,

                    'columns' => [
                        ['name' => 'AÑO', 'type' => 'integer', 'required' => false],
                        ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => false],
                        [
                            'name' => 'ID_TIPO_DOCUMENTO_ANTERIOR',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 2,
                            'allowed_values' => [
                                'CC', 'DE', 'CE', 'TI', 'PS', 'CA', 'CO', 'NP',
                                'NU', 'RC', 'SE', 'SNP', 'TP', 'VA', 'PT',
                            ],
                        ],
                        [
                            'name' => 'NUM_DOCUMENTO_ANTERIOR',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 30,
                            'read_as' => 'text',
                        ],
                        [
                            'name' => 'ID_TIPO_DOCUMENTO_NUEVO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 2,
                            'allowed_values' => [
                                'CC', 'DE', 'CE', 'TI', 'PS', 'CA', 'CO', 'NP',
                                'NU', 'RC', 'SE', 'SNP', 'TP', 'VA', 'PT',
                            ],
                        ],
                        [
                            'name' => 'NUM_DOCUMENTO_NUEVO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 30,
                            'read_as' => 'text',
                        ],
                    ],
                ],
            ],
        ];
    }
}
