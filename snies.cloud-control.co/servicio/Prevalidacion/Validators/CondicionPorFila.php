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
     * Sprint 6.3: además de `in`, admite `not_in` («valor distinto de…»):
     * se cumple solo si el valor de control está informado, pertenece al
     * `dominio` documentado (lista exacta de valores válidos, o patrón) y NO
     * está en `not_in`. Así un control vacío o inválido nunca exige el campo
     * dependiente (su propio error lo reporta quien corresponda).
     *
     * @param array{column?: mixed, in?: mixed, not_in?: mixed, dominio?: mixed} $condicion
     * @param array<string, mixed> $fila
     */
    public static function cumple(array $condicion, array $fila): bool
    {
        // Sprint 6.3 (cierre): conjunción de condiciones de la misma fila.
        if (array_key_exists('todas', $condicion)) {
            foreach (self::subcondiciones($condicion) as $sub) {
                if (!self::cumple($sub, $fila)) {
                    return false;
                }
            }

            return true;
        }

        // Sprint 6.3 (cierre): la columna de control existe y está vacía (mismo criterio de vacío).
        if (array_key_exists('vacia', $condicion)) {
            $columna = self::columnaVacia($condicion);

            return array_key_exists($columna, $fila) && self::estaVacio($fila[$columna]);
        }

        [$columna, $valores] = self::partes($condicion);

        if (!array_key_exists($columna, $fila)) {
            return false;
        }

        $valor = self::comoTexto($fila[$columna]);

        if ($valor === null) {
            return false;
        }

        if (!isset($condicion['not_in'])) {
            return in_array($valor, $valores, true);
        }

        return !self::estaVacio($valor)
            && self::enDominio($valor, $condicion['dominio'] ?? null)
            && !in_array($valor, $valores, true);
    }

    /** @param list<string>|string|null $dominio lista exacta o patrón (regex) de valores válidos */
    private static function enDominio(string $valor, mixed $dominio): bool
    {
        return match (true) {
            $dominio === null => true,
            is_array($dominio) => in_array($valor, $dominio, true),
            default => preg_match($dominio, $valor) === 1,
        };
    }

    /** Columna de control de una condición ya validada (la primera, en una conjunción). */
    public static function columnaDeControl(array $condicion): string
    {
        return match (true) {
            array_key_exists('todas', $condicion) => self::columnaDeControl(self::subcondiciones($condicion)[0]),
            array_key_exists('vacia', $condicion) => self::columnaVacia($condicion),
            default => self::partes($condicion)[0],
        };
    }

    /**
     * Texto de la condición cumplida para los mensajes: «X es V» (igual que
     * antes para `in`/`not_in`), «X está vacío» y, en una conjunción, sus
     * partes unidas por «y».
     *
     * @param array<string, mixed> $fila
     */
    public static function describir(array $condicion, array $fila): string
    {
        if (array_key_exists('todas', $condicion)) {
            return implode(' y ', array_map(static fn (array $sub) => self::describir($sub, $fila), self::subcondiciones($condicion)));
        }

        $columna = self::columnaDeControl($condicion);

        return array_key_exists('vacia', $condicion)
            ? "{$columna} está vacío"
            : "{$columna} es {$fila[$columna]}";
    }

    /** @return non-empty-list<array<string, mixed>> */
    private static function subcondiciones(array $condicion): array
    {
        $subs = $condicion['todas'];

        if (count($condicion) !== 1 || !is_array($subs) || $subs === [] || !array_is_list($subs)) {
            throw new \InvalidArgumentException('Condición "todas" mal formada: requiere solo una lista no vacía de condiciones.');
        }

        foreach ($subs as $sub) {
            if (!is_array($sub)) {
                throw new \InvalidArgumentException('Cada parte de "todas" debe ser una condición.');
            }
        }

        return $subs;
    }

    private static function columnaVacia(array $condicion): string
    {
        $columna = $condicion['column'] ?? null;

        if (!is_string($columna) || $columna === '' || $condicion['vacia'] !== true || count($condicion) !== 2) {
            throw new \InvalidArgumentException('Condición "vacia" mal formada: requiere "column" y "vacia" => true.');
        }

        return $columna;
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
        $valores = $condicion['in'] ?? $condicion['not_in'] ?? null;

        if (
            !is_string($columna) || $columna === '' || !is_array($valores) || $valores === []
            || (isset($condicion['in']) && isset($condicion['not_in']))
        ) {
            throw new \InvalidArgumentException('Condición por fila mal formada: requiere "column" y solo uno de "in" o "not_in".');
        }

        $dominio = $condicion['dominio'] ?? null;

        if ($dominio !== null && !is_array($dominio) && !(is_string($dominio) && @preg_match($dominio, '') !== false)) {
            throw new \InvalidArgumentException('El "dominio" de una condición debe ser una lista de valores o un patrón válido.');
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
