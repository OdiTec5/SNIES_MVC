<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

/**
 * Sprint 3D: posición FÍSICA de cada encabezado (hoja -> encabezado ->
 * letra de columna Excel), construida a partir de la salida cruda de
 * `ExcelReader::read()` — la misma fuente posicional que ya usa
 * `DuplicateHeaderDetector`.
 *
 * Por qué existe: `ExcelToDataAdapter` construye filas asociativas por
 * encabezado y descarta las columnas con encabezado vacío, así que la
 * posición de una clave dentro de la fila adaptada NO es la columna real
 * del archivo cuando hay un encabezado vacío antes (p. ej. AÑO en A, B sin
 * encabezado, SEMESTRE en C: la posición adaptada de SEMESTRE es B, la
 * real es C). Los encabezados crudos sí conservan su índice original
 * (`toArray()` desde A1: índice 0 = columna A), y de ahí sale la letra.
 *
 * Normalización: la MISMA que aplica `ExcelToDataAdapter::adaptarHoja()`
 * para formar las claves de fila — se ignoran encabezados `null` y `''`
 * y el resto se usa como `(string)` (ExcelReader ya recortó los espacios
 * de los encabezados de texto). Así la clave que recibe un validador
 * coincide exactamente con la clave de este mapa.
 *
 * Nunca inventa una coordenada: `celda()` devuelve `null` si la hoja o el
 * encabezado no existen, si el encabezado aparece más de una vez en la
 * hoja (ambiguo) o si la fila no es válida. Puro: sin BD, sin archivos,
 * sin modificar los datos recibidos. Se construye una sola vez por
 * prevalidación (`PrevalidacionController::ejecutar()`). No depende de
 * PhpSpreadsheet: el motor y sus validadores siguen desacoplados de la
 * librería de lectura (ver docblock de `ExcelReader`).
 */
final class MapaColumnas
{
    /**
     * @param array<string, array<string, ?string>> $letras hoja => encabezado => letra (null = ambiguo)
     */
    private function __construct(private readonly array $letras)
    {
    }

    /**
     * @param array<string, array{headers?: list<mixed>}> $hojasCrudas salida de `ExcelReader::read()`
     */
    public static function desdeHojasCrudas(array $hojasCrudas): self
    {
        $letras = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $porEncabezado = [];

            foreach ($hoja['headers'] ?? [] as $indice => $encabezado) {
                if ($encabezado === null || $encabezado === '' || !is_int($indice) || $indice < 0) {
                    continue;
                }

                $clave = (string) $encabezado;

                // Repetido en la misma hoja: posición ambigua, nunca se elige una.
                $porEncabezado[$clave] = array_key_exists($clave, $porEncabezado)
                    ? null
                    : self::letraColumna($indice);
            }

            $letras[(string) $nombreHoja] = $porEncabezado;
        }

        return new self($letras);
    }

    /**
     * INC-001: encabezados físicos de una hoja, en su orden, aunque la hoja
     * no tenga filas de datos (los datos adaptados solo los conservan como
     * claves de cada fila). `null` si la hoja no existe en el archivo.
     *
     * @return list<string>|null
     */
    public function encabezados(string $hoja): ?array
    {
        return isset($this->letras[$hoja]) ? array_map('strval', array_keys($this->letras[$hoja])) : null;
    }

    /** Coordenada Excel exacta (p. ej. "N5") o null si no puede identificarse inequívocamente. */
    public function celda(string $hoja, string $columna, int $fila): ?string
    {
        if ($fila < 1) {
            return null;
        }

        $letra = $this->letras[$hoja][$columna] ?? null;

        return $letra === null ? null : $letra . $fila;
    }

    /**
     * Índice de columna base 0 -> letra Excel (0 = A, 25 = Z, 26 = AA...).
     * Mismo algoritmo que ya usan `DuplicateHeaderDetector` y
     * `FormatValidator`.
     */
    public static function letraColumna(int $indiceBase0): string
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
