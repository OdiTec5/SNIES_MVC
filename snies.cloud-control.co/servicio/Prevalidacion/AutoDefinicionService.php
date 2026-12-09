<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelReadException;
use Servicio\Prevalidacion\Excel\PlantillaMetadataReader;

/**
 * Tarea "Completar la preparación de las 52 plantillas oficiales": deriva
 * una definición GENÉRICA y DECLARATIVA (misma forma exacta que
 * `Servicio\Prevalidacion\Definiciones\*::get()` — `name`/`version`/
 * `sheets[]['name','required','columns'=>[...]]`) directamente del
 * archivo oficial REAL de una plantilla, para las plantillas que todavía
 * no tienen una definición curada a mano en `DefinicionesPorPlantilla`.
 *
 * NO es un segundo motor de validación: el array que devuelve `generar()`
 * se pasa EXACTAMENTE igual que cualquier definición curada a
 * `PrevalidationEngine::validate()` — los mismos `StructureValidator`,
 * `CompletenessValidator`, `FormatValidator`, etc. la procesan sin ningún
 * cambio, porque ya son puramente declarativos (ver auditoría de este
 * sprint). Esta clase solo construye el array; no valida nada ella misma.
 *
 * Qué SÍ se deriva de forma confiable del archivo real:
 * - Los nombres reales de hoja y de columna (ExcelReader, el mismo lector
 *   que usa el flujo de prevalidación en vivo — nunca se inventa un
 *   nombre de hoja o columna).
 * - La obligatoriedad de cada columna, a partir del comentario de Excel
 *   de su encabezado (`PlantillaMetadataReader`, el mismo mecanismo ya
 *   usado y probado para construir `InscritosTemplate` a mano — ver su
 *   docblock). Una columna sin comentario, o cuyo comentario no contiene
 *   la palabra "obligat(a/o)rio", queda `required => false`: nunca se
 *   inventa una obligatoriedad que el archivo no declara. Desde el Sprint
 *   6.2, si la nota es condicional según la clasificación documental
 *   (`ObligatoriedadDocumental`), tampoco es obligatoria absoluta.
 *
 * Qué SÍ se deriva desde el sprint "Nuevas reglas de validación para
 * Investigación, Internacionalización, Extensión y Bienestar":
 * - `max_length` (Regla 3): auditado contra las 22 plantillas oficiales
 *   reales de esos 4 módulos, el patrón "tipo(número)" del comentario
 *   (p. ej. "alfanumérico (30)") resultó ser consistente al 100% (358/358
 *   comentarios con palabra de tipo) — ver el docblock de
 *   `PlantillaMetadataReader::extraerLongitudMaxima()` para la evidencia
 *   completa. Antes de esa auditoría no se derivaba por falta de
 *   evidencia suficiente; ahora sí.
 * - `unique_within_sheet` (Regla 1): SOLO para la columna exacta
 *   hoja+nombre declarada en `CodigosUnicosPorPlantilla` — ver su
 *   docblock. A diferencia de `max_length`, esto NUNCA se deriva por
 *   patrón de nombre (dos hojas de la misma plantilla real pueden tener
 *   una columna con el mismo nombre y un significado distinto: clave
 *   única en una, referencia repetible en otra), así que exige esa
 *   declaración explícita, mínima y auditada por plantilla.
 *
 * Sprint 6.4 (6B-4): `type` se deriva SOLO de la declaración anclada de la
 * nota (`numérico (N)` -> `digits`, `tipo fecha (dd/mm/aaaa…` -> `date`),
 * con las exclusiones y los dominios de disparadores declarados en
 * `ObligatoriedadDocumental`. El valor se sigue leyendo como texto
 * (`read_as`), así que `digits` conserva los ceros iniciales. Lo que
 * sigue a continuación describe el criterio anterior para el resto.
 *
 * Qué sigue sin derivarse (queda como "configuración específica
 * pendiente", nunca inventado):
 * - `type` más estricto que texto, `allowed_values` (catálogos): el
 *   comentario de Excel describe el tipo en texto libre y, a diferencia
 *   de la longitud máxima, esta clase sigue declarando `'read_as' =>
 *   'text'` en toda columna generada para que el valor llegue siempre
 *   como string (ver `ExcelToDataAdapter`), así el tipo por defecto
 *   `'string'` de `FormatValidator` nunca rechaza un valor numérico real
 *   de Excel por "tipo inválido" — sin esto, una columna numérica sin
 *   `read_as: text` fallaría ese chequeo por pura casualidad de cómo
 *   PhpSpreadsheet entrega el valor, no por un error real del archivo.
 * - `participante_ref`/`comparar_con_participante` (validación transversal
 *   contra el maestro de Participantes) y `periodo_ref` (validación
 *   contra el periodo de la carga): requieren decidir qué columna
 *   representa el documento/nombre/apellido o el año/semestre, una
 *   decisión de negocio que no se puede inferir solo del nombre de la
 *   columna sin riesgo de equivocarse (p. ej. "ID_MUNICIPIO" no es un
 *   documento aunque empiece por "ID_").
 *   INC-003-A: por eso `participante_ref`/`comparar_con_participante` no se
 *   infieren, sino que se toman de la declaración cerrada por hoja
 *   `TransversalParticipantesDocumental` (aprobada por el propietario).
 * - La hoja INFO se incluye igual que las demás; su papel informativo y la
 *   existencia obligatoria de hojas y encabezados (`must_exist`) los
 *   declara después `EstructuraOficialDefinicion` (INC-001).
 *
 * Elegir `null` (en vez de lanzar una excepción) cuando el archivo no
 * existe o no se puede leer es deliberado: permite que el llamador
 * (`DefinicionesPorPlantilla::resolverParaPrevalidar()`) degrade con
 * normalidad al mensaje "sin definición" ya existente, sin convertir un
 * archivo oficial ilegible en un error técnico de la carga del usuario
 * (que es un problema distinto, de otra carga, no de esta).
 */
