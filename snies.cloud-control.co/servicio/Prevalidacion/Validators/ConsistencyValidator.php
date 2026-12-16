<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class ConsistencyValidator implements ValidatorInterface
{
    /** INC-PROD-001: `$mapa` solo da la celda del error de orden de fechas; sin él queda null. */
    public function __construct(private readonly ?MapaColumnas $mapa = null)
    {
    }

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

            $this->validarOrdenDeFechas($data[$sheetName], $sheetDefinition, $result);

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

    /**
     * INC-PROD-001: `no_anterior_a` — la fecha de la columna no puede ser
     * anterior a la de la columna indicada, en la misma fila (la misma fecha
     * es válida). Si alguna está vacía o no es una fecha válida no se compara:
     * ese caso ya lo informan CompletenessValidator o FormatValidator.
     *
     * @param array<int, array<string, mixed>> $filas
     * @param array<string, mixed> $hoja
     */
    private function validarOrdenDeFechas(array $filas, array $hoja, PrevalidationResult $result): void
    {
        foreach ($hoja['columns'] ?? [] as $columna) {
            if (!isset($columna['no_anterior_a'])) {
                continue;
            }

            $nombre = $columna['name'];
            $referencia = $columna['no_anterior_a'];

            foreach ($filas as $index => $fila) {
                $fecha = FormatValidator::fechaOrdenable(FormatValidator::sinEspaciosExteriores($fila[$nombre] ?? null));
                $minima = FormatValidator::fechaOrdenable(FormatValidator::sinEspaciosExteriores($fila[$referencia] ?? null));

                if ($fecha === null || $minima === null || $fecha >= $minima) {
                    continue;
                }

                $result->addError(new ValidationError(
                    code: 'CONSISTENCY_DATE_ORDER',
                    category: 'consistencia',
                    severity: 'error',
                    sheet: $hoja['name'],
                    row: $index + 2,
                    column: $nombre,
                    value: $fila[$nombre],
                    message: "La fecha de {$nombre} no puede ser anterior a la de {$referencia} ({$fila[$referencia]}).",
                    cell: $this->mapa?->celda($hoja['name'], $nombre, $index + 2),
                ));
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
