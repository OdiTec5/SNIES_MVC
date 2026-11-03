<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * CORRECCIÓN DE ASOCIACIÓN (Sprint "Corrección de configuración transversal
 * y definiciones de plantillas"): esta clase (antes `InscritosTemplate`,
 * mapeada por error al slug `inscritos`) se renombra y se remapea a
 * `relacion` — auditoría histórica confirmó con evidencia estructural que
 * sus 9 columnas (`INSCRITO`: AÑO, SEMESTRE, ID_TIPO_DOCUMENTO,
 * NUM_DOCUMENTO, PRIMER_NOMBRE, SEGUNDO_NOMBRE, PRIMER_APELLIDO,
 * SEGUNDO_APELLIDO, ID_SEXO_BIOLOGICO) coinciden EXACTAMENTE, en el mismo
 * orden, con el archivo oficial real de "Inscritos - relación de
 * inscritos" (slug `relacion`), no con "Actualizar documento inscritos"
 * (slug `inscritos`, 6 columnas totalmente distintas — ver la nueva clase
 * `InscritosTemplate`). Ninguna regla de esta clase se modifica en este
 * sprint: se conserva íntegra toda la evidencia histórica de los
 * sprints 4H/4H.2/4N y el sprint de generalización transversal, documentada
 * abajo. Adicionalmente, `relacion` queda en la lista de exclusión
 * explícita de la validación transversal de participantes (ver
 * `TransversalParticipantesSaneador`) — por eso, aunque esta clase sigue
 * declarando `participante_ref`/`comparar_con_participante` (se conservan
 * tal cual, sin alterarlas, por fidelidad histórica), el saneador central
 * las neutraliza antes de que el motor las use.
 *
 * Definición REAL de la plantilla oficial SNIES "Inscritos - relación de
 * inscritos" (Sprint 4H — corrección crítica original: reemplaza la
 * asociación errónea a DemoTemplate).
 *
 * Construida a partir de la inspección directa del archivo oficial real
 * (cargas #105/#106, "Inscritos.xlsx", 15.651 filas de datos), NO de
 * ninguna suposición. Hallazgos que sustentan cada regla:
 *
 * - El archivo real tiene las hojas `INSCRITO` (datos, 9 columnas) e
 *   `INFO` (control/metadatos, "No editar, mover o eliminar esta hoja").
 *   Solo `INSCRITO` se declara aquí: `INFO` no es una hoja de datos
 *   tabulares y no debe pasar por StructureValidator/CompletenessValidator
 *   fila por fila — no incluirla en `sheets` es suficiente para que el
 *   motor la ignore por completo (no genera error).
 * - `required` (Sprint 4H.2 — corrige un criterio anterior): la propia
 *   plantilla oficial declara la obligatoriedad de cada columna en el
 *   COMENTARIO de Excel de su celda de encabezado (fila 1), verificado con
 *   `Servicio\Prevalidacion\Excel\PlantillaMetadataReader` sobre el
 *   archivo real. Cuando la columna es obligatoria, el comentario empieza
 *   con "Obligatorio"/"Obligatario" (el archivo real usa las dos
 *   ortografías); cuando es opcional, el comentario solo describe el tipo
 *   y la longitud, sin esa palabra. Textos reales observados:
 *     ID_TIPO_DOCUMENTO: "Obligatario, alfabético (2)..."      -> true
 *     NUM_DOCUMENTO:      "Obligatario, alfanumérico (30)..."   -> true
 *     PRIMER_NOMBRE:      "Obligatario, alfabético (50)..."     -> true
 *     PRIMER_APELLIDO:    "Obligatario, alfabético (50)..."     -> true
 *     ID_SEXO_BIOLOGICO:  "Obligatorio, numérico (1)..."        -> true
 *     SEGUNDO_NOMBRE:     "Alfabético (150)..."                 -> false
 *     SEGUNDO_APELLIDO:   "Alfabético (50)..."                  -> false
 *     AÑO:                "Año del reporte de información"      -> false
 *     SEMESTRE:           "SEMESTRE del reporte de información"  -> false
 *   Un criterio anterior (Sprint 4H) había marcado AÑO y SEMESTRE como
 *   `required=true` por INFERENCIA (nunca estaban vacíos en los datos
 *   reales) — no por la metadata real de la plantilla, que es la fuente
 *   correcta según este sprint. Se corrige aquí a `false`: no cambia el
 *   resultado sobre el archivo real ya auditado (nunca vienen vacíos),
 *   pero ya no asume una regla que la plantilla oficial no declara.
 * - AÑO y SEMESTRE son válidos como entero en el 100% de las filas reales
 *   → type=integer. ID_TIPO_DOCUMENTO e ID_SEXO_BIOLOGICO son códigos de
 *   catálogo (p. ej. "CC", "1"), no cantidades → type=string, sin inventar
 *   una lista de valores permitidos que no está confirmada en el proyecto.
 * - NUM_DOCUMENTO: en este archivo ya llega como string (100% de las
 *   filas), pero se declara igualmente `read_as: text` (Sprint 4D) para no
 *   depender de que el formato numérico del archivo siga siendo
 *   "afortunado" en una futura carga — y `participante_ref: num_documento`
 *   (Sprint 4F) para la validación transversal contra el maestro de
 *   Participantes.
 * - max_length de `NUM_DOCUMENTO`: 30, el límite de `participantes` (ver
 *   database/schema.sql). `SEGUNDO_NOMBRE`/`SEGUNDO_APELLIDO` siguen en
 *   100 como marcador de espera (sus comentarios reales dicen 150 y 50
 *   respectivamente — pendiente, fuera del alcance de Sprint 4N).
 *
 * `ID_TIPO_DOCUMENTO` (Sprint 4N — FC-03): `allowed_values` con el
 *   catálogo transcrito del comentario real de esa columna (`CC, DE, CE,
 *   TI, PS, CA, PT`) — ver auditoría Sprint 4M. Las 15.651 filas reales
 *   solo usan 5 de los 7 códigos (`CC, TI, PT, CE, PS`); `DE`/`CA` no
 *   aparecen pero están documentados, se mantienen en la lista.
 *
 * `ID_SEXO_BIOLOGICO` sigue SIN `allowed_values`: aunque su comentario
 *   real también enumera un catálogo (`1,2,3,4`), no era el alcance de
 *   Sprint 4N (específicamente sobre FC-03). Hallazgo documentado, no
 *   aplicado aquí.
 *
 * `PRIMER_NOMBRE`/`PRIMER_APELLIDO` (Sprint 4N):
 *   - `max_length` pasa de 100 (marcador de espera) a 50 (el límite real
 *     de su comentario oficial) — sin riesgo: el máximo observado en las
 *     15.651 filas reales es 20.
 *   - `comparar_con_participante` (nuevo, ver ParticipanteDatosValidator):
 *     compara el valor del archivo contra `participantes.primer_nombre`/
 *     `primer_apellido` del documento de la misma fila.
 *   - `type` se mantiene en `'string'`, NO se cambia a `'alphabetic'`
 *     (disponible desde Sprint 4L): decisión explícita del usuario en
 *     Sprint 4N porque aplicar `'alphabetic'` (aun con
 *     `allow_spaces: true`, necesario para apellidos compuestos reales
 *     como "DE LA HOZ", confirmados en 364 filas) rechazaría 3 filas
 *     reales legítimas con apóstrofe (`D'ANDREIS`, `ARIANNY'S`,
 *     `D'ARCY`) que el mecanismo actual no puede autorizar. La
 *     validación de formato alfabético de estos dos campos queda
 *     explícitamente PENDIENTE, no aplicada.
 *
 * `AÑO`/`SEMESTRE` (sprint de generalización transversal de reglas de
 *   formato): ambas columnas declaran `'periodo_ref' => 'anio'`/
 *   `'periodo_ref' => 'semestre'`, el mecanismo DECLARATIVO que lee
 *   `Servicio\Prevalidacion\Validators\PeriodoValidator` (ver su docblock)
 *   para comparar el valor del archivo contra el periodo seleccionado
 *   para la carga (tabla `periodos`). No se agrega ningún `allowed_values`
 *   independiente para `SEMESTRE`: `PeriodoController` ya exige que todo
 *   periodo real tenga `semestre` en `{1, 2}`, así que comparar contra el
 *   periodo real ya implica esa restricción sin un segundo catálogo que
 *   pudiera divergir del primero.
 */
class RelacionInscritosTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Inscritos',
            'version' => '1.0',

            'sheets' => [
                [
                    'name' => 'INSCRITO',
                    'required' => true,

                    'columns' => [
                        ['name' => 'AÑO', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'anio'],
                        ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => false, 'periodo_ref' => 'semestre'],
                        [
                            'name' => 'ID_TIPO_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'allowed_values' => ['CC', 'DE', 'CE', 'TI', 'PS', 'CA', 'PT'],
                        ],
                        [
                            'name' => 'NUM_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 30,
                            'read_as' => 'text',
                            'participante_ref' => 'num_documento',
                        ],
                        [
                            'name' => 'PRIMER_NOMBRE',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 50,
                            'comparar_con_participante' => 'primer_nombre',
                        ],
                        ['name' => 'SEGUNDO_NOMBRE', 'type' => 'string', 'required' => false, 'max_length' => 100],
                        [
                            'name' => 'PRIMER_APELLIDO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 50,
                            'comparar_con_participante' => 'primer_apellido',
                        ],
                        ['name' => 'SEGUNDO_APELLIDO', 'type' => 'string', 'required' => false, 'max_length' => 100],
                        ['name' => 'ID_SEXO_BIOLOGICO', 'type' => 'string', 'required' => true],
                    ],
                ],
            ],
        ];
    }
}
