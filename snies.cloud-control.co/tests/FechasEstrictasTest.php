<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * INC-004-C: formato documental estricto «tipo fecha (dd/mm/aaaa o dd-mm-aaaa)»
 * para fechas nativas (valor real + formato de celda) y de texto. Decisión
 * expresa del propietario: sustituye el criterio anterior de aceptar una fecha
 * nativa con cualquier presentación visual. Datos sintéticos.
 */
class FechasEstrictasTest extends TestCase
{
    use LibroOficialTrait;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    /** Matriz C de la autorización (valor visible, tipo de celda, resultado). */
    public function test_matriz_de_fechas(): void
    {
        $n = static fn (string $iso, string|int $formato) => ['n', $iso, $formato];
        $t = static fn (string $texto) => ['t', $texto, null];
        $casos = [
            ['26/09/2025 nativa', $n('2025-09-26', 'dd/mm/yyyy'), true],
            ['26-09-2025 nativa', $n('2025-09-26', 'dd-mm-yyyy'), true],
            ['26/9/25 nativa', $n('2025-09-26', 'd/m/yy'), false],
            ['26/09/25 nativa', $n('2025-09-26', 'dd/mm/yy'), false],
            ['26/9/2025 nativa', $n('2025-09-26', 'dd/m/yyyy'), false],
            ['1/09/2025 nativa', $n('2025-09-01', 'd/mm/yyyy'), false],
            ['2025-09-26 nativa', $n('2025-09-26', 'yyyy-mm-dd'), false],
            ['formato corto regional 14', $n('2025-09-26', 14), false],
            ['26/09/2025 texto', $t('26/09/2025'), true],
            ['26-09-2025 texto', $t('26-09-2025'), true],
            ['26/9/25 texto', $t('26/9/25'), false],
            ['26/09/25 texto', $t('26/09/25'), false],
            ['26/9/2025 texto', $t('26/9/2025'), false],
            ['1/9/2025 texto', $t('1/9/2025'), false],
            ['2025-09-26 texto', $t('2025-09-26'), false],
            ['26/09-2025 texto', $t('26/09-2025'), false],
            ['31/02/2025 texto', $t('31/02/2025'), false],
            ['29/02/2025 texto', $t('29/02/2025'), false],
            ['29/02/2024 texto', $t('29/02/2024'), true],
            ['22/10/ 2025 texto', $t('22/10/ 2025'), false],
            ['espacios exteriores texto', $t(" 26/09/2025 \n"), true],
            ['fecha con hora nativa', ['h', '2025-09-26 10:30', 'dd/mm/yyyy hh:mm'], false],
            ['fecha nativa con hora 00:00 y formato con hora', $n('2025-09-26', 'dd/mm/yyyy hh:mm'), false],
            ['fecha con hora texto', $t('26/09/2025 10:30'), false],
        ];

        $errores = $this->validar(array_column($casos, 1));

        foreach ($casos as $i => [$etiqueta, , $valida]) {
            $fila = $i + 2;
            self::assertSame($valida ? [] : ['FORMAT_INVALID_TYPE'], $errores[$fila] ?? [], "{$etiqueta} (fila {$fila})");
        }
    }

    /** Obligatoria vacía: completitud (no formato); 1904: fecha real y formato evaluados igual. */
    public function test_vacia_y_calendario_1904(): void
    {
        self::assertSame([2 => ['COMPLETENESS_REQUIRED_EMPTY']], $this->validar([['t', '', null]]));
        self::assertSame([3 => ['FORMAT_INVALID_TYPE']], $this->validar([['n', '2025-09-26', 'dd/mm/yyyy'], ['n', '2025-09-26', 'd/m/yy']], Date::CALENDAR_MAC_1904));
        $crudo = (new ExcelReader())->read($this->ultimo);
        self::assertSame('26/09/2025', $crudo['H']['rows'][0][0], 'Serie 1904 interpretada como 26/09/2025.');
    }

