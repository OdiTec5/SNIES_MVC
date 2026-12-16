<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\PrevalidationResultService;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;
use Servicio\Prevalidacion\Validators\ConsistencyValidator;

/**
 * INC-PROD-001: fecha corta de Excel (formato integrado n.º 14) en las 12
 * columnas autorizadas de 6 plantillas y orden cronológico de los convenios.
 * Archivos .xlsx reales generados desde las definiciones automáticas de los
 * Excel oficiales, con el recorrido de `PrevalidacionController::ejecutar()`.
 * Datos ficticios; periodo de la carga 2026-1 salvo indicación.
 */
class IncProd001FechasConvenioTest extends TestCase
{
    use LibroOficialTrait;

    private const TIPO = 'FORMAT_INVALID_TYPE';
    private const ORDEN = 'CONSISTENCY_DATE_ORDER';
    private const VACIA = 'COMPLETENESS_REQUIRED_EMPTY';
    private const CONVENIOS = ['convenios int', 'CONVENIOS_INTERNACIONALES', 'FECHA_TERMINACION'];

    /** @var list<array{0: string, 1: int}> */
    private array $creados = [];

    protected function setUp(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();

        foreach (array_reverse($this->creados) as [$tabla, $id]) {
            if ($tabla === 'cargas') {
                $pdo = Database::getConnection();
                $pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id IN (SELECT id FROM prevalidaciones WHERE carga_id = ?)")->execute([$id]);
                $pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = ?')->execute([$id]);
                $pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'cargas' AND subject_id = ?")->execute([$id]);
            }

            Database::getConnection()->prepare("DELETE FROM {$tabla} WHERE id = ?")->execute([$id]);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> slug, hoja y columna de la fecha final */
    public static function plantillas(): array
    {
        return [
            'Convenios internacionales' => self::CONVENIOS,
            'Actividad cultural' => ['actividad cultural', 'ACTIVIDAD_CULTURAL', 'FECHA_FINAL'],
            'Consultoría' => ['consultoría', 'CONSULTORIA', 'FECHA_FINAL'],
            'Evento cultural' => ['evento cultural', 'EVENTO_CULTURAL', 'FECHA_FINAL'],
            'Proyecto de extensión' => ['proyecto de extensión', 'PROYECTOS_EXTENSION', 'FECHA_FINAL'],
            'Servicios de extensión' => ['servicios de extensión', 'SERVICIOS_EXTENSION', 'FECHA_FINAL'],
        ];
    }

    /** Casos 1 a 9, 11 a 17 y 22: los mismos valores en las 12 columnas, uno por fila. */
    #[DataProvider('plantillas')]
    public function test_matriz_en_las_dos_columnas(string $slug, string $hoja, string $final): void
    {
        $n = static fn (string $iso, string|int $formato) => [$iso, $formato];
        $casos = [
            ['nativa formato 14', $n('2031-05-09', 14), true],
            ['nativa formato 14 anterior al periodo', $n('2001-12-31', 14), true],
            ['nativa formato 14, 29 de febrero bisiesto', $n('2028-02-29', 14), true],
            ['nativa dd/mm/yyyy', $n('2031-05-09', 'dd/mm/yyyy'), true],
            ['nativa d/m/yyyy', $n('2031-05-09', 'd/m/yyyy'), true],
            ['nativa con guion', $n('2031-05-09', 'dd-mm-yyyy'), true],
            ['texto', '31/12/2031', true],
            ['texto con guion', '31-12-2031', true],
            ['texto de un dígito', '9/5/2031', true],
            ['texto 29 de febrero bisiesto', '29/02/2028', true],
            ['texto 29 de febrero no bisiesto', '29/02/2027', false],
            ['fecha inexistente', '31/02/2030', false],
            ['nativa d/m/yy', $n('2031-05-09', 'd/m/yy'), false],
            ['nativa yyyy-mm-dd', $n('2031-05-09', 'yyyy-mm-dd'), false],
            ['nativa mmm-yy (integrado 17)', $n('2031-05-09', 17), false],
            ['nativa fecha y hora (integrado 22)', $n('2031-05-29', 22), false],
            ['texto con año de dos dígitos', '31/12/31', false],
            ['número General', 47977, false],
            ['número 0 con formato 14', [0, 14], false],
            ['número negativo con formato 14', [-5, 14], false],
            ['fecha y hora con formato 14', [52360.5, 14], false],
            ['fórmula con formato 14', ['=DATE(2031,5,9)', 14], false],
            ['fórmula con dd/mm/yyyy', ['=DATE(2031,5,9)', 'dd/mm/yyyy'], true],
            ['texto en celda con formato 14', ['\'09/05/2031', 14], true],
            ['texto que no es fecha', 'VIGENTE', false],
        ];

        foreach (['FECHA_INICIO', $final] as $columna) {
            $filas = [];

            foreach ($casos as [, $valor]) {
                // La otra fecha es igual o compatible: aquí solo se mide el formato.
                $filas[] = [$columna => $valor, ($columna === $final ? 'FECHA_INICIO' : $final) => $columna === $final ? '01/01/1990' : '31/12/2040'];
            }

            $errores = $this->erroresDeFecha($slug, $hoja, $filas);

            foreach ($casos as $i => [$nombre, , $valida]) {
                self::assertSame($valida ? [] : [[self::TIPO, $columna]], $errores[$i + 2] ?? [], "{$slug} · {$columna} · {$nombre}");
            }
        }
    }

    /** Casos 12 y 13: la obligatoriedad no cambia. */
    #[DataProvider('plantillas')]
    public function test_fechas_vacias(string $slug, string $hoja, string $final): void
    {
        $errores = $this->erroresDeFecha($slug, $hoja, [
            ['FECHA_INICIO' => '', $final => ['2031-05-09', 14]],
            ['FECHA_INICIO' => ['2020-05-09', 14], $final => ''],
        ]);

        self::assertSame([2 => [[self::VACIA, 'FECHA_INICIO']]], $errores);
    }

    /** Casos 6 a 10 y 19: orden solo en convenios, sin duplicar un error de formato u obligatoriedad. */
    public function test_orden_cronologico_de_convenios(): void
    {
        [$slug, $hoja, $fin] = self::CONVENIOS;
        $casos = [
            ['igual, formato 14 y texto', ['2026-05-09', 14], '09/05/2026', []],
            ['un día antes, ambas formato 14', ['2026-05-09', 14], ['2026-05-08', 14], [[self::ORDEN, $fin]]],
            ['antes, texto de un dígito', '10/5/2026', '9/5/2025', [[self::ORDEN, $fin]]],
            ['se compara como fecha, no como texto', '31/01/2026', '01/02/2026', []],
            ['ambas anteriores al periodo', '10/05/2010', '09/05/2012', []],
            ['ambas posteriores al periodo', '10/05/2029', '09/05/2031', []],
            ['espacios exteriores', ' 10/05/2026 ', "09/05/2026\n", [[self::ORDEN, $fin]]],
            ['fin con formato no permitido', '10/05/2026', ['2025-05-09', 'd/m/yy'], [[self::TIPO, $fin]]],
            ['inicio inexistente', '31/02/2026', '09/05/2025', [[self::TIPO, 'FECHA_INICIO']]],
            ['fin inexistente', '10/05/2026', '31/02/2025', [[self::TIPO, $fin]]],
            ['inicio vacío', '', '09/05/2025', [[self::VACIA, 'FECHA_INICIO']]],
            ['fin vacío', '10/05/2026', '', []],
        ];
        $errores = $this->erroresDeFecha($slug, $hoja, array_map(static fn ($c) => ['FECHA_INICIO' => $c[1], $fin => $c[2]], $casos));

        foreach ($casos as $i => [$nombre, , , $esperado]) {
            self::assertSame($esperado, $errores[$i + 2] ?? [], $nombre);
        }
    }

    #[DataProvider('plantillas')]
    public function test_extension_no_tiene_control_de_orden(string $slug, string $hoja, string $final): void
    {
        $errores = $this->erroresDeFecha($slug, $hoja, [['FECHA_INICIO' => '10/05/2026', $final => '09/05/2025']]);

        self::assertSame($slug === 'convenios int' ? [2 => [[self::ORDEN, $final]]] : [], $errores);
    }

    /** Casos 21 y 23: manda la fecha guardada (9 de mayo, no 5 de septiembre), con los calendarios 1900 y 1904. */
    public function test_fecha_ambigua_y_calendarios(): void
    {
        [$slug, $hoja, $fin] = self::CONVENIOS;

        foreach ([Date::CALENDAR_WINDOWS_1900, Date::CALENDAR_MAC_1904] as $calendario) {
            $errores = $this->erroresDeFecha($slug, $hoja, [
                ['FECHA_INICIO' => '09/05/2031', $fin => ['2031-05-09', 14]],
                ['FECHA_INICIO' => '10/05/2031', $fin => ['2031-05-09', 14]],
            ], $calendario);

            self::assertSame([3 => [[self::ORDEN, $fin]]], $errores, "Calendario {$calendario}");
            self::assertSame('09/05/2031', $this->ultimos[0]->value, 'Valor guardado por Excel, en orden día/mes.');
        }
    }

    /** El formato personalizado «m/d/yyyy» no es el integrado n.º 14, aunque PhpSpreadsheet los presente igual. */
    public function test_formato_personalizado_mes_dia_sigue_sin_admitirse(): void
    {
        [$slug, $hoja, $fin] = self::CONVENIOS;
        $definicion = $this->definicionDe($slug);
        $ruta = $this->archivo($definicion, $hoja, [['FECHA_INICIO' => '01/01/2020', $fin => ['2031-05-09', 14]]]);
        self::assertSame([], $this->prevalidarRuta($ruta, $definicion));

        $zip = new \ZipArchive();
        $zip->open($ruta);
        $xml = (string) $zip->getFromName('xl/styles.xml');
        self::assertStringContainsString('numFmtId="14"', $xml);
        $xml = str_replace('numFmtId="14"', 'numFmtId="200"', $xml);
        $xml = (string) preg_replace('/<numFmts[^>]*\/>|<numFmts.*?<\/numFmts>/s', '', $xml);
        $xml = (string) preg_replace('/(<styleSheet[^>]*>)/', '$1<numFmts count="1"><numFmt numFmtId="200" formatCode="m/d/yyyy"/></numFmts>', $xml, 1);
        $zip->addFromString('xl/styles.xml', $xml);
        $zip->close();

        self::assertSame([self::TIPO . "|{$hoja}|2|{$fin}"], $this->claves($this->prevalidarRuta($ruta, $definicion)));
    }

    /** Caso 17 y alcance declarado: de todas las plantillas oficiales, solo 12 columnas y una regla de orden. */
    public function test_alcance_exacto_en_todo_el_catalogo(): void
    {
        $esperadas = [];

        foreach (self::plantillas() as [$slug, $hoja, $final]) {
            array_push($esperadas, "{$slug}|{$hoja}|FECHA_INICIO", "{$slug}|{$hoja}|{$final}");
        }

        $cortas = $orden = $otrasFechas = [];

        foreach (self::catalogo() as $plantilla) {
            $definicion = $this->definicionOficial($plantilla);

            foreach ($definicion['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $columna) {
                    $clave = "{$plantilla['slug']}|{$hoja['name']}|{$columna['name']}";

                    if (isset($columna['formato_corto_excel'])) {
                        $cortas[] = $clave;
                        self::assertSame('date', $columna['type']);
                    } elseif (($columna['type'] ?? null) === 'date') {
                        $otrasFechas[] = [$plantilla, $definicion, $hoja['name'], $columna['name']];
                    }

                    if (isset($columna['no_anterior_a'])) {
                        $orden[$clave] = $columna['no_anterior_a'];
                    }
                }
            }
        }

        self::assertEqualsCanonicalizing($esperadas, $cortas);
        self::assertSame(['convenios int|CONVENIOS_INTERNACIONALES|FECHA_TERMINACION' => 'FECHA_INICIO'], $orden);
        self::assertCount(40, $otrasFechas);

        // Las otras 40 columnas de fecha siguen rechazando el formato 14.
        foreach ($otrasFechas as [$plantilla, $definicion, $hoja, $columna]) {
            $ruta = $this->archivo($definicion, $hoja, [[$columna => ['2025-05-09', 14]]]);
            $claves = $this->claves($this->prevalidarRuta($ruta, $definicion));
            self::assertContains(self::TIPO . "|{$hoja}|2|{$columna}", $claves, "{$plantilla['nombre']} · {$hoja}.{$columna}");
            @unlink($ruta);
        }
    }

    /** La regla exige módulo, plantilla, hoja y columna exactos; es idempotente. */
    public function test_identificacion_exacta(): void
    {
        $base = ['sheets' => [['name' => 'CONVENIOS_INTERNACIONALES', 'columns' => [['name' => 'FECHA_INICIO'], ['name' => 'FECHA_TERMINACION']]]]];
        $marcas = static fn (array $d) => array_sum(array_map(
            static fn ($c) => (int) isset($c['formato_corto_excel']) + (int) isset($c['no_anterior_a']),
            $d['sheets'][0]['columns']
        ));
        $una = ReglasNegocioDefinicion::aplicar($base, 'internacionalizacion', 'convenios int');
        self::assertSame(3, $marcas($una));
        self::assertSame($una, ReglasNegocioDefinicion::aplicar($una, 'internacionalizacion', 'convenios int'));

        foreach ([['extension', 'convenios int'], ['internacionalizacion', 'convenios'], ['internacionalizacion', null], [null, null]] as [$modulo, $slug]) {
            self::assertSame(0, $marcas(ReglasNegocioDefinicion::aplicar($base, $modulo, $slug)));
        }

        $base['sheets'][0]['name'] = 'OTRA_HOJA';
        self::assertSame(0, $marcas(ReglasNegocioDefinicion::aplicar($base, 'internacionalizacion', 'convenios int')));
    }

    /** Caso 18: AÑO y SEMESTRE siguen comparándose con el periodo de la carga. */
    #[DataProvider('plantillas')]
    public function test_regresion_de_periodo(string $slug, string $hoja, string $final): void
    {
        $definicion = $this->definicionDe($slug);
        $columnas = array_column($this->hojasDeDatos($definicion)[$hoja]['columns'], 'periodo_ref', 'name');
        $ruta = $this->archivo($definicion, $hoja, [['AÑO' => '2031', 'SEMESTRE' => '2', 'FECHA_INICIO' => ['2020-05-09', 14], $final => ['2031-05-09', 14]]]);
        $esperado = array_values(array_filter([
            isset($columnas['AÑO']) ? "PERIODO_ANIO_NO_CORRESPONDE|{$hoja}|2|AÑO" : null,
            isset($columnas['SEMESTRE']) ? "PERIODO_SEMESTRE_NO_CORRESPONDE|{$hoja}|2|SEMESTRE" : null,
        ]));

        self::assertSame($esperado, array_values(array_filter($this->claves($this->prevalidarRuta($ruta, $definicion)), static fn ($c) => str_starts_with($c, 'PERIODO_') || str_contains($c, 'FECHA'))));
    }

    /** Unidad: sin mapa no hay celda; columna ausente o sin regla no se compara. */
    public function test_validador_de_orden_aislado(): void
    {
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'I'], ['name' => 'T', 'no_anterior_a' => 'I']]]]];
        $validar = static function (array $fila, ?MapaColumnas $mapa = null) use ($definicion): array {
            $r = new PrevalidationResult();
            (new ConsistencyValidator($mapa))->validate(['H' => [4 => $fila]], $definicion, $r);

            return array_map(static fn ($e) => [$e->code, $e->category, $e->severity, $e->row, $e->column, $e->cell], $r->errors());
        };
        $mapa = MapaColumnas::desdeHojasCrudas(['H' => ['headers' => ['I', 'X', 'T'], 'rows' => []]]);

        self::assertSame([[self::ORDEN, 'consistencia', 'error', 6, 'T', null]], $validar(['I' => '02/01/2026', 'T' => '01/01/2026']));
        self::assertSame([[self::ORDEN, 'consistencia', 'error', 6, 'T', 'C6']], $validar(['I' => '02/01/2026', 'T' => '01/01/2026'], $mapa));
        self::assertSame([], $validar(['T' => '01/01/2026']));
        self::assertSame([], $validar(['I' => '02/01/2026']));
    }

    /** Caso 20 y D2: recorrido HTTP real (subproceso): contadores, detalle, vista, celda K3 del anotado y hoja «Errores». */
    public function test_flujo_real_resultado_detalle_y_excel_anotado(): void
    {
        [$slug, $hoja, $fin] = self::CONVENIOS;
        $definicion = $this->definicionDe($slug);
        [$carga, $ruta] = $this->carga($definicion, $hoja, [
            ['FECHA_INICIO' => ['2020-05-09', 14], $fin => ['2031-05-09', 14]],
            ['FECHA_INICIO' => ['2026-05-09', 14], $fin => ['2025-05-09', 14]],
            ['FECHA_INICIO' => '10/05/2026', $fin => ['2025-05-09', 'd/m/yy']],
        ]);
        $huella = hash_file('sha256', $ruta);
        $this->subproceso('ejecutar', $carga);

        $stmt = Database::getConnection()->prepare('SELECT * FROM prevalidaciones WHERE carga_id = ?');
        $stmt->execute([$carga]);
        $prevalidacion = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($prevalidacion);
        self::assertSame(['COMPLETADA', 2, '1.2.3'], [$prevalidacion['estado'], (int) $prevalidacion['total_errores'], $prevalidacion['version_motor']]);

        $detalles = (new PrevalidationResultService())->detalles((int) $prevalidacion['id']);
        $errores = array_values(array_filter($detalles, static fn ($d) => $d['tipo'] === 'error'));
        self::assertEqualsCanonicalizing(
            [[self::ORDEN, 'consistencia', $hoja, 3, 'K3', $fin], [self::TIPO, 'formato', $hoja, 4, 'K4', $fin]],
            array_map(static fn ($d) => [$d['codigo'], $d['categoria'], $d['hoja'], (int) $d['fila'], $d['celda'], $d['columna']], $errores)
        );

        $vista = $this->subproceso('verResultado', $carga);
        self::assertStringContainsString('La fecha de FECHA_TERMINACION no puede ser anterior a la de FECHA_INICIO (09/05/2026).', $vista);
        self::assertStringContainsString('K3', $vista);

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);
        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        $libro = IOFactory::load($anotado);
        $datos = $libro->getSheetByName($hoja);
        self::assertSame('FFC7CE', substr($datos->getStyle('K3')->getFill()->getStartColor()->getARGB(), -6));
        self::assertStringContainsString('no puede ser anterior', $datos->getComment('K3')->getText()->getPlainText());
        self::assertNotSame('FFC7CE', substr($datos->getStyle('K2')->getFill()->getStartColor()->getARGB(), -6), 'La fecha corta válida no se marca.');
        self::assertNotSame('FFC7CE', substr($datos->getStyle('J3')->getFill()->getStartColor()->getARGB(), -6), 'La fecha de inicio no se marca.');
        $codigos = array_merge(...$libro->getSheetByName('Errores')->toArray());
        self::assertCount(1, array_keys($codigos, self::ORDEN, true));
        self::assertCount(1, array_keys($codigos, self::TIPO, true));
        $libro->disconnectWorksheets();
    }

    /** Un convenio hasta 2031 con fechas cortas queda «Prevalidada». */
    public function test_flujo_real_convenio_valido(): void
    {
        [$slug, $hoja, $fin] = self::CONVENIOS;
        [$carga] = $this->carga($this->definicionDe($slug), $hoja, [['FECHA_INICIO' => ['2020-05-09', 14], $fin => ['2031-05-09', 14]]]);
        $this->subproceso('ejecutar', $carga);

        self::assertSame('Prevalidada', Database::getConnection()->query("SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = {$carga}")->fetchColumn());
    }

    // ===================== Apoyo =====================

    /** @var list<\Servicio\Prevalidacion\ValidationError> errores de la última prevalidación */
    private array $ultimos = [];

    private function definicionDe(string $slug): array
    {
        foreach (self::catalogo() as $plantilla) {
            if ($plantilla['slug'] === $slug) {
                return $this->definicionOficial($plantilla);
            }
        }

        self::fail("La plantilla «{$slug}» no está en el catálogo.");
    }

    /**
     * Libro válido de la plantilla cuya hoja tiene una fila por elemento, con
     * los valores indicados: texto, número (celda General) o [dato, formato],
     * donde el dato es una fecha ISO, una serie, «=fórmula» o «'texto».
     *
     * @param list<array<string, mixed>> $filas
     */
    private function archivo(array $definicion, string $hoja, array $filas, int $calendario = Date::CALENDAR_WINDOWS_1900): string
    {
        $libro = $this->libroValido($definicion);
        $columnas = $this->hojasDeDatos($definicion)[$hoja];
        $libro[$hoja]['f'] = array_map(fn (int $i) => $this->filaValida($columnas, $i + 1), array_keys($filas));
        $ruta = $this->escribir($libro);
        $wb = IOFactory::load($ruta);
        $wb->setExcelCalendar($calendario);
        $ws = $wb->getSheetByName($hoja);
        $anterior = Date::getExcelCalendar();
        Date::setExcelCalendar($calendario);

        foreach ($filas as $i => $valores) {
            foreach ($valores as $columna => $valor) {
                $posicion = array_search($columna, $libro[$hoja]['h'], true);

                if ($posicion === false) {
                    continue;
                }

                $celda = MapaColumnas::letraColumna($posicion) . ($i + 2);

                if (is_array($valor)) {
                    [$dato, $tipo] = match (true) {
                        !is_string($valor[0]) => [$valor[0], DataType::TYPE_NUMERIC],
                        $valor[0][0] === '=' => [$valor[0], DataType::TYPE_FORMULA],
                        $valor[0][0] === "'" => [substr($valor[0], 1), DataType::TYPE_STRING],
                        default => [Date::PHPToExcel(new \DateTimeImmutable($valor[0], new \DateTimeZone('UTC'))), DataType::TYPE_NUMERIC],
                    };
                    $ws->setCellValueExplicit($celda, $dato, $tipo);
                    $formato = $ws->getStyle($celda)->getNumberFormat();
                    is_int($valor[1]) ? $formato->setBuiltInFormatCode($valor[1]) : $formato->setFormatCode($valor[1]);
                } elseif ($valor === '') {
                    $ws->setCellValue($celda, null);
                } else {
                    $ws->setCellValueExplicit($celda, $valor, is_int($valor) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
        }

        Date::setExcelCalendar($anterior);
        (new Xlsx($wb))->save($ruta);
        $wb->disconnectWorksheets();

        return $ruta;
    }

    /** @return array<int, list<array{0: string, 1: string}>> [código, columna] de las columnas de fecha, por fila */
    private function erroresDeFecha(string $slug, string $hoja, array $filas, int $calendario = Date::CALENDAR_WINDOWS_1900): array
    {
        $definicion = $this->definicionDe($slug);
        $this->ultimos = $this->prevalidarRuta($this->archivo($definicion, $hoja, $filas, $calendario), $definicion);
        $errores = [];

        foreach ($this->ultimos as $e) {
            if ($e->sheet === $hoja && str_starts_with((string) $e->column, 'FECHA_')) {
                $errores[$e->row][] = [$e->code, $e->column];
            }
        }

        return $errores;
    }

    /** Carga real de la plantilla del catálogo en `snies_mvc_test` (versión temporal con el Excel oficial local). */
    private function carga(array $definicion, string $hoja, array $filas): array
    {
        $pdo = Database::getConnection();
        $plantilla = current(array_filter(self::catalogo(), static fn ($p) => $p['slug'] === self::CONVENIOS[0]));
        $periodo = $pdo->query('SELECT id, anio, semestre FROM periodos WHERE activo = 1 ORDER BY anio, semestre, id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $filas = array_map(static fn ($f) => $f + ['AÑO' => (string) $periodo['anio'], 'SEMESTRE' => (string) $periodo['semestre']], $filas);
        $origen = $this->archivoConPeriodo($definicion, $hoja, $filas, $periodo);
        $marca = 'phpunit_incprod001_' . bin2hex(random_bytes(4));
        $ruta = storage_path('uploads') . "/{$marca}.xlsx";
        copy($origen, $ruta);
        $this->temporales[] = $ruta;

        $version = $this->insertar('plantilla_versiones', ['plantilla_id' => $plantilla['id'], 'version' => substr($marca, -20), 'archivo_path' => $plantilla['archivo'], 'activa' => 0]);
        $carga = $this->insertar('cargas', [
            'plantilla_version_id' => $version,
            'periodo_id' => $periodo['id'],
            'user_id' => $this->admin(),
            'institucion_id' => $pdo->query('SELECT id FROM instituciones ORDER BY id LIMIT 1')->fetchColumn(),
            'dependencia_id' => $pdo->query('SELECT id FROM dependencias ORDER BY id LIMIT 1')->fetchColumn(),
            'estado_id' => $pdo->query("SELECT id FROM estados WHERE nombre = 'Pendiente'")->fetchColumn(),
            'nombre_archivo_original' => "{$marca}.xlsx",
            'archivo_path' => "storage/uploads/{$marca}.xlsx",
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'tamano_bytes' => filesize($ruta),
            'hash' => hash_file('sha256', $ruta),
        ]);

        return [$carga, $ruta];
    }

    /** Todas las hojas de datos con el periodo de la carga (el libro válido de apoyo usa 2026-1). */
    private function archivoConPeriodo(array $definicion, string $hoja, array $filas, array $periodo): string
    {
        $ruta = $this->archivo($definicion, $hoja, $filas);
        $wb = IOFactory::load($ruta);

        foreach ($this->hojasDeDatos($definicion) as $nombre => $datos) {
            foreach (array_column($datos['columns'], 'name') as $c => $columna) {
                if (in_array($columna, ['AÑO', 'SEMESTRE'], true)) {
                    $wb->getSheetByName($nombre)->setCellValueExplicit(MapaColumnas::letraColumna($c) . '2', (string) $periodo[$columna === 'AÑO' ? 'anio' : 'semestre'], DataType::TYPE_STRING);
                }
            }
        }

        (new Xlsx($wb))->save($ruta);
        $wb->disconnectWorksheets();

        return $ruta;
    }

    private function insertar(string $tabla, array $datos): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $tabla, implode(', ', array_keys($datos)), implode(', ', array_fill(0, count($datos), '?'))))->execute(array_values($datos));
        $id = (int) $pdo->lastInsertId();
        $this->creados[] = [$tabla, $id];

        return $id;
    }

    private function admin(): int
    {
        return (int) Database::getConnection()->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();
    }

    private function subproceso(string $metodo, int $cargaId): string
    {
        $script = $this->temporal('php');
        file_put_contents($script, "<?php\n"
            . 'error_reporting(E_ALL & ~E_DEPRECATED);'
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';'
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');'
            . 'if (getenv("DB_DATABASE") !== "snies_mvc_test") { exit(3); }'
            . '$_SERVER += ["REQUEST_URI" => "/", "HTTP_HOST" => "localhost", "REQUEST_METHOD" => "GET"];'
            . '$_SESSION = ["auth_user" => ["id" => ' . $this->admin() . ', "nombre" => "Prueba", "email" => "prueba@snies.local"], "_csrf_token" => "t"];'
            . '$_POST = ["_csrf_token" => "t"];'
            . "(new \\Controlador\\PrevalidacionController())->{$metodo}('{$cargaId}');");
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas);

        return (string) preg_replace('/\s+/', ' ', implode("\n", $lineas));
    }
}
