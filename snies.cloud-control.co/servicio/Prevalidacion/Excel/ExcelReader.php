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
     * INC-004-C: clave opcional de cada hoja leída con las fechas NATIVAS cuyo
     * formato de celda no es día/mes/año con año de cuatro dígitos (INC-009:
     * d o dd, m o mm, aaaa, con barra o guion uniforme):
     * [índice de fila de `rows` => [índice de columna => descripción del formato]].
     * Solo aparece si hay alguna; `ExcelToDataAdapter` la aplica a las columnas
     * de tipo fecha (las demás columnas no cambian).
     */
    public const CLAVE_FECHAS_FORMATO_NO_PERMITIDO = 'fechas_formato_no_permitido';

    /**
     * INC-PROD-001: celdas numéricas cuyo formato es exactamente el integrado
     * n.º 14 de Excel: [índice de fila de `rows` => [índice de columna => bool]].
     * `true`: fecha nativa sin hora; su valor en `rows` ya es la fecha real
     * (dd/mm/aaaa). `false`: fórmula, hora o número que no es una fecha; `rows`
     * solo tiene su texto visible, en orden mes/día. `ExcelToDataAdapter`
     * decide qué columnas lo tienen en cuenta.
     */
    public const CLAVE_FECHAS_FORMATO_CORTO = 'fechas_formato_corto';

    private const FORMATO_INTEGRADO_FECHA_CORTA = 14;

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
        $estilosFechaCorta = $this->estilosConFechaCorta($filePath);
        $hojas = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getTitle() === $hojaDeErrores) {
                continue;
            }

            $hojas[$sheet->getTitle()] = $this->leerHoja($sheet, $estilosFechaCorta);
        }

        return $hojas;
    }

    /**
     * INC-PROD-001: estilos de celda (posición en `cellXfs`, la misma que
     * `getXfIndex()`) que usan el formato integrado n.º 14. Se lee del archivo
     * porque PhpSpreadsheet no distingue ese formato de uno personalizado
     * «m/d/yyyy», que sigue sin admitirse. Un .xls no permite comprobarlo: lista vacía.
     *
     * @return array<int, true>
     */
    private function estilosConFechaCorta(string $filePath): array
    {
        $zip = new \ZipArchive();

        if ($zip->open($filePath, \ZipArchive::RDONLY) !== true) {
            return [];
        }

        $xml = $zip->getFromName('xl/styles.xml');
        $zip->close();
        $estilos = $xml === false ? false : @simplexml_load_string($xml, options: LIBXML_NONET);

        if ($estilos === false) {
            return [];
        }

        $indices = [];

        foreach ($estilos->xpath("//*[local-name()='cellXfs']/*[local-name()='xf']") ?: [] as $indice => $xf) {
            if ((int) $xf['numFmtId'] === self::FORMATO_INTEGRADO_FECHA_CORTA) {
                $indices[$indice] = true;
            }
        }

        return $indices;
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
     * @param array<int, true> $estilosFechaCorta INC-PROD-001: ver `estilosConFechaCorta()`.
     * @return array{headers: list<string>, rows: list<list<mixed>>, fechas_formato_no_permitido?: array<int, array<int, string>>, fechas_formato_corto?: array<int, array<int, bool>>}
     */
    private function leerHoja(Worksheet $sheet, array $estilosFechaCorta = []): array
    {
        // nullValue=null, calculateFormulas=true, formatData=true (para que
        // fechas/números lleguen como valores legibles, no como codificación
        // interna de Excel), returnCellRef=false (índices numéricos 0..n).
        $filas = $sheet->toArray(null, true, true, false);

        if ($filas === []) {
            return ['headers' => [], 'rows' => []];
        }

        [$fechasNoPermitidas, $fechasCortas] = $this->valoresNativosComoTextoDocumental($sheet, $filas, $estilosFechaCorta);

        $encabezados = array_map(
            static fn (mixed $valor): mixed => is_string($valor) ? trim($valor) : $valor,
            array_shift($filas)
        );

        $hoja = ['headers' => $encabezados, 'rows' => array_values($filas)];

        if ($fechasNoPermitidas !== []) {
            $hoja[self::CLAVE_FECHAS_FORMATO_NO_PERMITIDO] = $fechasNoPermitidas;
        }

        if ($fechasCortas !== []) {
            $hoja[self::CLAVE_FECHAS_FORMATO_CORTO] = $fechasCortas;
        }

        return $hoja;
    }

    /**
     * Valor real de las celdas numéricas NATIVAS (no calculadas), en el único
     * recorrido de celdas de la hoja. Con `formatData=true` llegaba el texto de
     * su formato visible. El archivo cargado no se modifica (solo se lee) y las
     * coordenadas no cambian. Las celdas de texto y las fórmulas quedan como antes.
     *
     * Fechas (corrección de 2026-11-30, `bdcec8f`, ajustada por INC-004-C): una
     * fecha nativa sin hora (serie entera ≥ 1, formato con día o año) se entrega
     * desde su valor real, respetando el calendario 1900/1904 del libro, como
     * dd/mm/aaaa o dd-mm-aaaa según el separador de su formato. Por decisión
     * expresa del propietario (INC-004-C, sustituye el criterio anterior de
     * aceptar la fecha nativa con cualquier presentación) el formato de celda
     * también debe ser día/mes/año: INC-009 admite d o dd y m o mm, siempre con
     * yyyy y el mismo separador (d/m/yyyy, dd/m/yyyy, d/mm/yyyy, dd/mm/yyyy y
     * sus equivalentes con guion). Si no lo es (d/m/aa, aaaa-mm-dd, m/d/aaaa,
     * separadores mezclados, el formato corto regional integrado 14, etc.), la
     * celda se registra en la clave CLAVE_FECHAS_FORMATO_NO_PERMITIDO con la
     * descripción de su formato, que se juzga a partir del código guardado en el
     * archivo (nunca de la configuración regional del servidor).
     *
     * Números (INC-004-B): un número nativo cuyo formato visible añade algo más
     * que dígitos (moneda, formato contable, separadores de miles, decimales o
     * notación científica de presentación) se entrega con su valor real: entero
     * exacto («2899923500», «-5000000») o decimal con punto y hasta 15 cifras
     * significativas, la precisión de Excel («1500.5»). Se conservan como antes:
     * el formato General y todo texto visible que ya es solo dígitos (incluidos
     * los rellenos con ceros, p. ej. «08001» con formato 00000), los porcentajes
     * (D-B2: 0,25 mostrado «25%» no se reinterpreta), las horas, las fórmulas y
     * los valores que no admiten una representación exacta sin exponente.
     *
     * @param list<list<mixed>> $filas Salida de toArray() (fila 1 = índice 0).
     * @param array<int, true> $estilosFechaCorta
     * @return array{0: array<int, array<int, string>>, 1: array<int, array<int, bool>>} por índice de `rows`: fechas
     *         nativas con formato no permitido y celdas con el formato integrado n.º 14 (ver CLAVE_FECHAS_FORMATO_CORTO)
     */
    private function valoresNativosComoTextoDocumental(Worksheet $sheet, array &$filas, array $estilosFechaCorta): array
    {
        $libro = $sheet->getParent();

        if ($libro === null) {
            return [[], []];
        }

        $formatos = [];
        $noPermitidas = [];
        $cortas = [];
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
                $xf = $celda->getXfIndex();
                $corta = isset($estilosFechaCorta[$xf]);

                if ($celda->getDataType() !== DataType::TYPE_NUMERIC || !is_numeric($valor)) {
                    if ($corta && $celda->getDataType() === DataType::TYPE_FORMULA && is_numeric($celda->getCalculatedValue())) {
                        $cortas[$fila - 2][$columna - 1] = false;
                    }

                    continue;
                }

                $formato = $formatos[$xf] ??= $this->describirFormato($libro->getCellXfByIndex($xf)->getNumberFormat());
                $numero = (float) $valor;

                if ($formato['fecha']) {
                    if ($numero < 1 || floor($numero) !== $numero) {
                        if ($corta) {
                            $cortas[$fila - 2][$columna - 1] = false;
                        }

                        continue; // con hora o fuera de rango: como antes (texto visible, inválido como fecha)
                    }

                    $fecha = Date::excelToDateTimeObject($numero);
                    $filas[$fila - 1][$columna - 1] = $fecha->format($formato['separador'] === '-' ? 'd-m-Y' : 'd/m/Y');

                    if ($formato['separador'] === null) {
                        $noPermitidas[$fila - 2][$columna - 1] = $fecha->format('d/m/Y') . " (fecha de Excel con formato de celda {$formato['descripcion']})";

                        if ($corta) {
                            $cortas[$fila - 2][$columna - 1] = true;
                        }
                    }

                    continue;
                }

                $visible = $filas[$fila - 1][$columna - 1];

                if ($formato['hora'] || $formato['porcentaje'] || (is_string($visible) && preg_match('/^[0-9]+$/', $visible) === 1)) {
                    continue;
                }

                $real = self::valorReal($valor);

                if ($real !== null) {
                    $filas[$fila - 1][$columna - 1] = $real;
                }
            }
        } finally {
            Date::setExcelCalendar($calendarioAnterior);
        }

        return [$noPermitidas, $cortas];
    }

    /**
     * @return array{fecha: bool, hora: bool, porcentaje: bool, separador: ?string, descripcion: string}
     */
    private function describirFormato(\PhpOffice\PhpSpreadsheet\Style\NumberFormat $formato): array
    {
        $codigo = (string) $formato->getFormatCode();
        // Sin literales entre comillas, corchetes ([$-es-CO], colores) ni escapes.
        $limpio = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $codigo);
        $esFechaHora = Date::isDateTimeFormat($formato);
        $esFecha = $esFechaHora && preg_match('/[dy]/i', (string) $limpio) === 1;

        // INC-004-C: solo la primera sección (números) y, en ella, día/mes/año con
        // año de cuatro dígitos (admite el prefijo de configuración regional y las
        // barras escapadas, que no cambian lo que se muestra). INC-009: día d o dd
        // y mes m o mm, con el mismo separador; nunca yy, orden año-mes-día ni
        // mes-día-año (el patrón exige que empiece por el día).
        $primera = strtolower(str_replace('\\', '', (string) preg_replace('/\[\$[^\]]*\]/', '', explode(';', $codigo)[0])));
        $separador = preg_match('/^dd?([\/-])mm?\1yyyy$/', $primera, $m) === 1 ? $m[1] : null;
        $integrado = $formato->getBuiltInFormatCode();

        return [
            'fecha' => $esFecha,
            'hora' => $esFechaHora && !$esFecha,
            'porcentaje' => str_contains((string) $limpio, '%'),
            'separador' => $separador,
            'descripcion' => $integrado !== false
                ? "integrado n.º {$integrado} de Excel" . ($integrado >= 14 && $integrado <= 22 ? ' (fecha corta según la configuración regional)' : '')
                : "«{$codigo}»",
        ];
    }

    /** Representación exacta del valor numérico guardado, sin formato; null si exigiría exponente. */
    private static function valorReal(int|float|string $valor): ?string
    {
        if (is_int($valor)) {
            return (string) $valor;
        }

        $numero = (float) $valor;

        if (!is_finite($numero)) {
            return null;
        }

        if (floor($numero) === $numero) {
            return abs($numero) < 1e18 ? sprintf('%.0F', $numero) : null;
        }

        // Hasta 15 cifras significativas (precisión de Excel), sin depender de la configuración regional.
        $texto = sprintf('%.15H', $numero);

        return stripos($texto, 'E') === false ? $texto : null;
    }
}