class AutoDefinicionService
{
    /**
     * INC-001: una hoja de datos sin encabezados ya no se descarta en
     * silencio (dejaba una definición incompleta, incluso solo con INFO, que
     * rechazaba todas las hojas oficiales del usuario): el archivo no sirve
     * como referencia y se devuelve `null`.
     *
     * @param array<string, array{headers: list<mixed>, rows: list<list<mixed>>}>|null $hojasCrudas
     *        lectura ya hecha de ese mismo archivo, para no releerlo
     * @return array{name:string,version:string,auto_generado:true,sheets:list<array<string,mixed>>}|null
     */
    public function generar(
        string $archivoAbsoluto,
        string $nombrePlantilla,
        ?string $slug = null,
        ?array $hojasCrudas = null
    ): ?array {
        if (!is_file($archivoAbsoluto)) {
            return null;
        }

        try {
            $hojasCrudas ??= (new ExcelReader())->read($archivoAbsoluto);
        } catch (ExcelReadException) {
            return null;
        }

        if ($hojasCrudas === []) {
            return null;
        }

        $lectorMetadata = new PlantillaMetadataReader();
        $sheets = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $encabezados = EstructuraOficialDefinicion::encabezados($hoja['headers']);

            if ($encabezados === []) {
                if (EstructuraOficialDefinicion::rolDeHoja((string) $nombreHoja) === EstructuraOficialDefinicion::ROL_DATOS) {
                    return null;
                }

                continue;
            }

            try {
                $metadata = $lectorMetadata->leerObligatoriedadDeEncabezados($archivoAbsoluto, $nombreHoja, $nombrePlantilla);
            } catch (ExcelReadException) {
                // Degradación segura: sin metadata disponible, ninguna
                // columna de esta hoja se marca obligatoria (nunca se
                // asume lo contrario de "no se pudo determinar").
                $metadata = [];
            }

            $codigosUnicos = CodigosUnicosPorPlantilla::paraSlug($slug);
            $columnas = [];

            foreach ($encabezados as $nombreColumna) {
                // Sprint 6.2: una nota «Obligatorio…» con condición documentada
                // no es obligatoriedad absoluta (ver ObligatoriedadDocumental).
                $columna = ObligatoriedadDocumental::aplicar([
                    'name' => $nombreColumna,
                    'required' => (bool) ($metadata[$nombreColumna]['required'] ?? false),
                    'read_as' => 'text',
                ], (string) $nombreHoja);

                $maxLength = $metadata[$nombreColumna]['max_length'] ?? null;

                if ($maxLength !== null) {
                    $columna['max_length'] = $maxLength;
                }

                // Sprint 6.4: tipo documental anclado a la nota y dominios de los
                // disparadores (ver PlantillaMetadataReader y ObligatoriedadDocumental).
                $tipo = $metadata[$nombreColumna]['type'] ?? null;

                if ($tipo !== null) {
                    $columna['type'] = $tipo;
                }

                $columna = ObligatoriedadDocumental::aplicarFormato($columna, (string) $nombreHoja);

                foreach ($codigosUnicos as $codigoUnico) {
                    if ($codigoUnico['hoja'] === (string) $nombreHoja && $codigoUnico['columna'] === $nombreColumna) {
                        $columna['unique_within_sheet'] = true;
                        break;
                    }
                }

                // INC-003-A: validación transversal declarada para esta hoja oficial.
                $columna = TransversalParticipantesDocumental::aplicar($columna, (string) $nombreHoja);

                $columnas[] = $columna;
            }

            $sheets[] = [
                'name' => (string) $nombreHoja,
                'required' => false,
                'columns' => $columnas,
            ];
        }

        if ($sheets === []) {
            return null;
        }

        return [
            'name' => $nombrePlantilla,
            'version' => 'auto',
            'auto_generado' => true,
            'sheets' => $sheets,
        ];
    }
}