    /** Anotado: la celda incorrecta en rojo con el mensaje en «Errores», aunque traiga un comentario y un relleno de otra herramienta; formato original intacto. */
    public function test_anotado_con_marcas_externas_previas(): void
    {
        $ruta = $this->libro([['n', '2025-09-26', 'd/m/yy'], ['n', '2025-09-26', 'dd/mm/yyyy']], function ($hoja) {
            $hoja->getComment('A2')->getText()->createTextRun('Mensaje de otra herramienta');
            $hoja->getStyle('A2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEC001');
        });
        $huella = hash_file('sha256', $ruta);
        [$resultado] = $this->resultado($ruta);
        $detalles = array_map(static fn ($e) => ['tipo' => 'error', 'codigo' => $e->code, 'categoria' => $e->category, 'hoja' => $e->sheet, 'fila' => $e->row,
            'celda' => $e->cell, 'columna' => $e->column, 'campo' => $e->column, 'mensaje' => $e->message, 'valor_actual' => (string) $e->value], $resultado->errors());
        $detalles[] = ['tipo' => 'advertencia', 'codigo' => 'ADV_PRUEBA', 'categoria' => 'documental', 'hoja' => 'H', 'fila' => 2, 'celda' => 'A2',
            'columna' => 'F', 'campo' => 'F', 'mensaje' => 'Advertencia documental de prueba', 'valor_actual' => null];

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);
        $libro = IOFactory::load($anotado);
        $hoja = $libro->getSheetByName('H');

        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        self::assertSame('FFC7CE', $hoja->getStyle('A2')->getFill()->getStartColor()->getRGB(), 'Error + advertencia (y marca externa): prevalece el rojo.');
        self::assertSame('Mensaje de otra herramienta', $hoja->getComment('A2')->getText()->getPlainText(), 'D-C2: el comentario preexistente no se toca.');
        self::assertSame('d/m/yy', $hoja->getStyle('A2')->getNumberFormat()->getFormatCode(), 'El formato de fecha original no se modifica.');
        self::assertSame(Fill::FILL_NONE, $hoja->getStyle('A3')->getFill()->getFillType() ?? Fill::FILL_NONE, 'La fecha válida no se marca.');
        $errores = array_map(static fn ($f) => [$f[1], $f[5]], array_slice($libro->getSheetByName('Errores')->toArray(null, false, false, false), 1));
        self::assertContains(['FORMAT_INVALID_TYPE', 'A2'], $errores, 'El error propio queda en la hoja Errores.');
        self::assertContains(['ADV_PRUEBA', 'A2'], $errores, 'Y la advertencia también.');
        $libro->disconnectWorksheets();
    }

    /** C6: las 52 columnas de fecha de las 57 plantillas (23 plantillas) son las que declaran «tipo fecha (dd/mm/aaaa o dd-mm-aaaa)». */
    public function test_52_columnas_de_fecha(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        $columnas = [];
        $plantillas = [];

        foreach (self::catalogo() as $id => $plantilla) {
            foreach ($this->definicionOficial($plantilla)['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $columna) {
                    if (($columna['type'] ?? null) === 'date') {
                        $columnas[] = "{$id}|{$hoja['name']}|{$columna['name']}";
                        $plantillas[$id] = true;
                    }
                }
            }
        }

        self::assertCount(52, $columnas);
        self::assertCount(23, $plantillas);
    }

    // ===================== Apoyo =====================

    private ?string $ultimo = null;

    /**
     * @param list<array{0: string, 1: string, 2: string|int|null}> $celdas ['n'|'h'|'t', valor, formato]
     * @return array<int, list<string>> códigos por fila
     */
    private function validar(array $celdas, int $calendario = Date::CALENDAR_WINDOWS_1900): array
    {
        [$resultado] = $this->resultado($this->ultimo = $this->libro($celdas, null, $calendario));
        $errores = [];

        foreach ($resultado->errors() as $e) {
            $errores[$e->row][] = $e->code;
        }

        return $errores;
    }

    /** @return array{0: PrevalidationResult} */
    private function resultado(string $ruta): array
    {
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'F', 'type' => 'date', 'required' => true, 'read_as' => 'text']]]]];
        $crudo = (new ExcelReader())->read($ruta);
        $datos = (new ExcelToDataAdapter())->adapt($crudo, $definicion);
        $mapa = MapaColumnas::desdeHojasCrudas($crudo);
        $r = new PrevalidationResult();
        (new CompletenessValidator($mapa))->validate($datos, $definicion, $r);
        (new FormatValidator($mapa))->validate($datos, $definicion, $r);

        return [$r];
    }

    private function libro(array $celdas, ?callable $extra = null, int $calendario = Date::CALENDAR_WINDOWS_1900): string
    {
        $libro = new Spreadsheet();
        $libro->setExcelCalendar($calendario);
        $hoja = $libro->getActiveSheet()->setTitle('H');
        $hoja->setCellValue('A1', 'F');
        $anterior = Date::getExcelCalendar();
        Date::setExcelCalendar($calendario);

        foreach ($celdas as $i => [$tipo, $valor, $formato]) {
            $c = 'A' . ($i + 2);
            // Cada fila tiene otra columna con dato para que la fila vacía de F no se descarte.
            $hoja->setCellValueExplicit('B' . ($i + 2), 'x', DataType::TYPE_STRING);

            if ($tipo === 't') {
                $hoja->setCellValueExplicit($c, $valor, $valor === '' ? DataType::TYPE_NULL : DataType::TYPE_STRING);
                continue;
            }

            $hoja->setCellValueExplicit($c, Date::PHPToExcel(new \DateTime($valor)), DataType::TYPE_NUMERIC);
            is_int($formato) ? $hoja->getStyle($c)->getNumberFormat()->setBuiltInFormatCode($formato) : $hoja->getStyle($c)->getNumberFormat()->setFormatCode($formato);
        }

        Date::setExcelCalendar($anterior);
        $hoja->setCellValue('B1', 'OTRA');

        if ($extra !== null) {
            $extra($hoja);
        }

        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }
}
