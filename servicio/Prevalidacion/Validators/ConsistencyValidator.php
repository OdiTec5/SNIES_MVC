<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class ConsistencyValidator implements ValidatorInterface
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

            $relations = $sheetDefinition['relations'] ?? [];

            foreach ($relations as $relation) {

                $targetSheet = $relation['target_sheet'];

                if (!array_key_exists($targetSheet, $data)) {
                    continue;
                }

                $localColumns = $relation['local_columns'];
                $targetColumns = $relation['target_columns'];

                $targetRows = $data[$targetSheet];

                /*
                 * Construir un índice de los valores
                 * existentes en la hoja principal.
                 */
                $targetKeys = [];

                foreach ($targetRows as $targetRow) {

                    $key = $this->buildKey(
                        $targetRow,
                        $targetColumns
                    );

                    if ($key !== null) {
                        $targetKeys[$key] = true;
                    }
                }

                /*
                 * Revisar cada registro de la hoja
                 * que contiene la relación.
                 */
                foreach ($data[$sheetName] as $index => $localRow) {

                    $excelRow = $index + 2;

                    $localKey = $this->buildKey(
                        $localRow,
                        $localColumns
                    );

                    /*
                     * Si la clave está vacía, esa situación
                     * corresponde a Completitud.
                     */
                    if ($localKey === null) {
                        continue;
                    }

                    if (!isset($targetKeys[$localKey])) {

                        $column = implode(
                            ', ',
                            $localColumns
                        );

                        $result->addError(
                            new ValidationError(
                                code: 'CONSISTENCY_REFERENCE_NOT_FOUND',
                                category: 'consistencia',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $column,
                                value: $localKey,
                                message: "El registro relacionado no existe en la hoja {$targetSheet}."
                            )
                        );
                    }
                }
            }
        }
    }

    private function buildKey(
        array $row,
        array $columns
    ): ?string {
        $values = [];

        foreach ($columns as $column) {

            if (!array_key_exists($column, $row)) {
                return null;
            }

            $value = $row[$column];

            if ($value === null) {
                return null;
            }

            if (is_string($value)) {
                $value = trim($value);
            }

            if ($value === '') {
                return null;
            }

            $values[] = (string) $value;
        }

        return implode('|', $values);
    }
}
