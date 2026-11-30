<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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
     * Debe coincidir exactamente con
     * `ExcelAnnotator::NOMBRE_RANGO_HOJA_ERRORES` — ver su docblock para
     * el detalle completo del mecanismo (Sprint "Nuevas reglas de
     * validación...", Regla 2).
     */
    private const NOMBRE_RANGO_HOJA_ERRORES = '_SNIES_HOJA_ERRORES';

    /**
     * LIB-C (SEG-007, PER-001): límites preventivos, medidos con
     * memory_limit=256M y max_execution_time=120 (AUDITORIA_TECNICA_FINAL,
     * 03_rendimiento.md): ~1 KB por celda al leer y al anotar; con 150.000
     * celdas declaradas el pico observado queda por debajo de ~200 MB. Las
     * celdas se cuentan por dimensión declarada (filas × columnas de cada
     * hoja), que es lo que materializa `toArray()`; una celda aislada lejos
     * de los datos (p. ej. XFD1048576) dispara el límite en lugar de hacer
     * recorrer un rango artificial de miles de millones de posiciones.
     * El contenido descomprimido se limita a 12 MB porque las cadenas largas
     * aumentan la memoria sin aumentar las celdas: con 135.000 celdas, 24,7 MB
     * de XML llevaron el anotado a 256 MB y 40,5 MB lo agotaron; los archivos
     * en el límite de celdas con textos normales ocupan ~10 MB. Las 57
     * plantillas oficiales declaran como máximo 62 columnas, 11 hojas y
     * 0,08 MB de XML.
     */
    public const MAX_CELDAS = 150000;
    public const MAX_COLUMNAS_POR_HOJA = 1000;
    public const MAX_HOJAS = 50;
    public const MAX_BYTES_DESCOMPRIMIDOS = 12 * 1024 * 1024;

    /**
     * @return array<string, array{headers: list<string>, rows: list<list<mixed>>}>
     */
    public function read(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new ExcelReadException('El archivo no existe en el almacenamiento.');
        }

        $this->comprobarLimites($filePath);

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (\Throwable $e) {
            throw new ExcelReadException(
                'No fue posible leer el archivo Excel: ' . $e->getMessage(),
                previous: $e
            );
        }

        $hojaDeErrores = $this->hojaDeErroresGeneradaPorElSistema($spreadsheet);
        $hojas = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getTitle() === $hojaDeErrores) {
                continue;
            }

            $hojas[$sheet->getTitle()] = $this->leerHoja($sheet);
        }

        return $hojas;
    }

    /**
     * LIB-C (SEG-007, PER-001): comprueba los límites preventivos ANTES de
     * cargar el libro. Usa solo metadatos: el tamaño descomprimido de las
     * entradas del contenedor (sin extraerlas) y `listWorksheetInfo()`, que
     * recorre el XML en flujo sin crear celdas. No trunca ni oculta nada: si
     * se supera un límite, el archivo completo se rechaza con un mensaje para
     * el usuario. También lo usa `ExcelAnnotator` antes de generar el anotado.
     *
     * @return int celdas declaradas en todo el libro
     * @throws ExcelLimiteException si se supera un límite
     * @throws ExcelReadException si el archivo no se puede inspeccionar
     */
    public function comprobarLimites(string $filePath): int
    {
        $zip = new \ZipArchive();

        // Un .xls (BIFF) no es un contenedor ZIP: solo aplica la comprobación por hojas.
        if ($zip->open($filePath, \ZipArchive::RDONLY) === true) {
            $bytes = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $bytes += (int) ($zip->statIndex($i)['size'] ?? 0);
            }

            $zip->close();

            if ($bytes > self::MAX_BYTES_DESCOMPRIMIDOS) {
                throw new ExcelLimiteException(sprintf(
                    'El archivo supera el tamaño máximo que se puede procesar de forma segura (%s MB de contenido; máximo %s MB)',
                    number_format($bytes / 1048576, 1, ',', '.'),
                    number_format(self::MAX_BYTES_DESCOMPRIMIDOS / 1048576, 0, ',', '.')
                ));
            }
        }

        try {
            $hojas = IOFactory::createReaderForFile($filePath)->listWorksheetInfo($filePath);
        } catch (\Throwable $e) {
            throw new ExcelReadException('No fue posible leer el archivo Excel: ' . $e->getMessage(), previous: $e);
        }

        if (count($hojas) > self::MAX_HOJAS) {
            throw new ExcelLimiteException(sprintf(
                'El archivo tiene %d hojas; el máximo que se puede procesar es %d',
                count($hojas),
                self::MAX_HOJAS
            ));
        }

        $celdas = 0;
        $detalle = [];

        foreach ($hojas as $hoja) {
            $filas = (int) $hoja['totalRows'];
            $columnas = (int) $hoja['totalColumns'];
            $nombre = (string) $hoja['worksheetName'];

            if ($columnas > self::MAX_COLUMNAS_POR_HOJA) {
                throw new ExcelLimiteException(sprintf(
                    'La hoja «%s» llega hasta la columna %s (%s columnas); el máximo es %s. Revise si hay datos o celdas '
                    . 'escritas lejos de la tabla y elimine las columnas sobrantes',
                    $nombre,
                    (string) $hoja['lastColumnLetter'],
                    number_format($columnas, 0, ',', '.'),
                    number_format(self::MAX_COLUMNAS_POR_HOJA, 0, ',', '.')
                ));
            }

            $celdas += $filas * $columnas;
            $detalle[] = sprintf('«%s»: %s filas × %s columnas', $nombre, number_format($filas, 0, ',', '.'), number_format($columnas, 0, ',', '.'));
        }

        if ($celdas > self::MAX_CELDAS) {
            throw new ExcelLimiteException(sprintf(
                'El archivo es demasiado grande para procesarlo de forma segura: ocupa %s celdas (%s); el máximo es %s. '
                . 'Divida la información en varios archivos o elimine filas y columnas sobrantes (incluidas celdas escritas '
                . 'lejos de la tabla)',
                number_format($celdas, 0, ',', '.'),
                implode('; ', $detalle),
                number_format(self::MAX_CELDAS, 0, ',', '.')
            ));
        }

        return $celdas;
    }

    /**
     * Reconoce la hoja de anotación de errores que el propio sistema
     * agrega al archivo descargado tras una prevalidación con errores
     * (ver `ExcelAnnotator::agregarHojaErrores()`), para que si el
     * usuario vuelve a subir ESE mismo archivo anotado, ninguna regla de
     * estructura la rechace como una hoja ajena a la plantilla oficial.
     *
     * Deliberadamente NO se reconoce por el título visible de la hoja
     * ("Errores"): se reconoce por un rango con nombre a nivel de libro
     * que solo `ExcelAnnotator` crea, así que un archivo oficial real que
     * coincidiera por casualidad en el nombre de una hoja nunca sería
     * tratado como la anotación del sistema, y un cambio futuro del
     * título visible tampoco rompería este reconocimiento.
     */
    private function hojaDeErroresGeneradaPorElSistema(Spreadsheet $spreadsheet): ?string
    {
        foreach ($spreadsheet->getNamedRanges() as $rango) {
            if ($rango->getName() === self::NOMBRE_RANGO_HOJA_ERRORES) {
                return $rango->getWorksheet()->getTitle();
            }
        }

        return null;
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

        $this->fechasNativasComoTextoDocumental($sheet, $filas);

        $encabezados = array_map(
            static fn (mixed $valor): mixed => is_string($valor) ? trim($valor) : $valor,
            array_shift($filas)
        );

        return ['headers' => $encabezados, 'rows' => array_values($filas)];
    }

    /**
     * Corrección de fechas (2026-11-30): una celda que en Excel es una FECHA
     * NATIVA (número de serie con formato de fecha) llegaba como el texto de
     * su formato VISIBLE (`formatData=true`): «1998-12-22» con formato
     * aaaa-mm-dd, «22/12/98» con d/m/aa, o «12/22/1998» con el formato corto
     * integrado 14, que Excel muestra según la configuración regional (en
     * español, 22/12/1998) pero PhpSpreadsheet presenta en orden de EE. UU.
     * El validador común solo admite dd/mm/aaaa o dd-mm-aaaa (las 52 notas
     * oficiales «tipo fecha (dd/mm/aaaa o dd-mm-aaaa)»), así que fechas reales
     * se marcaban como inválidas.
     *
     * El valor de una fecha nativa es la fecha, no su presentación: aquí se
     * entrega como dd/mm/aaaa. Solo fechas sin hora (serie entera ≥ 1) en un
     * formato con día o año, en celdas numéricas no calculadas; respeta el
     * calendario 1900/1904 del libro. Las celdas de texto (incluido
     * «1998-12-22» escrito como texto), los números con formato General, las
     * horas y las fórmulas quedan exactamente como antes. El archivo cargado
     * no se modifica (solo se lee) y las coordenadas no cambian.
     *
     * @param list<list<mixed>> $filas Salida de toArray() (fila 1 = índice 0).
     */
    private function fechasNativasComoTextoDocumental(Worksheet $sheet, array &$filas): void
    {
        $libro = $sheet->getParent();

        if ($libro === null) {
            return;
        }

        $esFormatoFecha = [];
        $calendarioAnterior = Date::getExcelCalendar();
        Date::setExcelCalendar($libro->getExcelCalendar());

        try {
            foreach ($sheet->getCellCollection()->getCoordinates() as $coordenada) {
                [$columna, $fila] = Coordinate::indexesFromString($coordenada);

                if ($fila < 2 || !isset($filas[$fila - 1]) || !array_key_exists($columna - 1, $filas[$fila - 1])) {
                    continue;
                }

                $celda = $sheet->getCell($coordenada);
                $valor = $celda->getValue();

                if ($celda->getDataType() !== DataType::TYPE_NUMERIC || !is_numeric($valor)
                    || (float) $valor < 1 || floor((float) $valor) !== (float) $valor) {
                    continue;
                }

                $xf = $celda->getXfIndex();

                if (!isset($esFormatoFecha[$xf])) {
                    $formato = $libro->getCellXfByIndex($xf)->getNumberFormat();
                    $codigo = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string) $formato->getFormatCode());
                    $esFormatoFecha[$xf] = Date::isDateTimeFormat($formato) && preg_match('/[dy]/i', (string) $codigo) === 1;
                }

                if ($esFormatoFecha[$xf]) {
                    $filas[$fila - 1][$columna - 1] = Date::excelToDateTimeObject((float) $valor)->format('d/m/Y');
                }
            }
        } finally {
            Date::setExcelCalendar($calendarioAnterior);
        }
    }
}
