<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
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
 *
 * INC-001 — descargas sucesivas: si el archivo ya venía anotado por el
 * sistema, primero se retira ESA anotación y después se escribe la actual,
 * de modo que solo hay una hoja "Errores" y solo se ven los errores vigentes.
 * Se retira únicamente lo que el sistema puede reconocer como suyo:
 * - la hoja: rango con nombre del sistema Y sus encabezados exactos;
 * - el comentario: autor del sistema, y texto sin cambios desde que se
 *   escribió (si el usuario lo editó, se conserva como suyo);
 * - el resaltado: se devuelve el relleno original guardado en la propia
 *   marca, solo si la celda conserva el color del sistema.
 * El autor del comentario y el nombre definido acompañan a la celda cuando
 * el usuario inserta o elimina filas. Un comentario que ya existía (oficial
 * o del usuario) nunca se modifica: en esa celda solo se resalta, y la marca
 * del relleno original va en un nombre definido. Las anotaciones de
 * versiones anteriores no llevan marca y por eso no se retiran.
 */
class ExcelAnnotator
{
    private const COLOR_ERROR = 'FFC7CE'; // rojo claro (paleta estándar de Excel para "no válido")
    private const COLOR_ADVERTENCIA = 'FFEB9C'; // amarillo claro

    /**
     * Sprint "Nuevas reglas de validación...", Regla 2: marca la hoja de
     * errores con un rango con nombre a nivel de libro (no con el TÍTULO
     * visible "Errores", que el usuario podría coincidir con una hoja
     * oficial futura, o que podría cambiar). `ExcelReader::read()` busca
     * este mismo nombre exacto (ver su constante
     * `NOMBRE_RANGO_HOJA_ERRORES`, que debe coincidir con esta) para
     * excluir esta hoja de los datos entregados al motor de prevalidación
     * cuando el usuario descarga el archivo anotado y lo vuelve a subir —
     * así ninguna de las 4 reglas (ni ninguna futura) necesita saber que
     * esta hoja existe. Verificado empíricamente que un rango con nombre
     * sobrevive guardar/recargar el .xlsx (a diferencia del "codeName" de
     * la hoja, que PhpSpreadsheet reescribe al guardar).
     */
    private const NOMBRE_RANGO_HOJA_ERRORES = '_SNIES_HOJA_ERRORES';

    private const ENCABEZADOS_HOJA_ERRORES = ['Tipo', 'Código', 'Categoría', 'Hoja', 'Fila', 'Celda', 'Columna/Campo', 'Mensaje', 'Valor actual'];

    /** Autor de los comentarios del sistema: MARCA|huella del texto|relleno original. */
    private const MARCA_COMENTARIO = 'SNIES_MVC';

    /** Nombre definido de una celda resaltada que ya tenía comentario: PREFIJO + número + '_' + relleno original. */
    private const PREFIJO_RELLENO = '_SNIES_RELLENO_';

    /**
     * LIB-C (PER-001): presupuesto de memoria del anotado, medido en el flujo
     * HTTP con 256 MB: ~30 MB + 1,1 KB por celda + 8-9 KB por hallazgo (cada
     * uno añade un comentario y una fila de 9 celdas en «Errores»). Unidades =
     * celdas declaradas + PESO_HALLAZGO × hallazgos; 165.000 ≈ 215 MB. Por
     * encima se rechaza de forma controlada (el detalle sigue en la página).
     */
    public const PESO_HALLAZGO = 8;
    public const MAX_UNIDADES_ANOTADO = 165000;

