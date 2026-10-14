<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lee un archivo Excel con PhpSpreadsheet y lo entrega como estructura
 * plana (encabezados + filas posicionales), sin ningún conocimiento del
 * motor de prevalidación. Es la clase que usa el flujo REAL de
 * prevalidación para tocar PhpSpreadsheet; todo lo demás en ese flujo
 * (adaptador, motor, validadores) trabaja con arrays planos. Existen
 * otras dos clases en este mismo namespace que también tocan
 * PhpSpreadsheet directamente pero para tareas fuera del flujo de
 * lectura/validación: `ExcelAnnotator` (escribe una copia con los
 * errores marcados, Sprint 4H) y `PlantillaMetadataReader` (lectura
 * offline de metadata de encabezados, Sprint 4H.2).
 *
 * Cualquier fallo de lectura (archivo corrupto, formato no soportado,
 * archivo inexistente) se traduce en ExcelReadException — un error
 * TÉCNICO, nunca un error de datos.
 */
class ExcelReader
{
    /**
     * @return array<string, array{headers: list<string>, rows: list<list<mixed>>}>
     */
    public function read(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new ExcelReadException('El archivo no existe en el almacenamiento.');
        }

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (\Throwable $e) {
            throw new ExcelReadException(
                'No fue posible leer el archivo Excel: ' . $e->getMessage(),
                previous: $e
            );
        }

        $hojas = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $hojas[$sheet->getTitle()] = $this->leerHoja($sheet);
        }

        return $hojas;
    }

    /**
     * Lectura ACOTADA de una sola hoja, restringida a un subconjunto de
     * columnas (identificadas por su nombre de encabezado) y, opcionalmente,
     * a un número máximo de filas de datos. Complementa a read() — no lo
     * sustituye ni lo modifica — para casos donde cargar TODAS las columnas
     * de una hoja muy grande en memoria no es viable (ver auditoría Sprint
     * 4E/4F: cargar las 20 columnas x 170.112 filas del maestro de
     * Participantes agota 1GB de memoria; cargar solo las columnas
     * necesarias con un IReadFilter no lo hace).
     *
     * Devuelve exactamente la misma forma que produce read() por hoja
     * (['headers' => ..., 'rows' => ...]), para poder alimentar
     * ExcelToDataAdapter::adapt() sin ningún cambio.
     *
     * @param list<string> $columnas Nombres de encabezado a conservar (las demás columnas del archivo se ignoran).
     * @return array{headers: list<string>, rows: list<list<mixed>>}
     */
    public function leerColumnas(string $filePath, string $nombreHoja, array $columnas, ?int $limiteFilas = null): array
    {
        if (!is_file($filePath)) {
            throw new ExcelReadException('El archivo no existe en el almacenamiento.');
        }

        try {
            $letrasColumnas = $this->resolverLetrasDeColumna($filePath, $nombreHoja, $columnas);

            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadFilter($this->filtroPorColumnasYFilas($letrasColumnas, $limiteFilas));
            $spreadsheet = $reader->load($filePath);
        } catch (ExcelReadException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ExcelReadException(
                'No fue posible leer el archivo Excel: ' . $e->getMessage(),
                previous: $e
            );
        }

        $sheet = $spreadsheet->getSheetByName($nombreHoja);

        if ($sheet === null) {
            throw new ExcelReadException("La hoja \"{$nombreHoja}\" no existe en el archivo.");
        }

        return $this->leerHoja($sheet);
    }

    /**
     * @param list<string> $columnas
     * @return array<string, string> nombre de encabezado => letra de columna
     */
    private function resolverLetrasDeColumna(string $filePath, string $nombreHoja, array $columnas): array
    {
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row === 1;
            }
        });

        $spreadsheet = $reader->load($filePath);
        $sheet = $spreadsheet->getSheetByName($nombreHoja);

        if ($sheet === null) {
            throw new ExcelReadException("La hoja \"{$nombreHoja}\" no existe en el archivo.");
        }

        $encabezados = $sheet->toArray(null, true, true, true)[1] ?? [];
        $letras = [];

        foreach ($columnas as $nombreBuscado) {
            $letra = array_search($nombreBuscado, $encabezados, true);

            if ($letra === false) {
                throw new ExcelReadException("La columna \"{$nombreBuscado}\" no existe en la hoja \"{$nombreHoja}\".");
            }

            $letras[$nombreBuscado] = (string) $letra;
        }

        return $letras;
    }

    /**
     * @param array<string, string> $letrasColumnas
     */
    private function filtroPorColumnasYFilas(array $letrasColumnas, ?int $limiteFilas): IReadFilter
    {
        $columnas = array_values($letrasColumnas);
        $ultimaFila = $limiteFilas !== null ? 1 + $limiteFilas : null;

        return new class($columnas, $ultimaFila) implements IReadFilter {
            public function __construct(
                private array $columnas,
                private ?int $ultimaFila
            ) {
            }

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                if ($this->ultimaFila !== null && $row > $this->ultimaFila) {
                    return false;
                }

                return $row === 1 || in_array($columnAddress, $this->columnas, true);
            }
        };
    }

    /**
     * @return array{headers: list<string>, rows: list<list<mixed>>}
     */
    private function leerHoja(Worksheet $sheet): array
    {
        // nullValue=null, calculateFormulas=true, formatData=true (para que
        // fechas/números lleguen como valores legibles, no como codificación
        // interna de Excel), returnCellRef=false (índices numéricos 0..n).
        $filas = $sheet->toArray(null, true, true, false);

        if ($filas === []) {
            return ['headers' => [], 'rows' => []];
        }

        $encabezados = array_map(
            static fn (mixed $valor): mixed => is_string($valor) ? trim($valor) : $valor,
            array_shift($filas)
        );

        return ['headers' => $encabezados, 'rows' => array_values($filas)];
    }
}
