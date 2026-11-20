<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class StructureValidator implements ValidatorInterface
{
    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $expectedSheets = $definition['sheets'] ?? [];

        foreach ($expectedSheets as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];
            $required = $sheetDefinition['required'] ?? false;

            /*
             * Verificar si la hoja existe
             */
            if (!array_key_exists($sheetName, $data)) {

                if ($required) {
                    $result->addError(
                        new ValidationError(
                            code: 'STRUCTURE_MISSING_SHEET',
                            category: 'estructura',
                            severity: 'error',
                            sheet: $sheetName,
                            message: "Falta la hoja obligatoria: {$sheetName}."
                        )
                    );
                }

                continue;
            }

            /*
             * Obtener encabezados encontrados
             */
            $rows = $data[$sheetName];

            if (empty($rows)) {
                continue;
            }

            // Sprint corrector "Precisión de filas...": $rows ya no es
            // necesariamente una lista contigua de base 0 (ver docblock de
            // ExcelToDataAdapter::adaptarHoja()) — se toma la primera fila
            // REALMENTE presente, sin asumir que su clave es 0.
            $headers = array_keys(reset($rows));

            /*
             * Verificar columnas esperadas
             */
            $expectedColumns = $sheetDefinition['columns'] ?? [];

            foreach ($expectedColumns as $columnDefinition) {

                $columnName = $columnDefinition['name'];
                $columnRequired = $columnDefinition['required'] ?? false;

                if (
                    $columnRequired &&
                    !in_array($columnName, $headers, true)
                ) {
                    $result->addError(
                        new ValidationError(
                            code: 'STRUCTURE_MISSING_COLUMN',
                            category: 'estructura',
                            severity: 'error',
                            sheet: $sheetName,
                            column: $columnName,
                            message: "Falta la columna obligatoria: {$columnName}."
                        )
                    );
                }
            }
        }
    }
}
