<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar", Regla 1: ninguna columna es única por defecto —
 * solo las que la definición declara explícitamente con
 * `'unique_within_sheet' => true` (ver docblock de
 * `Servicio\Prevalidacion\CodigosUnicosPorPlantilla`, la única fuente que
 * hoy añade esa clave a una definición auto-generada). Esto es deliberado:
 * una columna repetida entre hojas de la misma plantilla (p. ej.
 * CODIGO_PROYECTO en una hoja de relación) nunca debe flaguearse — la
 * unicidad se exige únicamente DENTRO de la hoja declarada, nunca entre
 * hojas ni entre columnas distintas.
 *
 * Un valor vacío (null, "" o solo espacios) nunca se considera duplicado,
 * igual que el resto del motor (ver CompletenessValidator): la ausencia de
 * valor ya es responsabilidad de esa regla, no de esta. La comparación
 * recorta espacios al inicio/fin (FORMAT_UNNECESSARY_SPACES ya reporta ese
 * problema por separado) para no dejar pasar un duplicado real disfrazado
 * de " ABC123" vs "ABC123".
 */
class UniqueCodeValidator implements ValidatorInterface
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

            foreach ($sheetDefinition['columns'] ?? [] as $columnDefinition) {

                if (($columnDefinition['unique_within_sheet'] ?? false) !== true) {
                    continue;
                }

                $this->validarColumnaUnica($sheetName, $columnDefinition['name'], $rows, $result);
            }
        }
    }

    private function validarColumnaUnica(string $sheetName, string $columnName, array $rows, PrevalidationResult $result): void
    {
        $filaPorValor = [];

        foreach ($rows as $index => $row) {

            if (!array_key_exists($columnName, $row)) {
                continue;
            }

            $value = $row[$columnName];

            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            $excelRow = $index + 2;
            $clave = is_string($value) ? trim($value) : (string) $value;
            $posicionesColumna = array_flip(array_keys($row));
            $celda = $this->referenciaCelda($posicionesColumna[$columnName] ?? null, $excelRow);

            if (isset($filaPorValor[$clave])) {
                $result->addError(
                    new ValidationError(
                        code: 'DUPLICATE_UNIQUE_CODE',
                        category: 'duplicados',
                        severity: 'error',
                        sheet: $sheetName,
                        row: $excelRow,
                        column: $columnName,
                        value: $value,
                        message: "El valor \"{$value}\" del campo {$columnName} ya existe en la fila "
                            . "{$filaPorValor[$clave]} de la hoja {$sheetName} y debe ser único dentro de esta hoja.",
                        cell: $celda,
                    )
                );

                continue;
            }

            $filaPorValor[$clave] = $excelRow;
        }
    }

    /**
     * Misma lógica que `FormatValidator::referenciaCelda()`/`letraColumna()`
     * (sin una base compartida entre validadores en esta arquitectura — ver
     * su docblock para la limitación conocida de columnas con encabezado
     * vacío antes de la columna real).
     */
    private function referenciaCelda(?int $posicionColumnaBase0, int $excelRow): ?string
    {
        if ($posicionColumnaBase0 === null) {
            return null;
        }

        return $this->letraColumna($posicionColumnaBase0) . $excelRow;
    }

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
