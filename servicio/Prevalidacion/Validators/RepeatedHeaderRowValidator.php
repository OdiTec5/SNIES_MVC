<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint "Ajuste final — Detección de encabezados repetidos en filas de
 * datos": detecta cuando el usuario copia por accidente la fila de
 * encabezados oficiales dentro del área de registros de una hoja.
 *
 * Deliberadamente un validador NUEVO y separado de `StrictStructureValidator`
 * (que detecta hojas/columnas SOBRANTES respecto a la definición, nunca
 * inspecciona el CONTENIDO de una fila) y de `UniqueCodeValidator` (que
 * exige una clave declarativa explícita por plantilla). Esta regla no
 * necesita ninguna declaración nueva por plantilla: usa exactamente los
 * mismos nombres de columna que la definición EFECTIVA (curada o
 * auto-generada) ya declara para esa hoja — la misma fuente de verdad que
 * ya usan todos los demás validadores, nunca los encabezados "crudos" de
 * otra hoja ni de otro archivo.
 *
 * Regla exacta: una fila se considera "encabezados repetidos" si, para
 * TODAS las columnas declaradas de su hoja (nunca solo la primera), el
 * valor de esa columna coincide con el propio nombre declarado de esa
 * columna. Si una sola columna no coincide, la fila no se flaguea — esto
 * es lo que garantiza, sin ningún porcentaje ni heurística, que una fila
 * legítima con un único valor que por casualidad coincide con el nombre
 * de una columna (p. ej. un código llamado igual que otra columna) nunca
 * se confunda con esto: haría falta que TODAS las columnas coincidieran a
 * la vez, lo que en la práctica solo ocurre si de verdad se pegaron los
 * encabezados.
 *
 * Sprint de seguridad "...", Hallazgo 4: la comparación por columna es
 * sensible a mayúsculas/minúsculas ÚNICAMENTE en el sentido de IGNORARLAS
 * (p. ej. "num_documento" sí coincide con "NUM_DOCUMENTO") — pero sigue
 * siendo una comparación EXACTA en todo lo demás (sin recortar espacios,
 * sin aproximaciones, sin coincidencia parcial ni fonética, y el valor
 * debe ser una cadena de texto: un valor numérico/nulo nunca puede
 * "coincidir" con un nombre de columna). Esto NO convierte la regla en un
 * comparador difuso: sigue exigiendo que TODAS las columnas declaradas
 * coincidan a la vez, con el mismo texto salvo mayúsculas, para flaguear
 * una fila.
 *
 * La comparación es por columna (no por el conjunto de valores de la
 * fila), así que una fila con los mismos textos de encabezado pero en un
 * orden distinto entre columnas nunca se flaguea: el valor de la columna
 * A tendría que ser igual al nombre de la columna A, no al de cualquier
 * otra columna.
 */
class RepeatedHeaderRowValidator implements ValidatorInterface
{
    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];

            if (!array_key_exists($sheetName, $data)) {
                continue;
            }

            $rows = $data[$sheetName];

            if (empty($rows)) {
                continue;
            }

            $columnasDeclaradas = array_column($sheetDefinition['columns'] ?? [], 'name');

            if ($columnasDeclaradas === []) {
                continue;
            }

            foreach ($rows as $index => $row) {

                if (!$this->esFilaDeEncabezadosRepetidos($columnasDeclaradas, $row)) {
                    continue;
                }

                $excelRow = $index + 2;

                $result->addError(
                    new ValidationError(
                        code: 'STRUCTURE_REPEATED_HEADER_ROW',
                        category: 'estructura',
                        severity: 'error',
                        sheet: $sheetName,
                        row: $excelRow,
                        message: "La fila {$excelRow} de la hoja {$sheetName} repite exactamente los encabezados "
                            . 'oficiales dentro del área de registros. Elimine esta fila antes de volver a subir el archivo.',
                        cell: $this->letraColumna(0) . $excelRow,
                    )
                );
            }
        }
    }

    /**
     * @param list<string> $columnasDeclaradas
     * @param array<string, mixed> $row
     */
    private function esFilaDeEncabezadosRepetidos(array $columnasDeclaradas, array $row): bool
    {
        foreach ($columnasDeclaradas as $columnName) {

            if (!array_key_exists($columnName, $row)) {
                return false;
            }

            $valor = $row[$columnName];

            if (!is_string($valor) || mb_strtolower($valor) !== mb_strtolower($columnName)) {
                return false;
            }
        }

        return true;
    }

    /** Mismo patrón que los demás validadores de este motor (ver FormatValidator). */
    private function letraColumna(int $indiceBase0): string
    {
        $n = $indiceBase0 + 1;
        $letra = '';

        while ($n > 0) {
            $n--;
            $letra = chr(65 + ($n % 26)) . $letra;
            $n = intdiv($n, 26);
        }

        return $letra;
    }
}
