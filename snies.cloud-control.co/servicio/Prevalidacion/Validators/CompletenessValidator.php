<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class CompletenessValidator implements ValidatorInterface
{
    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $sheetDefinitions = $definition['sheets'] ?? [];

        foreach ($sheetDefinitions as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];

            /*
             * Si la hoja no existe, ese problema
             * ya lo maneja StructureValidator.
             */
            if (!array_key_exists($sheetName, $data)) {
                continue;
            }

            $rows = $data[$sheetName];

            if (empty($rows)) {
                continue;
            }

            $columns = $sheetDefinition['columns'] ?? [];

            foreach ($rows as $index => $row) {

                /*
                 * Excel normalmente comienza los datos
                 * después de la fila de encabezados.
                 *
                 * Como nuestro array comienza en índice 0,
                 * sumamos 2 para obtener la fila real.
                 */
                $excelRow = $index + 2;

                foreach ($columns as $columnDefinition) {

                    $columnName = $columnDefinition['name'];

                    $required = $columnDefinition['required'] ?? false;

                    if (!$required) {
                        continue;
                    }

                    /*
                     * Si la columna ni siquiera existe,
                     * StructureValidator se encarga de ella.
                     */
                    if (!array_key_exists($columnName, $row)) {
                        continue;
                    }

                    $value = $row[$columnName];

                    /*
                     * Consideramos vacío:
                     *
                     * null
                     * ""
                     * espacios
                     */
                    if (
                        $value === null ||
                        (is_string($value) && trim($value) === '')
                    ) {
                        $result->addError(
                            new ValidationError(
                                code: 'COMPLETENESS_REQUIRED_EMPTY',
                                category: 'completitud',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo obligatorio {$columnName} está vacío."
                            )
                        );
                    }
                }
            }
        }
    }
}
