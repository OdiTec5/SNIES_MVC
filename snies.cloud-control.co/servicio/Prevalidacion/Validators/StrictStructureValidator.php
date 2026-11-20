<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar", Regla 2: a diferencia de `StructureValidator`
 * (que solo detecta lo que FALTA respecto a la definición oficial — nunca
 * se modifica, ver su docblock), esta clase detecta lo que SOBRA: cualquier
 * hoja o columna presente en el archivo subido que no esté declarada en la
 * definición oficial (curada o auto-generada).
 *
 * La hoja de anotación de errores que el propio sistema agrega al archivo
 * descargado (ver `ExcelAnnotator`) nunca llega a `$data`: `ExcelReader`
 * la excluye antes, por el mecanismo real que la genera (un rango con
 * nombre a nivel de libro), no por coincidencia de título — ver el
 * docblock de `ExcelReader::hojaDeErroresGeneradaPorElSistema()`. Por eso
 * esta clase no necesita ningún caso especial para ella: simplemente nunca
 * aparece en `$data`.
 *
 * Una hoja de control no tabular (p. ej. "INFO", presente en los archivos
 * oficiales reales auditados) SÍ está declarada por
 * `AutoDefinicionService` (como hoja opcional sin columnas obligatorias —
 * ver su docblock), así que tampoco se rechaza aquí: esta regla solo
 * actúa sobre lo que la definición EFECTIVA (la que realmente se usó para
 * esta prevalidación) no declara, nunca sobre una lista de nombres de hoja
 * fija en código.
 */
class StrictStructureValidator implements ValidatorInterface
{
    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $hojasDeclaradas = [];

        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {
            $hojasDeclaradas[$sheetDefinition['name']] = $sheetDefinition;
        }

        foreach ($data as $sheetName => $rows) {

            if (!array_key_exists($sheetName, $hojasDeclaradas)) {
                $result->addError(
                    new ValidationError(
                        code: 'STRUCTURE_UNEXPECTED_SHEET',
                        category: 'estructura',
                        severity: 'error',
                        sheet: $sheetName,
                        message: "La hoja \"{$sheetName}\" no está definida en la plantilla oficial. "
                            . 'Elimine esta hoja del archivo antes de volver a subirlo.',
                    )
                );

                continue;
            }

            if (empty($rows)) {
                continue;
            }

            // Sprint corrector "Precisión de filas...": $rows ya no es
            // necesariamente una lista contigua de base 0 (ver docblock de
            // ExcelToDataAdapter::adaptarHoja()) — se toma la primera fila
            // REALMENTE presente, sin asumir que su clave es 0.
            $this->validarColumnasDeLaHoja($sheetName, $hojasDeclaradas[$sheetName], reset($rows), $result);
        }
    }

    /**
     * @param array<string, mixed> $primeraFila Solo se necesitan sus
     *        claves (los encabezados reales, en el orden en que llegaron
     *        del archivo — ver `ExcelToDataAdapter`); da igual cuál fila
     *        de datos se use porque todas comparten las mismas claves.
     */
    private function validarColumnasDeLaHoja(string $sheetName, array $sheetDefinition, array $primeraFila, PrevalidationResult $result): void
    {
        $columnasDeclaradas = array_column($sheetDefinition['columns'] ?? [], 'name');
        $posicionesColumna = array_flip(array_keys($primeraFila));

        foreach ($primeraFila as $columnName => $valor) {

            if (in_array($columnName, $columnasDeclaradas, true)) {
                continue;
            }

            $letra = $this->letraColumna($posicionesColumna[$columnName]);

            $result->addError(
                new ValidationError(
                    code: 'STRUCTURE_UNEXPECTED_COLUMN',
                    category: 'estructura',
                    severity: 'error',
                    sheet: $sheetName,
                    column: (string) $columnName,
                    message: "La columna \"{$columnName}\" (columna {$letra} de la hoja {$sheetName}) no está "
                        . 'definida en la plantilla oficial. Elimínela del archivo antes de volver a subirlo.',
                    cell: $letra . '1',
                )
            );
        }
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
