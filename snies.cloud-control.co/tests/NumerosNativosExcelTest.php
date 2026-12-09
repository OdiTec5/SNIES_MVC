<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Participantes\ParticipanteImportService;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * INC-004-B: un número NATIVO de Excel se valida por su valor real, no por la
 * presentación de su formato (moneda, contable, miles, decimales visibles,
 * notación científica). Textos, fórmulas, porcentajes y rellenos con ceros no
 * cambian. Datos sintéticos; archivo cargado intacto.
 */
class NumerosNativosExcelTest extends TestCase
{
    /** @var list<string> */
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }
    }

    /** Matriz de INC-004-B sobre una columna «numérico (15)» (digits, máx. 15), como VALOR de 2638. */
    public function test_matriz_numerico_15(): void
    {
        $casos = [
            // etiqueta => [valor, formato, ¿texto?, entregado esperado, errores esperados]
            'nativo General' => [2899923500, 'General', false, '2899923500', []],
            'nativo moneda' => [2899923500, '"$" #,##0', false, '2899923500', []],
            'nativo contable (archivo real)' => [2899923500, '_-[$$-240A]\ * #,##0_-;\-[$$-240A]\ * #,##0_-;_-[$$-240A]\ * "-"??_-;_-@_-', false, '2899923500', []],
            'nativo miles' => [6293579772, '#,##0', false, '6293579772', []],
            'nativo decimales solo visuales' => [35714286, '#,##0.00', false, '35714286', []],
            'nativo notación científica' => [1053020500, '0.00E+00', false, '1053020500', []],
            'nativo 15 dígitos con miles' => [999999999999999, '#,##0', false, '999999999999999', []],
            'nativo 16 dígitos' => [1234567890123456, '#,##0', false, '1234567890123456', ['FORMAT_MAX_LENGTH']],
            'nativo negativo' => [-5000000, '#,##0', false, '-5000000', ['FORMAT_INVALID_TYPE']],
            'nativo decimal real' => [1500.5, '#,##0', false, '1500.5', ['FORMAT_INVALID_TYPE']],
            'nativo porcentaje (D-B2)' => [0.25, '0%', false, '25%', ['FORMAT_INVALID_TYPE']],
            'nativo con formato de fecha' => [45926, 'dd/mm/yyyy', false, '26/09/2025', ['FORMAT_INVALID_TYPE']],
            'texto solo dígitos' => ['10000000', '@', true, '10000000', []],
            'texto con $ y separadores' => ['$ 2.899.923.500', '@', true, '$ 2.899.923.500', ['FORMAT_INVALID_TYPE']],
            'texto alfanumérico' => ['ABC123', '@', true, 'ABC123', ['FORMAT_INVALID_TYPE']],
            'texto notación científica' => ['2.9E+09', '@', true, '2.9E+09', ['FORMAT_INVALID_TYPE']],
            'texto con ceros iniciales' => ['000123', '@', true, '000123', []],
            'nativo con relleno de ceros' => [8001, '00000', false, '08001', []],
        ];

        [$datos, $errores] = $this->leer($casos, ['type' => 'digits', 'max_length' => 15, 'required' => true]);

        foreach (array_keys($casos) as $i => $etiqueta) {
            self::assertSame($casos[$etiqueta][3], $datos[$i]['V'], "{$etiqueta}: valor entregado");
            self::assertSame($casos[$etiqueta][4], $errores[$i + 2] ?? [], "{$etiqueta}: errores");
        }
    }

    /** Fórmulas: igual que antes (su resultado visible); vacío obligatorio: completitud; archivo cargado sin cambios. */
    public function test_formulas_vacios_y_archivo_intacto(): void
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('H');
        $hoja->fromArray(['V'], null, 'A1');
        $hoja->setCellValue('A2', '=1000000*2')->getStyle('A2')->getNumberFormat()->setFormatCode('"$" #,##0');
        $hoja->setCellValue('A3', '=10*5');
        $hoja->setCellValueExplicit('A4', 7, DataType::TYPE_NUMERIC);
        $ruta = $this->guardar($libro);
        $huella = hash_file('sha256', $ruta);

        $filas = (new ExcelReader())->read($ruta)['H']['rows'];

        self::assertSame('$ 2,000,000', $filas[0][0], 'Fórmula con formato: sin cambios (texto visible).');
        self::assertSame('50', (string) $filas[1][0]);
        self::assertSame($huella, hash_file('sha256', $ruta));
        self::assertSame('"$" #,##0', IOFactory::load($ruta)->getActiveSheet()->getStyle('A2')->getNumberFormat()->getFormatCode(), 'El formato original no se modifica.');
    }

    /** Precisión: no se reconstruyen dígitos que Excel ya no guarda; se entrega el valor almacenado, exacto. */
    public function test_precision_de_excel(): void
    {
        $casos = [
            // Se entrega exactamente el valor guardado en el archivo (aquí, entero de 17 cifras), sin redondear ni reconstruir.
            'identificador largo nativo' => [12345678901234567, '#,##0', false, '12345678901234567', ['FORMAT_MAX_LENGTH']],
            'valor guardado como doble (Excel: 15 cifras)' => [1.2345678901234E+16, '#,##0', false, '12345678901234000', ['FORMAT_MAX_LENGTH']],
            'decimal con 15 cifras' => [0.1 + 0.2, '0.00', false, '0.3', ['FORMAT_INVALID_TYPE']],
            'entero grande General' => [123456789012345, 'General', false, '123456789012345', []],
        ];

        [$datos, $errores] = $this->leer($casos, ['type' => 'digits', 'max_length' => 15]);

        foreach (array_keys($casos) as $i => $etiqueta) {
            self::assertSame($casos[$etiqueta][3], $datos[$i]['V'], $etiqueta);
            self::assertSame($casos[$etiqueta][4], $errores[$i + 2] ?? [], $etiqueta);
        }
    }

    /** Columnas `numero` (Sprint 6.6): el decimal nativo llega canónico y se le aplica el rango. */
    public function test_columna_numero_con_rango(): void
    {
        $casos = [
            'porcentaje 0-100 con miles y decimales' => [87.5, '#,##0.00', false, '87.5', []],
            'fuera de rango' => [150, '#,##0.00', false, '150', ['FORMAT_OUT_OF_RANGE']],
        ];

        [$datos, $errores] = $this->leer($casos, ['type' => 'numero', 'min_value' => 0, 'max_value' => 100]);

        foreach (array_keys($casos) as $i => $etiqueta) {
            self::assertSame($casos[$etiqueta][3], $datos[$i]['V'], $etiqueta);
            self::assertSame($casos[$etiqueta][4], $errores[$i + 2] ?? [], $etiqueta);
        }
    }

    /** D-B3 + INC-003: un documento nativo con formato de miles se lee sin separadores y se encuentra en el maestro; el texto con ceros se conserva. */
    public function test_documentos_en_la_lectura_del_maestro_y_en_la_transversal(): void
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('UnoAUno_Participantes_1202_1');
        $hoja->fromArray(['ID_PARTICIPANTE', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'SEGUNDO_NOMBRE', 'PRIMER_APELLIDO', 'SEGUNDO_APELLIDO'], null, 'A1');
        $hoja->setCellValueExplicit('A2', 'phpunit-inc004-1', DataType::TYPE_STRING);
        $hoja->setCellValueExplicit('B2', 1234567890, DataType::TYPE_NUMERIC);
        $hoja->getStyle('B2')->getNumberFormat()->setFormatCode('#,##0');
        $hoja->setCellValueExplicit('A3', 'phpunit-inc004-2', DataType::TYPE_STRING);
        $hoja->setCellValueExplicit('B3', '000987', DataType::TYPE_STRING);
        foreach ([2, 3] as $f) {
            $hoja->setCellValueExplicit("C{$f}", 'ANA', DataType::TYPE_STRING);
            $hoja->setCellValueExplicit("E{$f}", 'ROJAS', DataType::TYPE_STRING);
        }
        $ruta = $this->guardar($libro);

        // Mismo lector que ParticipanteImportService::importar().
        $hojaCruda = (new ExcelReader())->leerColumnas($ruta, 'UnoAUno_Participantes_1202_1', ['ID_PARTICIPANTE', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'SEGUNDO_NOMBRE', 'PRIMER_APELLIDO', 'SEGUNDO_APELLIDO']);
        self::assertSame(['1234567890', '000987'], array_column(array_map(static fn ($f) => ['d' => $f[1]], $hojaCruda['rows']), 'd'));

        $pdo = Database::getConnection();
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'snies_mvc_test' || (int) $pdo->query('SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL')->fetchColumn() !== 0) {
            self::markTestSkipped('La importación completa solo se prueba con el maestro global vacío de snies_mvc_test.');
        }

        try {
            (new ParticipanteImportService())->importar($ruta);
            self::assertSame(['000987', '1234567890'], $pdo->query("SELECT num_documento FROM participantes WHERE id_participante LIKE 'phpunit-inc004-%' ORDER BY num_documento")->fetchAll(\PDO::FETCH_COLUMN), 'Sin separadores y con ceros iniciales.');

            $maestro = new MaestroParticipantesConsulta(null);
            self::assertTrue($maestro->existeDocumento('1234567890'), 'INC-003: se encuentra por su valor real.');
            self::assertTrue($maestro->existeDocumento('000987'));
            self::assertFalse($maestro->existeDocumento('987'), 'No se pierden ni inventan ceros.');
        } finally {
            $pdo->exec("DELETE FROM participantes WHERE institucion_id IS NULL AND id_participante LIKE 'phpunit-inc004-%'");
        }
    }

    // ===================== Apoyo =====================

    /** @return array{0: list<array<string, mixed>>, 1: array<int, list<string>>} datos adaptados y códigos de error por fila */
    private function leer(array $casos, array $columna): array
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('H');
        $hoja->setCellValue('A1', 'V');
        $f = 2;
        foreach ($casos as [$valor, $formato, $texto]) {
            $hoja->setCellValueExplicit("A{$f}", $valor, $texto ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            $hoja->getStyle("A{$f}")->getNumberFormat()->setFormatCode($formato);
            $f++;
        }
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'V', 'read_as' => 'text'] + $columna]]]];
        $datos = (new ExcelToDataAdapter())->adapt((new ExcelReader())->read($this->guardar($libro)), $definicion);
        $r = new PrevalidationResult();
        (new FormatValidator())->validate($datos, $definicion, $r);
        $errores = [];
        foreach ($r->errors() as $e) {
            $errores[$e->row][] = $e->code;
        }

        return [array_values($datos['H']), $errores];
    }

    private function guardar(Spreadsheet $libro): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'inc004_') . '.xlsx';
        $this->temporales[] = $ruta;
        $this->temporales[] = substr($ruta, 0, -5);
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }
}
