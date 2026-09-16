<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lee un archivo Excel con PhpSpreadsheet y lo entrega como estructura
 * plana (encabezados + filas posicionales), sin ningún conocimiento del
 * motor de prevalidación. Es la ÚNICA clase de esta aplicación que toca
 * PhpSpreadsheet directamente; todo lo demás trabaja con arrays planos.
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
