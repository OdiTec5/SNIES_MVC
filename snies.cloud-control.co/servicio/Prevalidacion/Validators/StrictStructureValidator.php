<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\MapaColumnas;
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
 * La hoja oficial INFO está declarada en la definición con el papel
 * informativo (`EstructuraOficialDefinicion`): no se rechaza y sus celdas
 * no se interpretan como columnas.
 *
 * INC-001: con `$mapa` también se revisan las columnas de las hojas sin
 * filas y la celda señalada es la física; sin él, se conserva el
 * comportamiento anterior.
 */
class StrictStructureValidator implements ValidatorInterface
{
    public function __construct(private readonly ?MapaColumnas $mapa = null)
    {
    }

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

            if (($hojasDeclaradas[$sheetName]['role'] ?? null) === EstructuraOficialDefinicion::ROL_INFORMACION) {
                continue;
            }

            $encabezados = $this->mapa?->encabezados((string) $sheetName);

            if ($encabezados === null) {
                if (empty($rows)) {
                    continue;
                }

                // Sprint corrector "Precisión de filas...": $rows ya no es
                // necesariamente una lista contigua de base 0 (ver docblock de
                // ExcelToDataAdapter::adaptarHoja()) — se toma la primera fila
                // REALMENTE presente, sin asumir que su clave es 0.
                $encabezados = array_map('strval', array_keys(reset($rows)));
            }

            $this->validarColumnasDeLaHoja((string) $sheetName, $hojasDeclaradas[$sheetName], $encabezados, $result);
        }
    }

    /**
     * @param array<string, mixed> $primeraFila Solo se necesitan sus
     *        claves (los encabezados reales, en el orden en que llegaron
     *        del archivo — ver `ExcelToDataAdapter`); da igual cuál fila
     *        de datos se use porque todas comparten las mismas claves.
     */
    private function validarColumnasDeLaHoja(string $sheetName, array $sheetDefinition, array $encabezados, PrevalidationResult $result): void
    {
        $columnasDeclaradas = array_column($sheetDefinition['columns'] ?? [], 'name');

        foreach ($encabezados as $posicion => $columnName) {

            if (in_array($columnName, $columnasDeclaradas, true)) {
                continue;
            }

            $celda = $this->mapa !== null
                ? $this->mapa->celda($sheetName, $columnName, 1)
                : $this->letraColumna($posicion) . '1';
            $ubicacion = $celda === null
                ? "hoja {$sheetName}"
                : 'columna ' . substr($celda, 0, -1) . " de la hoja {$sheetName}";

            $result->addError(
                new ValidationError(
                    code: 'STRUCTURE_UNEXPECTED_COLUMN',
                    category: 'estructura',
                    severity: 'error',
                    sheet: $sheetName,
                    column: (string) $columnName,
                    message: "La columna \"{$columnName}\" ({$ubicacion}) no está "
                        . 'definida en la plantilla oficial. Elimínela del archivo antes de volver a subirlo.',
                    cell: $celda,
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
