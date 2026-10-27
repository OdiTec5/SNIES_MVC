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
 *   inventa una obligatoriedad que el archivo no declara.
 *
 * Qué deliberadamente NO se deriva (queda como "configuración específica
 * pendiente", nunca inventado):
 * - `type` más estricto que texto, `max_length`, `allowed_values`
 *   (catálogos): el comentario de Excel describe esto en texto libre, sin
 *   un formato lo bastante uniforme entre plantillas para parsearlo con
 *   confianza (p. ej. "alfanumérico (30)" vs "numérico (6)" vs
 *   "alfabético (1)") — un parseo equivocado inventaría una regla de
 *   negocio. Toda columna generada declara `'read_as' => 'text'` para que
 *   el valor llegue siempre como string (ver `ExcelToDataAdapter`), así
 *   el tipo por defecto `'string'` de `FormatValidator` nunca rechaza un
 *   valor numérico real de Excel por "tipo inválido" — sin esto, una
 *   columna numérica sin `read_as: text` fallaría ese chequeo por pura
 *   casualidad de cómo PhpSpreadsheet entrega el valor, no por un error
 *   real del archivo.
 * - `participante_ref`/`comparar_con_participante` (validación transversal
 *   contra el maestro de Participantes) y `periodo_ref` (validación
 *   contra el periodo de la carga): requieren decidir qué columna
 *   representa el documento/nombre/apellido o el año/semestre, una
 *   decisión de negocio que no se puede inferir solo del nombre de la
 *   columna sin riesgo de equivocarse (p. ej. "ID_MUNICIPIO" no es un
 *   documento aunque empiece por "ID_").
 * - Las hojas de control no tabulares (p. ej. "INFO", presente en todos
 *   los archivos oficiales auditados con una sola celda de instrucciones)
 *   se incluyen igual, como una hoja opcional con una sola columna
 *   opcional: no se excluyen por nombre porque no hay ninguna garantía de
 *   que todas las plantillas llamen igual a su hoja de control (ver
 *   sección 3 de la tarea: "no asumir"). Esto es inofensivo: al ser
 *   `required => false` en hoja y columna, nunca genera un error.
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
     * @return array{name:string,version:string,auto_generado:true,sheets:list<array<string,mixed>>}|null
     */
    public function generar(string $archivoAbsoluto, string $nombrePlantilla): ?array
    {
        if (!is_file($archivoAbsoluto)) {
            return null;
        }

        try {
            $hojasCrudas = (new ExcelReader())->read($archivoAbsoluto);
        } catch (ExcelReadException) {
            return null;
        }

        if ($hojasCrudas === []) {
            return null;
        }

        $lectorMetadata = new PlantillaMetadataReader();
        $sheets = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $encabezados = $this->encabezadosValidos($hoja['headers']);

            if ($encabezados === []) {
                continue;
            }

            try {
                $metadata = $lectorMetadata->leerObligatoriedadDeEncabezados($archivoAbsoluto, $nombreHoja);
            } catch (ExcelReadException) {
                // Degradación segura: sin metadata disponible, ninguna
                // columna de esta hoja se marca obligatoria (nunca se
                // asume lo contrario de "no se pudo determinar").
                $metadata = [];
            }

            $columnas = [];

            foreach ($encabezados as $nombreColumna) {
                $columnas[] = [
                    'name' => $nombreColumna,
                    'required' => (bool) ($metadata[$nombreColumna]['required'] ?? false),
                    'read_as' => 'text',
                ];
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

    /**
     * @param list<mixed> $encabezadosCrudos
     * @return list<string>
     */
    private function encabezadosValidos(array $encabezadosCrudos): array
    {
        $vistos = [];
        $resultado = [];

        foreach ($encabezadosCrudos as $encabezado) {
            if (!is_string($encabezado)) {
                continue;
            }

            $nombre = trim($encabezado);

            if ($nombre === '' || isset($vistos[$nombre])) {
                continue;
            }

            $vistos[$nombre] = true;
            $resultado[] = $nombre;
        }

        return $resultado;
    }
}
