<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint 3B: consistencia condicional por fila. Para cada columna que
 * declara `'empty_when' => ['column' => ..., 'in' => [...]]` (escrita
 * únicamente por `ReglasNegocioDefinicion`), exige que la celda esté
 * vacía en toda fila donde la condición se cumple — p. ej.
 * CODIGO_CONVENIO debe estar vacío cuando MOVILIDAD_POR_CONVENIO es "N".
 *
 * La obligatoriedad condicional (`required_when`) NO se evalúa aquí: es
 * responsabilidad de `CompletenessValidator`. Los valores permitidos de la
 * columna de control tampoco: se declaran con el mecanismo existente
 * `allowed_values` y los valida `FormatValidator`.
 *
 * Columna o hoja ausentes en el archivo: no se evalúa nada (las reglas de
 * estructura ya reportan esa ausencia). Celda Excel (Sprint 3D): solo
 * cuando se recibe `MapaColumnas`, que da la posición física real del
 * encabezado; sin mapa, o si el mapa no puede identificarla, queda null y
 * el error se identifica por hoja, fila real y encabezado.
 */
class CampoCondicionalValidator implements ValidatorInterface
{
    public function __construct(private readonly ?MapaColumnas $mapa = null)
    {
    }

    public function validate(array $data, array $definition, PrevalidationResult $result): void
    {
        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {
            $sheetName = $sheetDefinition['name'] ?? null;

            if ($sheetName === null || !array_key_exists($sheetName, $data)) {
                continue;
            }

            $columnas = [];

            foreach ($sheetDefinition['columns'] ?? [] as $columna) {
                if (isset($columna['name'], $columna['empty_when'])) {
                    $columnas[$columna['name']] = $columna['empty_when'];
                }
            }

            if ($columnas === []) {
                continue;
            }

            foreach ($data[$sheetName] as $index => $fila) {
                foreach ($columnas as $nombre => $condicion) {
                    if (!array_key_exists($nombre, $fila) || CondicionPorFila::estaVacio($fila[$nombre])) {
                        continue;
                    }

                    if (!CondicionPorFila::cumple($condicion, $fila)) {
                        continue;
                    }

                    $control = CondicionPorFila::columnaDeControl($condicion);

                    $result->addError(new ValidationError(
                        code: 'CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY',
                        category: 'consistencia',
                        severity: 'error',
                        sheet: $sheetName,
                        row: $index + 2,
                        column: $nombre,
                        value: $fila[$nombre],
                        message: "El campo {$nombre} debe estar vacío cuando {$control} es {$fila[$control]} "
                            . "(valor encontrado: {$this->texto($fila[$nombre])}).",
                        cell: $this->mapa?->celda($sheetName, $nombre, $index + 2),
                    ));
                }
            }
        }
    }

    private function texto(mixed $valor): string
    {
        return is_scalar($valor) ? (string) $valor : (string) json_encode($valor);
    }
}
