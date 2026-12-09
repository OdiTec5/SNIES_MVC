<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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
 * Corrección de fechas (2026-11-30): las 52 columnas de fecha de las
 * plantillas oficiales declaran «tipo fecha (dd/mm/aaaa o dd-mm-aaaa)».
 * Una FECHA NATIVA de Excel se interpreta por su valor real (calendario
 * 1900/1904, sin depender del orden día/mes del formato regional).
 * INC-004-C (decisión expresa del propietario, sustituye el criterio anterior
 * de aceptar una fecha nativa con cualquier formato visible): además, su
 * formato de celda debe ser exactamente dd/mm/aaaa o dd-mm-aaaa; si no, es
 * error bloqueante. El texto se valida tal como está escrito (sin espacios
 * exteriores, D-C1). Flujo real:
 * archivo .xlsx sintético -> ExcelReader -> ExcelToDataAdapter (read_as
 * text, como las definiciones automáticas) -> validadores -> anotado.
 */
class FechasNativasExcelTest extends TestCase
{
    /** @var list<string> */
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }
    }

    // ===================== Texto =====================

    public function test_fechas_escritas_como_texto(): void
    {
        $casos = [
            '22/12/1998' => true,
            '22-12-1998' => true,
            '29/02/2024' => true,
            '29-02-2024' => true,
            '1998-12-22' => false,
            '29/02/2023' => false,
            '31/02/2026' => false,
            '22/12-1998' => false,
            '22-12/1998' => false,
            '22/12/98' => false,
        ];

        $filas = array_map(static fn (string $v) => ['texto', $v], array_keys($casos));
        [$errores, $datos] = $this->prevalidar($this->libro($filas));

        $fila = 2;
        foreach ($casos as $valor => $valido) {
            self::assertSame($valor, $datos[$fila - 2]['FECHA_NACIMIENTO'], 'El texto llega sin transformar.');
            self::assertSame($valido ? [] : ["FORMAT_INVALID_TYPE|B{$fila}|{$valor}"], $errores[$fila] ?? [], $valor);
            $fila++;
        }
    }

    // ===================== Fechas nativas =====================

    /** INC-004-C: fecha nativa con formato de celda dd/mm/aaaa o dd-mm-aaaa (también con prefijo regional, barras escapadas o «;@»): válida. */
    public function test_fecha_nativa_con_formato_permitido_es_valida(): void
    {
        $formatos = ['dd/mm/yyyy', 'dd-mm-yyyy', 'DD/MM/YYYY', '[$-es-CO]dd/mm/yyyy', 'dd\\/mm\\/yyyy', 'dd/mm/yyyy;@'];
        $filas = array_map(static fn ($f) => ['nativa', new \DateTime('1998-12-22'), $f], $formatos);
        $filas[] = ['nativa', new \DateTime('2024-02-29'), 'dd/mm/yyyy'];
        $filas[] = ['nativa', new \DateTime('1998-02-03'), 'dd/mm/yyyy']; // día y mes ambiguos: no se invierten

        [$errores, $datos] = $this->prevalidar($this->libro($filas));

        self::assertSame([], $errores);
        self::assertSame(['22/12/1998', '22-12-1998', '22/12/1998', '22/12/1998', '22/12/1998', '22/12/1998', '29/02/2024', '03/02/1998'], array_column($datos, 'FECHA_NACIMIENTO'));
    }

    /**
     * INC-004-C: fecha nativa real con formato de celda no permitido: error bloqueante con la evidencia del formato.
     * INC-009: d/m/yyyy, d/mm/yyyy y dd/m/yyyy pasan a estar permitidos (ver FechasEstrictasTest); se añaden m/d/yyyy y d-m/yyyy.
     */
    public function test_fecha_nativa_con_formato_no_permitido_es_error(): void
    {
        $formatos = ['d/m/yy', 'dd/mm/yy', 'm/d/yyyy', 'd-m/yyyy', 'yyyy-mm-dd', 'mm/dd/yyyy', 'dd/mm-yyyy', 'dd/mm/yyyy hh:mm', 'd "de" mmmm "de" yyyy', 14];
        $filas = array_map(static fn ($f) => ['nativa', new \DateTime('2025-09-26'), $f], $formatos);

        [$errores, $datos] = $this->prevalidar($this->libro($filas));

        self::assertSame(range(2, count($formatos) + 1), array_keys($errores), 'Cada formato no permitido es un error.');
        foreach ($errores as $fila => $codigos) {
            self::assertCount(1, $codigos);
            self::assertStringStartsWith("FORMAT_INVALID_TYPE|B{$fila}|26/09/2025 (fecha de Excel con formato de celda ", $codigos[0], 'Fecha real bien interpretada y formato a corregir.');
        }
        self::assertStringContainsString('«d/m/yy»', $datos[0]['FECHA_NACIMIENTO']);
        self::assertStringContainsString('integrado n.º 14', $datos[count($formatos) - 1]['FECHA_NACIMIENTO'], 'Formato corto regional: no se adivina el orden.');
    }

    /** INC-004-C: el formato solo se exige en columnas de tipo fecha; en las demás la fecha nativa llega como antes. */
    public function test_columna_que_no_es_de_fecha_no_cambia(): void
    {
        $ruta = $this->libro([['nativa', new \DateTime('2025-09-26'), 'd/m/yy']]);
        $definicion = ['sheets' => [['name' => 'DATOS', 'columns' => [['name' => 'CASO', 'read_as' => 'text'], ['name' => 'FECHA_NACIMIENTO', 'read_as' => 'text']]]]];

        self::assertSame('26/09/2025', (new ExcelToDataAdapter())->adapt((new ExcelReader())->read($ruta), $definicion)['DATOS'][0]['FECHA_NACIMIENTO']);
    }

    public function test_numeros_horas_y_formulas_no_se_tratan_como_fecha(): void
    {
        $filas = [
            ['numero_general', 36151, 'General'],  // número sin formato de fecha
            ['hora', 0.5, 'hh:mm'],                 // hora sin fecha
            ['fecha_y_hora', 36151.5, 'dd/mm/yyyy hh:mm'], // con hora: sin cambio
        ];

        [$errores, $datos] = $this->prevalidar($this->libro($filas));

        self::assertSame('36151', $datos[0]['FECHA_NACIMIENTO']);
        self::assertSame('12:00', $datos[1]['FECHA_NACIMIENTO']);
        self::assertSame('22/12/1998 12:00', $datos[2]['FECHA_NACIMIENTO']);
        self::assertSame([2, 3, 4], array_keys($errores), 'Siguen siendo inválidos como fecha, igual que antes.');
    }

    public function test_calendario_1904_del_libro(): void
    {
        $libro = $this->libro([['nativa', new \DateTime('1998-12-22'), 'dd/mm/yyyy'], ['nativa', new \DateTime('1998-12-22'), 'd/m/yy']], Date::CALENDAR_MAC_1904);

        [$errores, $datos] = $this->prevalidar($libro);

        self::assertSame([3], array_keys($errores), 'INC-004-C: el formato d/m/yy sigue siendo error también en 1904.');
        self::assertSame('22/12/1998', $datos[0]['FECHA_NACIMIENTO'], 'Serie interpretada con el calendario del libro.');
        self::assertStringStartsWith('22/12/1998 (', $datos[1]['FECHA_NACIMIENTO']);
    }

    // ===================== Obligatoriedad =====================

    public function test_vacios_conservan_la_obligatoriedad(): void
    {
        $ruta = $this->libro([['vacio', null], ['nativa', new \DateTime('1998-12-22'), 'dd/mm/yyyy']]);

        [$obligatorio] = $this->prevalidar($ruta, true);
        [$opcional] = $this->prevalidar($ruta, false);

        self::assertCount(1, $obligatorio[2] ?? [], 'Obligatorio vacío: un único error.');
        self::assertStringNotContainsString('FORMAT_INVALID_TYPE', $obligatorio[2][0], 'Es de completitud, no de formato.');
        self::assertStringContainsString('|B2|', $obligatorio[2][0]);
        self::assertArrayNotHasKey(3, $obligatorio);
        self::assertSame([], $opcional, 'Opcional vacío: sin error.');
    }

    // ===================== Original, coordenadas y anotado =====================

    public function test_original_intacto_coordenadas_y_anotado(): void
    {
        $ruta = $this->libro([
            ['nativa', new \DateTime('1998-12-22'), 'dd/mm/yyyy'],
            ['texto', '1998-12-22'],
            ['texto', '31/02/2026'],
        ]);
        $huella = hash_file('sha256', $ruta);

        $resultado = $this->resultado($ruta, true);

        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        $celdas = array_map(static fn ($e) => $e->cell, $resultado->errors());
        sort($celdas);
        self::assertSame(['B3', 'B4'], $celdas, 'Solo los textos inválidos, en su celda física.');

        $detalles = array_map(static fn ($e) => [
            'tipo' => 'error', 'codigo' => $e->code, 'categoria' => $e->category, 'hoja' => $e->sheet, 'fila' => $e->row,
            'celda' => $e->cell, 'columna' => $e->column, 'campo' => $e->column, 'mensaje' => $e->message,
            'valor_actual' => is_scalar($e->value) ? (string) $e->value : null,
        ], $resultado->errors());

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);

        $libro = IOFactory::load($anotado);
        $hoja = $libro->getSheetByName('DATOS');
        self::assertTrue(Date::isDateTime($hoja->getCell('B2')), 'La fecha nativa sigue siendo fecha nativa en el anotado.');
        self::assertSame('dd/mm/yyyy', $hoja->getStyle('B2')->getNumberFormat()->getFormatCode(), 'El formato original no se modifica.');
        self::assertSame('1998-12-22', $hoja->getCell('B3')->getValue(), 'El texto original se conserva.');
        self::assertNotNull($libro->getSheetByName('Errores'));
        self::assertSame(2, $libro->getSheetByName('Errores')->getHighestDataRow() - 1);
        self::assertSame($huella, hash_file('sha256', $ruta));
    }

    // ===================== Apoyo =====================

    /**
     * @param list<array{0:string,1:mixed,2?:string|int}> $filas etiqueta, valor, formato (para nativas)
     */
    private function libro(array $filas, int $calendario = Date::CALENDAR_WINDOWS_1900): string
    {
        $libro = new Spreadsheet();
        $libro->setExcelCalendar($calendario);
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('DATOS');
        $hoja->fromArray(['CASO', 'FECHA_NACIMIENTO'], null, 'A1');

        $anterior = Date::getExcelCalendar();
        Date::setExcelCalendar($calendario);

        foreach ($filas as $i => $fila) {
            $n = $i + 2;
            $hoja->setCellValueExplicit("A{$n}", $fila[0], DataType::TYPE_STRING);
            $valor = $fila[1];

            if ($valor === null) {
                continue;
            }

            if (is_string($valor)) {
                $hoja->setCellValueExplicit("B{$n}", $valor, DataType::TYPE_STRING);
                continue;
            }

            $hoja->setCellValueExplicit("B{$n}", $valor instanceof \DateTimeInterface ? Date::PHPToExcel($valor) : $valor, DataType::TYPE_NUMERIC);
            $formato = $fila[2] ?? 'General';
            is_int($formato)
                ? $hoja->getStyle("B{$n}")->getNumberFormat()->setBuiltInFormatCode($formato)
                : $hoja->getStyle("B{$n}")->getNumberFormat()->setFormatCode($formato);
        }

        Date::setExcelCalendar($anterior);

        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    private function definicion(bool $obligatorio): array
    {
        return ['sheets' => [[
            'name' => 'DATOS',
            'columns' => [
                ['name' => 'CASO', 'read_as' => 'text'],
                ['name' => 'FECHA_NACIMIENTO', 'type' => 'date', 'required' => $obligatorio, 'read_as' => 'text'],
            ],
        ]]];
    }

    private function resultado(string $ruta, bool $obligatorio): PrevalidationResult
    {
        $crudo = (new ExcelReader())->read($ruta);
        $definicion = $this->definicion($obligatorio);
        $datos = (new ExcelToDataAdapter())->adapt($crudo, $definicion);
        $mapa = MapaColumnas::desdeHojasCrudas($crudo);

        $resultado = new PrevalidationResult();
        (new CompletenessValidator($mapa))->validate($datos, $definicion, $resultado);
        (new FormatValidator($mapa))->validate($datos, $definicion, $resultado);

        return $resultado;
    }

    /**
     * @return array{0: array<int, list<string>>, 1: list<array<string,mixed>>} errores por fila "CODIGO|celda|valor", registros
     */
    private function prevalidar(string $ruta, bool $obligatorio = true): array
    {
        $resultado = $this->resultado($ruta, $obligatorio);
        $errores = [];

        foreach ($resultado->errors() as $e) {
            $errores[$e->row][] = $e->code . '|' . $e->cell . '|' . (is_scalar($e->value) ? (string) $e->value : '');
        }

        ksort($errores);
        $datos = (new ExcelToDataAdapter())->adapt((new ExcelReader())->read($ruta), $this->definicion($obligatorio));

        return [$errores, array_values($datos['DATOS'])];
    }

    private function temporal(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'fechas_') . '.xlsx';
        $this->temporales[] = $ruta;
        $this->temporales[] = substr($ruta, 0, -5);

        return $ruta;
    }
}
