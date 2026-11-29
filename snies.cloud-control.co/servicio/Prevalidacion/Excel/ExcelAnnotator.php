<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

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
     * @param list<array<string,mixed>> $detalles Misma forma que devuelve PrevalidationResultService::detalles().
     */
    public function anotar(string $rutaOriginal, array $detalles, string $rutaDestino): void
    {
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

        (new Xlsx($spreadsheet))->save($rutaDestino);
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

        $sheet->fromArray(self::ENCABEZADOS_HOJA_ERRORES, null, 'A1');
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
