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
 * INC-004-C: formato documental «tipo fecha» para fechas nativas (valor real +
 * formato de celda) y de texto. Decisión expresa del propietario: sustituye el
 * criterio anterior de aceptar una fecha nativa con cualquier presentación
 * visual. INC-009 (decisión expresa posterior): día y mes con uno o dos
 * dígitos (d, dd, m, mm); el año sigue con cuatro y el separador uniforme.
 * Datos sintéticos.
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
            ['26/9/2025 nativa (INC-009)', $n('2025-09-26', 'dd/m/yyyy'), true],
            ['1/09/2025 nativa (INC-009)', $n('2025-09-01', 'd/mm/yyyy'), true],
            ['2025-09-26 nativa', $n('2025-09-26', 'yyyy-mm-dd'), false],
            ['formato corto regional 14', $n('2025-09-26', 14), false],
            ['26/09/2025 texto', $t('26/09/2025'), true],
            ['26-09-2025 texto', $t('26-09-2025'), true],
            ['26/9/25 texto', $t('26/9/25'), false],
            ['26/09/25 texto', $t('26/09/25'), false],
            ['26/9/2025 texto (INC-009)', $t('26/9/2025'), true],
            ['1/9/2025 texto (INC-009)', $t('1/9/2025'), true],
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

    /** INC-009: listas de la autorización (texto): válidas sin error ni advertencia; inválidas con error de formato. */
    public function test_inc009_fechas_de_texto_validas_e_invalidas(): void
    {
        $validas = ['2-4-2025', '02-04-2025', '7/9/2026', '07/09/2026', '2/04/2025', '02/4/2025', '15-8-2026', '9-12-2026', '29/2/2024'];
        $invalidas = ['31/02/2025', '29/2/2025', '31/4/2025', '2/13/2025', '0/4/2025', '2/0/2025', '2-4/2025', '2/4-2025', '2025-04-02',
            '2/4/25', '2.4.2025', '002/04/2025', '02/004/2025', '2 / 4 / 2025', '02042025', '1/1/0000'];
        $t = static fn (string $v) => ['t', $v, null];

        $errores = $this->validar(array_map($t, [...$validas, ...$invalidas]));

        foreach ($validas as $i => $v) {
            self::assertSame([], $errores[$i + 2] ?? [], "{$v} es válida");
        }
        foreach ($invalidas as $i => $v) {
            self::assertSame(['FORMAT_INVALID_TYPE'], $errores[$i + 2 + count($validas)] ?? [], "{$v} es inválida");
        }
    }

    /** INC-009: las 8 combinaciones (texto), días y meses 1..9, mixtas, bisiestos y espacios. */
    public function test_inc009_combinaciones_dias_meses_y_bisiestos(): void
    {
        $validas = [];
        foreach (['/', '-'] as $s) {
            foreach (['d' => '5', 'dd' => '05'] as $dia) {
                foreach (['m' => '7', 'mm' => '07'] as $mes) {
                    $validas[] = "{$dia}{$s}{$mes}{$s}2026"; // d/m, d/mm, dd/m, dd/mm con / y con -
                }
            }
        }
        foreach (range(1, 9) as $n) {
            $validas[] = "{$n}/10/2026";      // días 1..9
            $validas[] = "10/{$n}/2026";      // meses 1..9
            $validas[] = "{$n}-{$n}-2026";    // ambos de un dígito
        }
        array_push($validas, '31/12/2026', '1/12/2026', '31/1/2026', '29/2/2000', '29-02-2024', " 5/7/2026 \n");
        $invalidas = ['29/2/1900', '29/2/2023', '29-2-2100', '5/7 /2026', '5 /7/2026', '5/ 7/2026', '5/7/2026 10:30', '', ];
        $t = static fn (string $v) => ['t', $v, null];

        self::assertCount(8, array_slice($validas, 0, 8), '8 combinaciones permitidas.');
        $errores = $this->validar(array_map($t, $validas));
        foreach ($validas as $i => $v) {
            self::assertSame([], $errores[$i + 2] ?? [], json_encode($v));
        }

        $errores = $this->validar(array_map($t, array_slice($invalidas, 0, -1)));
        foreach (array_slice($invalidas, 0, -1) as $i => $v) {
            self::assertSame(['FORMAT_INVALID_TYPE'], $errores[$i + 2] ?? [], json_encode($v));
        }
        self::assertSame([2 => ['COMPLETENESS_REQUIRED_EMPTY']], $this->validar([$t('')]), 'Obligatoria vacía: solo completitud, como antes.');
    }

    /** INC-009: fechas nativas con las 8 combinaciones de formato (y rechazos que se mantienen); valor real interpretado. */
    public function test_inc009_fechas_nativas_por_formato(): void
    {
        $n = static fn (string $iso, string|int $formato) => ['n', $iso, $formato];
        $permitidos = ['d/m/yyyy', 'dd/m/yyyy', 'd/mm/yyyy', 'dd/mm/yyyy', 'd-m-yyyy', 'dd-m-yyyy', 'd-mm-yyyy', 'dd-mm-yyyy', '[$-es-CO]d/m/yyyy', 'd\/m\/yyyy'];
        $rechazados = ['m/d/yyyy', 'mm/dd/yyyy', 'd/m/yy', 'yyyy-m-d', 'yyyy/mm/dd', 'd/m-yyyy', 'd-m/yyyy', 'd.m.yyyy', 'ddd/mm/yyyy', 'd/mmm/yyyy', 'd/m/yyyy hh:mm', 14];
        $celdas = [...array_map(static fn ($f) => $n('2024-02-29', $f), $permitidos), ...array_map(static fn ($f) => $n('2024-02-29', $f), $rechazados)];

        $errores = $this->validar($celdas);

        foreach ($permitidos as $i => $f) {
            self::assertSame([], $errores[$i + 2] ?? [], "formato {$f} permitido");
        }
        foreach ($rechazados as $i => $f) {
            self::assertSame(['FORMAT_INVALID_TYPE'], $errores[$i + 2 + count($permitidos)] ?? [], 'formato ' . json_encode($f) . ' rechazado');
        }

        $crudo = (new ExcelReader())->read($this->ultimo);
        self::assertSame('29/02/2024', $crudo['H']['rows'][0][0], 'd/m/yyyy: valor real (bisiesto) interpretado.');
        self::assertSame('29-02-2024', $crudo['H']['rows'][4][0], 'd-m-yyyy: mismo valor real, separador de su formato.');
        // Calendario 1904: d/m/yyyy permitido con su valor real; d/m/yy sigue rechazado.
        self::assertSame([3 => ['FORMAT_INVALID_TYPE']], $this->validar([$n('2025-09-26', 'd/m/yyyy'), $n('2025-09-26', 'd/m/yy')], Date::CALENDAR_MAC_1904));
        self::assertSame('26/09/2025', (new ExcelReader())->read($this->ultimo)['H']['rows'][0][0], 'Serie 1904 interpretada como 26/09/2025.');
    }

    /** INC-009: el Excel original no se modifica y el anotado marca solo las celdas realmente inválidas. */
    public function test_inc009_conservacion_del_original_y_anotado(): void
    {
        $ruta = $this->libro([['t', '2/4/2025', null], ['n', '2025-04-02', 'd/m/yyyy'], ['t', '31/4/2025', null], ['n', '2025-04-02', 'd/m/yy']]);
        $huella = hash_file('sha256', $ruta);
        [$resultado] = $this->resultado($ruta);
        $detalles = array_map(static fn ($e) => ['tipo' => 'error', 'codigo' => $e->code, 'categoria' => $e->category, 'hoja' => $e->sheet, 'fila' => $e->row,
            'celda' => $e->cell, 'columna' => $e->column, 'campo' => $e->column, 'mensaje' => $e->message, 'valor_actual' => (string) $e->value], $resultado->errors());

        self::assertSame(['A4', 'A5'], array_column($detalles, 'celda'), 'Solo las celdas inválidas.');
        self::assertSame([], $resultado->warnings(), 'Sin advertencias por la ausencia de ceros.');

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);
        $hoja = IOFactory::load($anotado)->getSheetByName('H');

        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        self::assertSame('2/4/2025', $hoja->getCell('A2')->getValue(), 'Sin ceros añadidos ni separadores cambiados.');
        self::assertSame('d/m/yyyy', $hoja->getStyle('A3')->getNumberFormat()->getFormatCode(), 'Formato visual original intacto.');
        self::assertSame(Fill::FILL_NONE, $hoja->getStyle('A2')->getFill()->getFillType() ?? Fill::FILL_NONE);
        self::assertSame(Fill::FILL_NONE, $hoja->getStyle('A3')->getFill()->getFillType() ?? Fill::FILL_NONE);
        self::assertSame('FFC7CE', $hoja->getStyle('A4')->getFill()->getStartColor()->getRGB());
        self::assertSame('FFC7CE', $hoja->getStyle('A5')->getFill()->getStartColor()->getRGB());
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
