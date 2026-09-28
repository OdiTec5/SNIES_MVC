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
 * - Auditoría de completitud sobre las 15.651 filas reales: AÑO, SEMESTRE,
 *   ID_TIPO_DOCUMENTO, NUM_DOCUMENTO, PRIMER_NOMBRE, PRIMER_APELLIDO e
 *   ID_SEXO_BIOLOGICO NUNCA están vacíos (0 casos) → required=true.
 *   SEGUNDO_NOMBRE (2.226 vacíos) y SEGUNDO_APELLIDO (122 vacíos) SÍ
 *   aparecen vacíos en datos reales → required=false.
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
 *   en una futura carga.
 *
 * NO se declaran `allowed_values` para ID_TIPO_DOCUMENTO/ID_SEXO_BIOLOGICO
 * ni ninguna regla de negocio SNIES adicional: no hay ninguna fuente
 * oficial confirmada en este proyecto para esas listas todavía.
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
                        ['name' => 'AÑO', 'type' => 'integer', 'required' => true],
                        ['name' => 'SEMESTRE', 'type' => 'integer', 'required' => true],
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
