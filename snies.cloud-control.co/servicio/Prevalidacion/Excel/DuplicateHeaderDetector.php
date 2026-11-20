<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 3.
 *
 * Causa raíz encontrada por el pentest y confirmada en esta auditoría:
 * `ExcelToDataAdapter::adaptarHoja()` construye cada fila como
 * `$registro[(string) $encabezado] = $valor` — un array ASOCIATIVO
 * indexado por el TEXTO del encabezado. Si dos columnas de la misma hoja
 * tienen el mismo texto de encabezado exacto, PHP las colapsa en UNA sola
 * clave (la última columna procesada sobrescribe a la anterior) — y esto
 * ocurre ANTES de que cualquier validador exista: ningún validador
 * (`StrictStructureValidator`, `CompletenessValidator`, etc.) puede ver
 * el problema, porque para cuando se ejecutan, la información ya se
 * perdió. Por eso esta clase NO es un `ValidatorInterface` más (esos
 * reciben `$data` ya adaptado, ya colapsado — demasiado tarde): recibe
 * directamente la salida CRUDA y POSICIONAL de `ExcelReader::read()`
 * (`list<string>` de encabezados, en el orden real del archivo, antes de
 * convertirse en claves de array), la única estructura que todavía
 * conserva ambas columnas como entidades distintas.
 *
 * Deliberadamente NO toca `ExcelToDataAdapter` (sigue sin saber nada de
 * validadores ni de `ValidationError`, exactamente como documenta su
 * propia clase) ni `ExcelReader` (sigue siendo un lector puro). El
 * llamador (`PrevalidacionController::ejecutar()`) ejecuta esta
 * detección ANTES de llamar a `ExcelToDataAdapter::adapt()`, usando los
 * mismos `ValidationError` que ya entienden `PrevalidationResult`,
 * `PrevalidationResultService` y `ExcelAnnotator` — sin inventar un
 * mecanismo de error paralelo.
 *
 * Alcance de la comparación (evaluado explícitamente, según lo pedido):
 * EXACTA, sensible a mayúsculas/minúsculas — NUNCA normalización más
 * amplia. Esto no es una elección arbitraria: la pérdida de datos real
 * ocurre por colisión de CLAVE DE ARRAY DE PHP, y las claves de array de
 * PHP (strings) son sensibles a mayúsculas — "CODIGO" y "codigo" NUNCA
 * colisionan como claves, así que NUNCA causan la pérdida silenciosa que
 * este hallazgo corrige. Tratarlas como duplicadas aquí no prevendría
 * ninguna pérdida de datos real: sería resolver un problema distinto (un
 * encabezado mal escrito que no coincide con la definición oficial), que
 * `StrictStructureValidator` ya cubre correctamente por su cuenta. No
 * hay evidencia de este caso en ninguna de las 22 plantillas oficiales
 * reales auditadas en el sprint anterior.
 *
 * Columnas con encabezado vacío o nulo NUNCA se consideran duplicadas
 * entre sí: `ExcelToDataAdapter::adaptarHoja()` las descarta explícitamente
 * (`if ($encabezado === null || $encabezado === '') continue;`) antes de
 * construir ninguna clave — nunca colisionan, con o sin esta corrección.
 */
class DuplicateHeaderDetector
{
    /**
     * @param array<string, array{headers: list<string>, rows: list<list<mixed>>}> $hojasCrudas Misma forma exacta que entrega ExcelReader::read().
     * @return list<ValidationError>
     */
    public function detectar(array $hojasCrudas): array
    {
        $errores = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $errores = array_merge($errores, $this->detectarEnHoja((string) $nombreHoja, $hoja['headers']));
        }

        return $errores;
    }

    /**
     * @param list<mixed> $encabezados Posicionales — el índice (0-based) es la posición REAL de Excel.
     * @return list<ValidationError>
     */
    private function detectarEnHoja(string $nombreHoja, array $encabezados): array
    {
        $errores = [];
        $primeraPosicionPorNombre = [];

        foreach ($encabezados as $indice => $encabezado) {

            if (!is_string($encabezado) || $encabezado === '') {
                continue;
            }

            if (!isset($primeraPosicionPorNombre[$encabezado])) {
                $primeraPosicionPorNombre[$encabezado] = $indice;

                continue;
            }

            $letraPrimera = $this->letraColumna($primeraPosicionPorNombre[$encabezado]);
            $letraActual = $this->letraColumna($indice);

            $errores[] = new ValidationError(
                code: 'STRUCTURE_DUPLICATE_HEADER',
                category: 'estructura',
                severity: 'error',
                sheet: $nombreHoja,
                row: 1,
                column: $encabezado,
                message: "El encabezado \"{$encabezado}\" está repetido en las columnas {$letraPrimera} y {$letraActual} "
                    . "de la hoja \"{$nombreHoja}\". Esto haría que una de las dos columnas sobrescriba silenciosamente "
                    . 'los datos de la otra sin ningún aviso. Corrija el archivo para que cada columna tenga un '
                    . 'encabezado único antes de volver a subirlo.',
                cell: $letraActual . '1',
            );
        }

        return $errores;
    }

    /** Mismo patrón que el resto de los validadores de este motor (ver FormatValidator). */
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