    /**
     * @param list<array<string,mixed>> $detalles Misma forma que devuelve PrevalidationResultService::detalles().
     */
    public function anotar(string $rutaOriginal, array $detalles, string $rutaDestino): void
    {
        // LIB-C (PER-001): mismos límites preventivos que la lectura y presupuesto del
        // anotado (celdas + hallazgos), antes de cargar el libro.
        $celdas = (new ExcelReader())->comprobarLimites($rutaOriginal);
        $unidades = $celdas + self::PESO_HALLAZGO * count($detalles);

        if ($unidades > self::MAX_UNIDADES_ANOTADO) {
            throw new ExcelLimiteException(sprintf(
                'el libro ocupa %s celdas y la prevalidación tiene %s hallazgos, lo que supera la capacidad de generación '
                . 'segura del archivo anotado (%s unidades; máximo %s)',
                number_format($celdas, 0, ',', '.'),
                number_format(count($detalles), 0, ',', '.'),
                number_format($unidades, 0, ',', '.'),
                number_format(self::MAX_UNIDADES_ANOTADO, 0, ',', '.')
            ));
        }

        $spreadsheet = IOFactory::load($rutaOriginal);

        $this->retirarHojaErroresAnterior($spreadsheet);
        $this->retirarResaltadosAnteriores($spreadsheet);

        // Una celda puede tener varios hallazgos: se marca una sola vez.
        $porCelda = [];

        foreach ($detalles as $detalle) {
            $porCelda[($detalle['hoja'] ?? '') . '!' . ($detalle['celda'] ?? '')][] = $detalle;
        }

        foreach ($porCelda as $hallazgos) {
            $this->resaltarCelda($spreadsheet, $hallazgos);
        }

        $this->agregarHojaErrores($spreadsheet, $detalles);

        $directorio = dirname($rutaDestino);

        if (!is_dir($directorio) && !mkdir($directorio, 0755, true) && !is_dir($directorio)) {
            throw new \RuntimeException('No fue posible preparar el almacenamiento de reportes.');
        }

        $this->guardarDeFormaAtomica($spreadsheet, $rutaDestino);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * LIB-C (PER-002): se escribe en un temporal único del mismo directorio
     * (no público) y solo se publica con `rename()` tras comprobar que el
     * contenedor está completo; si algo falla, o el proceso termina de forma
     * inesperada, el temporal se elimina y el destino anterior no se toca.
     * Sin precálculo de fórmulas: las fórmulas originales no se ejecutan al
     * generar la copia (Excel las recalcula al abrirla).
     */
    private function guardarDeFormaAtomica(Spreadsheet $spreadsheet, string $rutaDestino): void
    {
        $temporal = dirname($rutaDestino) . '/.' . basename($rutaDestino) . '.' . bin2hex(random_bytes(8)) . '.tmp';
        register_shutdown_function(static function () use ($temporal): void {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        });

        try {
            $escritor = new Xlsx($spreadsheet);
            $escritor->setPreCalculateFormulas(false);
            $escritor->save($temporal);

            // Sin aviso de PHP (incluiría rutas físicas): el fallo se informa con la excepción.
            if (!$this->contenedorCompleto($temporal) || !@rename($temporal, $rutaDestino)) {
                throw new \RuntimeException('No fue posible completar el archivo anotado.');
            }
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /** Contenedor ZIP íntegro con las partes mínimas de un .xlsx. */
    private function contenedorCompleto(string $ruta): bool
    {
        $zip = new \ZipArchive();

        if ($zip->open($ruta, \ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $completo = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();

        return $completo;
    }

    /**
     * Retira la hoja de errores de una descarga anterior. Exige las dos
     * señales del sistema: si el rango se moviera a una hoja oficial, esta no
     * tendría los encabezados y no se elimina.
     */
    private function retirarHojaErroresAnterior(Spreadsheet $spreadsheet): void
    {
        foreach ($spreadsheet->getNamedRanges() as $rango) {
            if ($rango->getName() !== self::NOMBRE_RANGO_HOJA_ERRORES) {
                continue;
            }

            $hoja = $rango->getWorksheet();
            $spreadsheet->removeNamedRange($rango->getName());

            if ($hoja !== null && $hoja->rangeToArray('A1:I1')[0] === self::ENCABEZADOS_HOJA_ERRORES) {
                $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($hoja));
            }
        }
    }

    private function retirarResaltadosAnteriores(Spreadsheet $spreadsheet): void
    {
        foreach ($spreadsheet->getAllSheets() as $hoja) {
            foreach ($hoja->getComments() as $celda => $comentario) {
                $marca = explode('|', $comentario->getAuthor());

                if (count($marca) !== 3 || $marca[0] !== self::MARCA_COMENTARIO) {
                    continue;
                }

                $this->restaurarRelleno($hoja, (string) $celda, $marca[2]);

                if ($this->huella($comentario->getText()->getPlainText()) === $marca[1]) {
                    $hoja->removeComment((string) $celda);
                } else {
                    $comentario->setAuthor('');
                }
            }
        }

        foreach ($spreadsheet->getNamedRanges() as $rango) {
            if (!str_starts_with($rango->getName(), self::PREFIJO_RELLENO)) {
                continue;
            }

            // Al recargar, el rango incluye la hoja: 'D'!$D$2.
            $celda = str_replace('$', '', substr((string) strrchr('!' . $rango->getRange(), '!'), 1));
            $hoja = $rango->getWorksheet();

            if ($hoja !== null && preg_match('/^[A-Z]{1,3}[0-9]+$/', $celda) === 1) {
                $partes = explode('_', substr($rango->getName(), strlen(self::PREFIJO_RELLENO)), 2);
                $this->restaurarRelleno($hoja, $celda, $partes[1] ?? '');
            }

            $spreadsheet->removeNamedRange($rango->getName());
        }
    }

    /**
     * @param non-empty-list<array<string,mixed>> $hallazgos todos los de una misma celda
     */
    private function resaltarCelda(Spreadsheet $spreadsheet, array $hallazgos): void
    {
        $nombreHoja = $hallazgos[0]['hoja'] ?? null;
        $celda = (string) ($hallazgos[0]['celda'] ?? '');

        if ($nombreHoja === null || $celda === '') {
            return;
        }

        $hoja = $spreadsheet->getSheetByName((string) $nombreHoja);

        if ($hoja === null) {
            return;
        }

        // Sprint 6.1: el color lo decide el hallazgo más grave, no el orden en
        // que llegaron. Un error activo siempre deja la celda en rojo; solo
        // advertencias, en amarillo. Los mensajes van primero los errores.
        $hayError = false;

        foreach ($hallazgos as $hallazgo) {
            $hayError = $hayError || ($hallazgo['tipo'] ?? 'error') !== 'advertencia';
        }

        $color = $hayError ? self::COLOR_ERROR : self::COLOR_ADVERTENCIA;
        usort($hallazgos, static fn (array $a, array $b): int
            => (($a['tipo'] ?? 'error') === 'advertencia') <=> (($b['tipo'] ?? 'error') === 'advertencia'));
        $relleno = $hoja->getStyle($celda)->getFill();
        $original = $this->codificarRelleno($relleno);

        $relleno->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);

        // Un comentario que ya estaba (oficial o del usuario) no se toca.
        if (isset($hoja->getComments()[$celda])) {
            $nombre = self::PREFIJO_RELLENO . (count($spreadsheet->getNamedRanges()) + 1) . '_' . $original;
            $spreadsheet->addNamedRange(new NamedRange($nombre, $hoja, '$' . preg_replace('/(?<=[A-Z])(?=\d)/', '$', $celda)));

            return;
        }

        $texto = implode("\n", array_map(static fn (array $d): string => (string) ($d['mensaje'] ?? ''), $hallazgos));
        $comentario = $hoja->getComment($celda);
        $comentario->getText()->createTextRun($texto);
        $comentario->setAuthor(self::MARCA_COMENTARIO . '|' . $this->huella($texto) . '|' . $original);
        $comentario->setWidth('220pt');
        $comentario->setHeight('80pt');
    }

    /** Solo si la celda conserva el color del sistema: si el usuario lo cambió, es suyo. */
    private function restaurarRelleno(Worksheet $hoja, string $celda, string $codificado): void
    {
        $partes = explode('.', $codificado);
        $relleno = $hoja->getStyle($celda)->getFill();

        if (
            count($partes) !== 4
            || $relleno->getFillType() !== Fill::FILL_SOLID
            || !in_array($relleno->getStartColor()->getRGB(), [self::COLOR_ERROR, self::COLOR_ADVERTENCIA], true)
        ) {
            return;
        }

        $relleno->setFillType($partes[0])->setRotation((float) str_replace('m', '-', $partes[3]));
        $relleno->getStartColor()->setARGB($partes[1]);
        $relleno->getEndColor()->setARGB($partes[2]);
    }

    /** Solo letras, dígitos y puntos: también debe servir dentro de un nombre definido. */
    private function codificarRelleno(Fill $relleno): string
    {
        return implode('.', [
            $relleno->getFillType() ?? Fill::FILL_NONE,
            $relleno->getStartColor()->getARGB(),
            $relleno->getEndColor()->getARGB(),
            str_replace('-', 'm', (string) (int) $relleno->getRotation()),
        ]);
    }

    /**
     * LIB-C (SEG-005): cada valor de la hoja «Errores» (valor del usuario,
     * mensaje, nombre de hoja…) se escribe como TEXTO explícito; `fromArray()`
     * convertía en fórmula cualquier cadena que empezara por «=». Solo el
     * número de fila, cuando es un entero, se escribe como número.
     *
     * @param list<mixed> $valores
     */
    private function escribirFila(Worksheet $sheet, int $fila, array $valores): void
    {
        foreach (array_values($valores) as $i => $valor) {
            $celda = Coordinate::stringFromColumnIndex($i + 1) . $fila;

            if (is_int($valor)) {
                $sheet->setCellValueExplicit($celda, $valor, DataType::TYPE_NUMERIC);
            } else {
                $sheet->setCellValueExplicit($celda, (string) ($valor ?? ''), DataType::TYPE_STRING);
            }
        }
    }

    private function huella(string $texto): string
    {
        return substr(hash('sha256', trim((string) preg_replace('/\s+/u', ' ', $texto))), 0, 16);
    }
    /**
     * @param list<array<string,mixed>> $detalles
     */
    private function agregarHojaErrores(Spreadsheet $spreadsheet, array $detalles): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Errores');
        $spreadsheet->addNamedRange(new NamedRange(self::NOMBRE_RANGO_HOJA_ERRORES, $sheet, '$A$1'));

        $this->escribirFila($sheet, 1, self::ENCABEZADOS_HOJA_ERRORES);
        $sheet->getStyle('A1:I1')->getFont()->setBold(true);

        $fila = 2;

        foreach ($detalles as $detalle) {
            $this->escribirFila($sheet, $fila, [
                $detalle['tipo'] ?? '',
                $detalle['codigo'] ?? '',
                $detalle['categoria'] ?? '',
                $detalle['hoja'] ?? '',
                // Número de fila como número (como antes); cualquier otro valor, como texto.
                ctype_digit((string) ($detalle['fila'] ?? '')) ? (int) $detalle['fila'] : ($detalle['fila'] ?? ''),
                $detalle['celda'] ?? '',
                $detalle['campo'] ?? $detalle['columna'] ?? '',
                $detalle['mensaje'] ?? '',
                $detalle['valor_actual'] ?? '',
            ]);
            $fila++;
        }

        if ($detalles === []) {
            $this->escribirFila($sheet, 2, ['Esta prevalidación no encontró errores ni advertencias.']);
        }

        foreach (range('A', 'I') as $columna) {
            $sheet->getColumnDimension($columna)->setAutoSize(true);
        }
    }
}
