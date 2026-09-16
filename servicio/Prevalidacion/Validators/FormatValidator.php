<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class FormatValidator implements ValidatorInterface
{
    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $sheetDefinitions = $definition['sheets'] ?? [];

        foreach ($sheetDefinitions as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];

            if (!array_key_exists($sheetName, $data)) {
                continue;
            }

            $rows = $data[$sheetName];

            if (empty($rows)) {
                continue;
            }

            $columns = $sheetDefinition['columns'] ?? [];

            foreach ($rows as $index => $row) {

                $excelRow = $index + 2;

                foreach ($columns as $columnDefinition) {

                    $columnName = $columnDefinition['name'];

                    if (!array_key_exists($columnName, $row)) {
                        continue;
                    }

                    $value = $row[$columnName];

                    /*
                     * Los valores vacíos son responsabilidad
                     * de CompletenessValidator.
                     */
                    if ($value === null || $value === '') {
                        continue;
                    }

                    /*
                     * 1. Espacios al inicio o al final
                     */
                    if (is_string($value) && trim($value) !== $value) {

                        $result->addError(
                            new ValidationError(
                                code: 'FORMAT_UNNECESSARY_SPACES',
                                category: 'formato',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo {$columnName} contiene espacios al inicio o al final."
                            )
                        );
                    }

                    /*
                     * 2. Longitud máxima
                     */
                    if (
                        isset($columnDefinition['max_length']) &&
                        is_string($value) &&
                        mb_strlen($value) > $columnDefinition['max_length']
                    ) {
                        $maxLength = $columnDefinition['max_length'];

                        $result->addError(
                            new ValidationError(
                                code: 'FORMAT_MAX_LENGTH',
                                category: 'formato',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo {$columnName} supera la longitud máxima de {$maxLength} caracteres."
                            )
                        );
                    }

                    /*
                     * 3. Tipo de dato
                     */
                    $type = $columnDefinition['type'] ?? 'string';

                    $this->validateType(
                        $value,
                        $type,
                        $sheetName,
                        $excelRow,
                        $columnName,
                        $result
                    );

                    /*
                     * 4. Valores permitidos
                     */
                    if (isset($columnDefinition['allowed_values'])) {

                        $allowedValues = $columnDefinition['allowed_values'];

                        if (!in_array($value, $allowedValues, true)) {

                            $result->addError(
                                new ValidationError(
                                    code: 'FORMAT_INVALID_VALUE',
                                    category: 'formato',
                                    severity: 'error',
                                    sheet: $sheetName,
                                    row: $excelRow,
                                    column: $columnName,
                                    value: $value,
                                    message: "El valor del campo {$columnName} no está dentro de los valores permitidos."
                                )
                            );
                        }
                    }
                }
            }
        }
    }

    private function validateType(
        mixed $value,
        string $type,
        string $sheetName,
        int $row,
        string $column,
        PrevalidationResult $result
    ): void {
        $valid = match ($type) {

            'string' => is_string($value),

            'integer' => $this->isInteger($value),

            'decimal' => $this->isDecimal($value),

            'date' => $this->isDate($value),

            default => true,
        };

        if (!$valid) {

            $result->addError(
                new ValidationError(
                    code: 'FORMAT_INVALID_TYPE',
                    category: 'formato',
                    severity: 'error',
                    sheet: $sheetName,
                    row: $row,
                    column: $column,
                    value: $value,
                    message: "El campo {$column} no tiene el tipo de dato esperado: {$type}."
                )
            );
        }
    }

    private function isInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_INT) !== false;
        }

        return false;
    }

    private function isDecimal(mixed $value): bool
    {
        return is_int($value)
            || is_float($value)
            || (
                is_string($value)
                && is_numeric($value)
            );
    }

    private function isDate(mixed $value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        return strtotime($value) !== false;
    }
}
