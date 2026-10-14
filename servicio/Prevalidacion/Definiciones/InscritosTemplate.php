<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Definición REAL de la plantilla oficial SNIES "Inscritos" (Sprint 4H —
 * corrección crítica: reemplaza la asociación errónea a DemoTemplate).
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
 * - max_length: se usan los mismos límites ya adoptados para nombres y
 *   documentos en la tabla `participantes` (100 y 30 respectivamente, ver
 *   database/schema.sql) en lugar de ajustar al máximo exacto observado en
 *   esta única carga, para no rechazar un valor real ligeramente más largo
 *   en una futura carga. NOTA (hallazgo de Sprint 4H.2, sin aplicar
 *   todavía): los comentarios reales de la plantilla declaran longitudes
 *   más ajustadas y distintas entre sí (p. ej. PRIMER_NOMBRE=50,
 *   SEGUNDO_NOMBRE=150, ID_TIPO_DOCUMENTO=2) — fuera del alcance de este
 *   sprint (que es específicamente sobre obligatoriedad), queda como
 *   mejora pendiente para una revisión futura de `max_length`/`type`.
 *
 * NO se declaran `allowed_values` para ID_TIPO_DOCUMENTO/ID_SEXO_BIOLOGICO
 * ni ninguna regla de negocio SNIES adicional: no hay ninguna fuente
 * oficial confirmada en este proyecto para esas listas todavía (aunque el
 * comentario real SÍ enumera los códigos válidos — mismo caso que el
 * punto anterior: hallazgo documentado, no aplicado en este sprint).
 */
class InscritosTemplate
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
                        ['name' => 'AÑO', 'type' => 'integer', 'required' => false],
                        ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => false],
                        ['name' => 'ID_TIPO_DOCUMENTO', 'type' => 'string', 'required' => true],
                        [
                            'name' => 'NUM_DOCUMENTO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 30,
                            'read_as' => 'text',
                            'participante_ref' => 'num_documento',
                        ],
                        ['name' => 'PRIMER_NOMBRE', 'type' => 'string', 'required' => true, 'max_length' => 100],
                        ['name' => 'SEGUNDO_NOMBRE', 'type' => 'string', 'required' => false, 'max_length' => 100],
                        ['name' => 'PRIMER_APELLIDO', 'type' => 'string', 'required' => true, 'max_length' => 100],
                        ['name' => 'SEGUNDO_APELLIDO', 'type' => 'string', 'required' => false, 'max_length' => 100],
                        ['name' => 'ID_SEXO_BIOLOGICO', 'type' => 'string', 'required' => true],
                    ],
                ],
            ],
        ];
    }
}
