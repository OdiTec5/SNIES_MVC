<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

/**
 * Sprint 3B: evaluador genérico de condiciones declaradas sobre la MISMA
 * fila. No conoce ninguna regla de negocio concreta (convenios, fuentes de
 * financiación...): esas reglas se declaran en
 * `Servicio\Prevalidacion\ReglasNegocioDefinicion`, que es quien escribe
 * en la definición de una columna claves como:
 *
 *     'required_when' => ['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['S']]
 *     'empty_when'    => ['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['N']]
 *
 * Una condición se cumple únicamente cuando la columna de control existe en
 * la fila y su valor coincide EXACTAMENTE (comparación estricta de texto,
 * sin recortar espacios ni cambiar mayúsculas/minúsculas) con uno de los
 * valores de `in`. Es deliberadamente el mismo criterio que aplica
 * `FormatValidator` con `allowed_values` (`in_array(..., true)`): un valor
 * que ese mecanismo rechaza como inválido ("s", "X", " S", "01", "1.0")
 * nunca activa una condición, así que un valor de control inválido no
 * produce errores derivados en los campos dependientes.
 *
 * Distingue la ausencia de valor del valor numérico 0: `null`, `''` y un
 * texto compuesto solo por espacios son "vacío" (mismo criterio que
 * `CompletenessValidator`); `0`/`'0'` es un valor informado.
 */
final class CondicionPorFila
{
    /**
     * @param array{column?: mixed, in?: mixed} $condicion
     * @param array<string, mixed> $fila
     */
    public static function cumple(array $condicion, array $fila): bool
    {
        [$columna, $valores] = self::partes($condicion);

        if (!array_key_exists($columna, $fila)) {
            return false;
        }

        $valor = self::comoTexto($fila[$columna]);

        return $valor !== null && in_array($valor, $valores, true);
    }

    /** Columna de control de una condición ya validada. */
    public static function columnaDeControl(array $condicion): string
    {
        return self::partes($condicion)[0];
    }

    /**
     * Espacios en blanco: espacio, tabulación, saltos de línea y los espacios
     * Unicode (p. ej. el no separable U+00A0). Criterio único de "vacío" y de
     * longitud para los validadores (Sprint 4, regla 04).
     */
    public const ESPACIOS = '[\s\p{Z}\x{0085}]';

    /** Vacío = null, '' o solo espacios en blanco. El valor 0 (int o '0') NO es vacío. */
    public static function estaVacio(mixed $valor): bool
    {
        return $valor === null || (is_string($valor) && preg_match('/^' . self::ESPACIOS . '*$/u', $valor) === 1);
    }

    /**
     * Una condición mal formada es un error de programación de quien la
     * declaró, no un dato del archivo: se rechaza en vez de evaluarse como
     * "no cumple" (lo que dejaría de exigir un campo en silencio).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function partes(array $condicion): array
    {
        $columna = $condicion['column'] ?? null;
        $valores = $condicion['in'] ?? null;

        if (!is_string($columna) || $columna === '' || !is_array($valores) || $valores === []) {
            throw new \InvalidArgumentException('Condición por fila mal formada: requiere "column" y "in".');
        }

        foreach ($valores as $valor) {
            if (!is_string($valor)) {
                throw new \InvalidArgumentException('Los valores de una condición por fila deben declararse como texto.');
            }
        }

        return [$columna, array_values($valores)];
    }

    /**
     * Solo texto e int tienen una representación exacta comparable. Un
     * float o cualquier otro tipo nunca activa una condición.
     */
    private static function comoTexto(mixed $valor): ?string
    {
        if (is_string($valor)) {
            return $valor;
        }

        if (is_int($valor)) {
            return (string) $valor;
        }

        return null;
    }
}
