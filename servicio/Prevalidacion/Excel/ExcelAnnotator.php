<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Genera una copia del archivo original de una carga, con los errores y
 * advertencias de su prevalidación marcados visualmente, para que el
 * usuario pueda corregirlos y volver a subir el archivo.
 *
 * Es la SEGUNDA clase de la aplicación que toca PhpSpreadsheet directamente
 * (la primera es ExcelReader, que solo LEE). Esta solo ESCRIBE una copia
 * nueva — nunca modifica el archivo original de la carga.
 *
 * Dos mecanismos, complementarios:
 * 1. Cada detalle que trae una celda calculada (`celda`, p. ej. "F3" — hoy
 *    solo la calcula FormatValidator) se resalta en esa celda exacta, con
 *    un comentario con el mensaje.
 * 2. TODOS los detalles (tengan o no una celda calculada — p. ej.
 *    STRUCTURE_MISSING_SHEET o PARTICIPANTE_NO_ENCONTRADO no la tienen)
 *    se listan en una hoja nueva "Errores" al final del archivo, para que
 *    ningún hallazgo dependa de que el resaltado sea visible.
 */
class ExcelAnnotator
{
    private const COLOR_ERROR = 'FFC7CE'; // rojo claro (paleta estándar de Excel para "no válido")
    private const COLOR_ADVERTENCIA = 'FFEB9C'; // amarillo claro

    /**
     * @param list<array<string,mixed>> $detalles Misma forma que devuelve PrevalidationResultService::detalles().
     */
    public function anotar(string $rutaOriginal, array $detalles, string $rutaDestino): void
    {
        $spreadsheet = IOFactory::load($rutaOriginal);

        foreach ($detalles as $detalle) {
            $this->resaltarCelda($spreadsheet, $detalle);
        }

        $this->agregarHojaErrores($spreadsheet, $detalles);

        $directorio = dirname($rutaDestino);

        if (!is_dir($directorio) && !mkdir($directorio, 0755, true) && !is_dir($directorio)) {
            throw new \RuntimeException('No fue posible preparar el almacenamiento de reportes.');
        }

        (new Xlsx($spreadsheet))->save($rutaDestino);
    }

    /**
     * @param array<string,mixed> $detalle
     */
    private function resaltarCelda(\PhpOffice\PhpSpreadsheet\Spreadsheet $spreadsheet, array $detalle): void
    {
        $hoja = $detalle['hoja'] ?? null;
        $celda = $detalle['celda'] ?? null;

        if ($hoja === null || $celda === null) {
            return;
        }

        $sheet = $spreadsheet->getSheetByName((string) $hoja);

        if ($sheet === null) {
            return;
        }

        $color = ($detalle['tipo'] ?? 'error') === 'advertencia' ? self::COLOR_ADVERTENCIA : self::COLOR_ERROR;

        $sheet->getStyle((string) $celda)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB($color);

        $texto = (string) ($detalle['mensaje'] ?? '');
        $comentario = $sheet->getComment((string) $celda);
        $comentario->getText()->createTextRun($texto);
        $comentario->setWidth('220pt');
        $comentario->setHeight('80pt');
    }

    /**
     * @param list<array<string,mixed>> $detalles
     */
    private function agregarHojaErrores(\PhpOffice\PhpSpreadsheet\Spreadsheet $spreadsheet, array $detalles): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Errores');

        $encabezados = ['Tipo', 'Código', 'Categoría', 'Hoja', 'Fila', 'Celda', 'Columna/Campo', 'Mensaje', 'Valor actual'];
        $sheet->fromArray($encabezados, null, 'A1');
        $sheet->getStyle('A1:I1')->getFont()->setBold(true);

        $fila = 2;

        foreach ($detalles as $detalle) {
            $sheet->fromArray([
                $detalle['tipo'] ?? '',
                $detalle['codigo'] ?? '',
                $detalle['categoria'] ?? '',
                $detalle['hoja'] ?? '',
                $detalle['fila'] ?? '',
                $detalle['celda'] ?? '',
                $detalle['campo'] ?? $detalle['columna'] ?? '',
                $detalle['mensaje'] ?? '',
                $detalle['valor_actual'] ?? '',
            ], null, 'A' . $fila);
            $fila++;
        }

        if ($detalles === []) {
            $sheet->fromArray(['Esta prevalidación no encontró errores ni advertencias.'], null, 'A2');
        }

        foreach (range('A', 'I') as $columna) {
            $sheet->getColumnDimension($columna)->setAutoSize(true);
        }
    }
}
