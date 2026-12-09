<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Detecta lo que FALTA respecto a la definición: hojas, encabezados e
 * identidad de la plantilla.
 *
 * INC-001: además de `required`, exige lo marcado con `must_exist`
 * (`EstructuraOficialDefinicion`), que es independiente de que el contenido
 * sea obligatorio. `$mapa` aporta los encabezados físicos, también de las
 * hojas sin filas; sin él se conserva el comportamiento anterior (claves de
 * la primera fila). `$identidad` es la declarada en la hoja INFO del archivo
 * cargado; solo se compara si la definición conoce la del archivo oficial.
 */
class StructureValidator implements ValidatorInterface
{
    /** @param array{nombre?: ?string, codigo?: ?string}|null $identidad */
    public function __construct(
        private readonly ?MapaColumnas $mapa = null,
        private readonly ?array $identidad = null,
    ) {
    }

    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $this->validarIdentidad($definition, $result);

        $expectedSheets = $definition['sheets'] ?? [];

        foreach ($expectedSheets as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];
            $required = ($sheetDefinition['required'] ?? false) || ($sheetDefinition['must_exist'] ?? false);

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
            $headers = $this->mapa?->encabezados($sheetName);

            if ($headers === null) {
                if (empty($rows)) {
                    continue;
                }

                // Sprint corrector "Precisión de filas...": $rows ya no es
                // necesariamente una lista contigua de base 0 (ver docblock de
                // ExcelToDataAdapter::adaptarHoja()) — se toma la primera fila
                // REALMENTE presente, sin asumir que su clave es 0.
                $headers = array_keys(reset($rows));
            }

            /*
             * Verificar columnas esperadas
             */
            $expectedColumns = $sheetDefinition['columns'] ?? [];

            foreach ($expectedColumns as $columnDefinition) {

                $columnName = $columnDefinition['name'];
                $mustExist = $columnDefinition['must_exist'] ?? false;

                // Una hoja sin filas solo exige lo que la estructura oficial
                // declara; `required` es obligatoriedad de contenido.
                $columnRequired = $mustExist
                    || (!empty($rows) && ($columnDefinition['required'] ?? false));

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
                            message: $mustExist
                                ? "Falta la columna oficial {$columnName}. Conserve todas las columnas de la "
                                    . 'plantilla, aunque su contenido sea opcional.'
                                : "Falta la columna obligatoria: {$columnName}."
                        )
                    );
                }
            }
        }
    }

    private function validarIdentidad(array $definition, PrevalidationResult $result): void
    {
        $esperada = $definition['identidad'] ?? null;

        // Sin hoja INFO, el error que corresponde es el de hoja faltante.
        if ($esperada === null || $this->identidad === null) {
            return;
        }

        if (EstructuraOficialDefinicion::mismaIdentidad($esperada, $this->identidad)) {
            return;
        }

        $encontrada = EstructuraOficialDefinicion::identidadCompleta($this->identidad)
            ? "corresponde a \"{$this->identidad['nombre']}\" (código {$this->identidad['codigo']})"
            : 'no conserva el nombre y el código de la plantilla';

        $result->addError(new ValidationError(
            code: 'STRUCTURE_TEMPLATE_IDENTITY_MISMATCH',
            category: 'estructura',
            severity: 'error',
            sheet: EstructuraOficialDefinicion::HOJA_INFO,
            message: "La hoja INFO del archivo {$encontrada}, y la carga es de \"{$esperada['nombre']}\" "
                . "(código {$esperada['codigo']}). Use la plantilla oficial de esta carga y no modifique su hoja INFO."
        ));
    }
}
