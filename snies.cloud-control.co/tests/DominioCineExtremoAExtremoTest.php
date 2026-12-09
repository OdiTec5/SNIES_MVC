<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DominiosReferencia;
use Servicio\Prevalidacion\ReferenciaNoDisponible;

/**
 * INC-007-B: el mecanismo de INC-004 (tabla «Cine_Campo_Detallado» registrada
 * como única fuente de verdad) en el recorrido completo de un Excel real de
 * la plantilla 2638: código nativo y de texto, ceros iniciales, espacios,
 * formato, vacío obligatorio y celda exacta. Complementa
 * `DominioCineReferenciaTest`. Catálogo de prueba en `snies_mvc_test`
 * (contenido del CSV institucional), nunca la tabla operativa.
 */
class DominioCineExtremoAExtremoTest extends TestCase
{
    use LibroOficialTrait;
    use TablaReferenciaDePruebaTrait;

    private const CSV_INSTITUCIONAL = 'storage/tablas_referencia/eabb7b3e725d8303e889ecbc04c6c35d.csv';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === [] || !is_file(base_path(self::CSV_INSTITUCIONAL))) {
            self::markTestSkipped('Faltan los Excel oficiales o el CSV institucional de la tabla CINE.');
        }

        if (Database::getConnection()->query('SELECT DATABASE()')->fetchColumn() !== 'snies_mvc_test') {
            self::markTestSkipped('Solo se ejecuta contra la base aislada snies_mvc_test.');
        }

        DominiosReferencia::olvidar();
    }

    protected function tearDown(): void
    {
        $this->eliminarTablasDePrueba();
        $this->borrarTemporales();
    }

    public function test_codigos_en_el_recorrido_completo(): void
    {
        $this->registrarTablaCine((string) file_get_contents(base_path(self::CSV_INSTITUCIONAL)));
        $definicion = DominiosReferencia::aplicar($this->definicionOficial(self::catalogo()[2638]), 2026, 1);
        $hoja = $this->hojasDeDatos($definicion)['CONSULTORIA'];

        $invalido = ['FORMAT_INVALID_VALUE'];
        $casos = [
            ['11', []], ['21', []], ['31', []], ['731', []], ['732', []], ['1011', []], ['1088', []],
            ['73', $invalido], ['0731', $invalido], ['9999', $invalido], ['0011', $invalido], ['7A1', $invalido],
            [' 732 ', $invalido],                                  // espacios exteriores: tratamiento existente (no se recortan)
            ['12345', ['FORMAT_MAX_LENGTH', 'FORMAT_INVALID_VALUE']],
            ['', ['COMPLETENESS_REQUIRED_EMPTY']],                 // obligatorio vacío
            [731, []],                                             // número nativo de Excel
            [73, $invalido],                                       // número nativo ausente del catálogo
        ];

        $libro = $this->libroValido($definicion);
        $libro['CONSULTORIA']['f'] = [];
        foreach ($casos as $i => [$codigo]) {
            $fila = $this->filaValida($hoja, $i + 1);
            $fila['ID_CINE_CAMPO_DETALLADO'] = is_int($codigo) ? '' : $codigo;
            $libro['CONSULTORIA']['f'][] = $fila;
        }

        $ruta = $this->escribir($libro);
        $letra = Coordinate::stringFromColumnIndex(array_search('ID_CINE_CAMPO_DETALLADO', $libro['CONSULTORIA']['h'], true) + 1);
        $wb = IOFactory::load($ruta);
        foreach ($casos as $i => [$codigo]) {
            if (is_int($codigo)) {
                $wb->getSheetByName('CONSULTORIA')->setCellValueExplicit($letra . ($i + 2), $codigo, DataType::TYPE_NUMERIC);
            }
        }
        (new Xlsx($wb))->save($ruta);
        $wb->disconnectWorksheets();

        $porCelda = [];
        foreach ($this->prevalidarRuta($ruta, $definicion) as $e) {
            self::assertSame('ID_CINE_CAMPO_DETALLADO', $e->column, "Solo errores en la columna CINE: {$e->code} {$e->cell}");
            $porCelda[$e->cell][] = $e->code;
        }

        foreach ($casos as $i => [$codigo, $esperado]) {
            self::assertSame($esperado, $porCelda[$letra . ($i + 2)] ?? [], 'Código ' . json_encode($codigo));
        }
    }

    public function test_encabezado_incorrecto_es_error_tecnico_controlado(): void
    {
        $this->registrarTablaCine("CODIGO;FECHA_INICIAL;FECHA_FINAL\n11;01/01/1900;\n");
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [DominiosReferencia::declarar(['name' => 'ID_CINE_CAMPO_DETALLADO'])]]]];

        $this->expectException(ReferenciaNoDisponible::class);
        $this->expectExceptionMessage('no está registrada');
        DominiosReferencia::aplicar($definicion, 2026, 1);
    }

    /** El catálogo institucional local coincide con la lista aprobada en INC-004 (111 códigos, sin 73). */
    public function test_catalogo_institucional_local(): void
    {
        $filas = array_map(static fn ($l) => str_getcsv($l, ';', '"', ''), array_filter(explode("\n", (string) file_get_contents(base_path(self::CSV_INSTITUCIONAL)))));
        $encabezado = array_map(static fn ($x) => preg_replace('/^\xEF\xBB\xBF/', '', $x), array_shift($filas));
        $codigos = array_column($filas, array_search('ID_CINE_CAMPO_DETALLADO', $encabezado, true));

        self::assertCount(111, $codigos);
        self::assertCount(111, array_unique($codigos));
        foreach (['11', '21', '31', '731', '732', '1011', '1088'] as $c) {
            self::assertContains($c, $codigos);
        }
        foreach (['73', '0731', '9999'] as $c) {
            self::assertNotContains($c, $codigos);
        }
        self::assertSame([], array_filter($codigos, static fn ($c) => preg_match('/^[1-9][0-9]{1,3}$/', $c) !== 1), 'Solo dígitos, 2-4, sin ceros iniciales.');
    }
}
