<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class CompletenessValidator implements ValidatorInterface
{
    /**
     * `$mapa` (opcional) solo aporta la celda física exacta de los errores:
     * condicional (Sprint 3D) y original `COMPLETENESS_REQUIRED_EMPTY`
     * (INC-001). Sin mapa, o si la posición es ambigua, no llevan celda.
     */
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

                    /*
                     * Sprint 3B: obligatoriedad condicional por fila. Si la
                     * columna declara `required_when` (solo lo escribe
                     * ReglasNegocioDefinicion), esa condición determina si
                     * la columna es obligatoria EN ESTA FILA; `required`
                     * se conserva en la definición pero no se usa para
                     * ella. Sin `required_when`, el comportamiento es
                     * exactamente el original.
                     */
                    $condicion = $columnDefinition['required_when'] ?? null;

                    $required = $condicion !== null
                        ? CondicionPorFila::cumple($condicion, $row)
                        : ($columnDefinition['required'] ?? false);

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
                        if ($condicion !== null) {
                            $control = CondicionPorFila::columnaDeControl($condicion);

                            $result->addError(
                                new ValidationError(
                                    code: 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY',
                                    category: 'completitud',
                                    severity: 'error',
                                    sheet: $sheetName,
                                    row: $excelRow,
                                    column: $columnName,
                                    value: $value,
                                    message: "El campo {$columnName} es obligatorio cuando {$control} es {$row[$control]}.",
                                    cell: $this->mapa?->celda($sheetName, $columnName, $excelRow),
                                )
                            );

                            continue;
                        }

                        $result->addError(
                            new ValidationError(
                                code: 'COMPLETENESS_REQUIRED_EMPTY',
                                category: 'completitud',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo obligatorio {$columnName} está vacío.",
                                cell: $this->mapa?->celda($sheetName, $columnName, $excelRow),
                            )
                        );
                    }
                }
            }
        }
    }
}
