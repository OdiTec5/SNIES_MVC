<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DominiosReferencia;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ReferenciaNoDisponible;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * INC-004-A: ID_CINE_CAMPO_DETALLADO contra la tabla de referencia registrada
 * (nunca una lista en el código del aplicativo). La lista del propietario
 * aparece aquí solo como evidencia de contraste.
 */
class DominioCineReferenciaTest extends TestCase
{
    use LibroOficialTrait;
    use TablaReferenciaDePruebaTrait;

    private const TABLA_INSTITUCIONAL = 'storage/tablas_referencia/eabb7b3e725d8303e889ecbc04c6c35d.csv';

    /** Lista confirmada por el propietario (INC-004-A). */
    private const CODIGOS_PROPIETARIO = '11,21,31,111,112,113,114,211,212,213,214,215,221,222,223,231,232,311,312,313,314,321,322,'
        . '411,412,413,414,415,416,417,421,511,512,521,522,531,532,533,541,542,611,612,613,711,712,713,714,715,716,721,722,723,724,'
        . '731,732,811,812,821,831,841,911,912,913,914,915,916,917,921,922,1011,1012,1013,1014,1015,1021,1022,1031,1032,1041,'
        . '315,119,188,219,229,239,288,319,329,388,419,488,519,529,539,588,619,688,719,729,788,819,888,918,919,929,988,1016,1019,1029,1039,1088';

    /** Las 10 hojas oficiales con ID_CINE_CAMPO_DETALLADO (diagnóstico INC-004). */
    private const HOJAS = [
        2624 => ['PROGRAMAS_EXTERIOR'], 2626 => ['GRUPO_INVESTIGACION', 'GRUPO_INVESTIGAD_INTERNOS_IES', 'GRUPO_INVESTIGAD_EXTERNOS_IES'],
        2628 => ['PRODUCTOS'], 2629 => ['PROY_INVESTIGAD_INTERNOS_IES', 'PROY_INVESTIGAD_EXTERNOS_IES'], 2630 => ['REDES'], 2638 => ['CONSULTORIA'], 2639 => ['CURSO'],
    ];

    protected function setUp(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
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

    /** Las 10 columnas, y solo ellas, quedan marcadas; la marca no lee ninguna tabla. */
    public function test_declaracion_en_las_10_columnas(): void
    {
        $marcadas = [];

        foreach (self::catalogo() as $id => $plantilla) {
            foreach ($this->definicionOficial($plantilla)['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $columna) {
                    if (isset($columna['tabla_referencia'])) {
                        $marcadas[$id][] = $hoja['name'];
                        self::assertSame('ID_CINE_CAMPO_DETALLADO', $columna['name']);
                        self::assertSame('digits', $columna['type'], 'Se conservan tipo,');
                        self::assertSame(4, $columna['max_length'], 'longitud');
                        self::assertTrue($columna['required'], 'y obligatoriedad.');
                    }
                }
            }
        }

        self::assertSame(self::HOJAS, $marcadas);
    }

    /** La tabla institucional registrada tiene exactamente los 111 códigos del propietario; todos se aceptan en las 10 columnas. */
    public function test_acepta_los_111_codigos_en_las_10_columnas_y_rechaza_el_73(): void
    {
        $this->registrarTablaInstitucional();
        $propietario = explode(',', self::CODIGOS_PROPIETARIO);

        foreach (self::HOJAS as $id => $hojas) {
            $definicion = DominiosReferencia::aplicar($this->definicionOficial(self::catalogo()[$id]), 2026, 1);

            foreach ($hojas as $hoja) {
                $columna = array_column(array_column($definicion['sheets'], null, 'name')[$hoja]['columns'], null, 'name')['ID_CINE_CAMPO_DETALLADO'];
                self::assertEqualsCanonicalizing($propietario, $columna['allowed_values'], "{$id} {$hoja}: dominio = tabla registrada = lista del propietario.");

                $filas = array_map(static fn ($c) => ['ID_CINE_CAMPO_DETALLADO' => $c], [...$propietario, '73', '0', '7', '99999', '0731', '731 ', '73.0']);
                $r = new PrevalidationResult();
                (new FormatValidator())->validate([$hoja => $filas], ['sheets' => [['name' => $hoja, 'columns' => [$columna]]]], $r);
                $rechazados = array_map(static fn ($e) => $e->value, array_filter($r->errors(), static fn ($e) => $e->code === 'FORMAT_INVALID_VALUE'));

                self::assertSame(['73', '0', '7', '99999', '0731', '731 ', '73.0'], array_values($rechazados), "{$id} {$hoja}: solo los inexistentes, sin completar ceros ni sustituir.");
            }
        }
    }

    /** 73: error bloqueante en su celda física, con mensaje que nombra la tabla; columna opcional vacía sin error. */
    public function test_error_bloqueante_en_la_celda(): void
    {
        $this->registrarTablaCine();
        $definicion = DominiosReferencia::aplicar(['sheets' => [['name' => 'H', 'columns' => [
            DominiosReferencia::declarar(['name' => 'ID_CINE_CAMPO_DETALLADO', 'type' => 'digits', 'max_length' => 4, 'required' => false]),
        ]]]], 2026, 1);
        $mapa = MapaColumnas::desdeHojasCrudas(['H' => ['headers' => ['A', 'B', 'ID_CINE_CAMPO_DETALLADO'], 'rows' => []]]);
        $r = new PrevalidationResult();

        (new FormatValidator($mapa))->validate(['H' => [['ID_CINE_CAMPO_DETALLADO' => '731'], ['ID_CINE_CAMPO_DETALLADO' => '73'], ['ID_CINE_CAMPO_DETALLADO' => ''], ['ID_CINE_CAMPO_DETALLADO' => null]]], $definicion, $r);

        self::assertCount(1, $r->errors());
        $e = $r->errors()[0];
        self::assertSame(['FORMAT_INVALID_VALUE', 'error', 3, 'C3', '73'], [$e->code, $e->severity, $e->row, $e->cell, $e->value]);
        self::assertSame('El código de ID_CINE_CAMPO_DETALLADO no existe en la tabla de referencia «Cine_Campo_Detallado» vigente para el periodo reportado.', $e->message);
        self::assertFalse($r->isValid());
    }

    /** Un código se carga una sola vez por contexto: la segunda aplicación no vuelve a leer la tabla. */
    public function test_catalogo_cargado_una_vez(): void
    {
        $this->registrarTablaCine();
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [DominiosReferencia::declarar(['name' => 'ID_CINE_CAMPO_DETALLADO'])]]]];
        $primera = DominiosReferencia::aplicar($definicion, 2026, 1);

        foreach ($this->tablasDePrueba as $tabla) {
            Database::getConnection()->prepare('UPDATE documentos_ayuda SET activo = 0 WHERE id = ?')->execute([$tabla['id']]);
        }

        self::assertSame($primera, DominiosReferencia::aplicar($definicion, 2026, 1), 'Sin una segunda lectura.');
    }

    /** D-A2: la vigencia de la tabla (FECHA_INICIAL/FECHA_FINAL) se cruza con el periodo de la carga. */
    public function test_vigencia_respecto_al_periodo(): void
    {
        $this->registrarTablaCine(null, '31/12/2020');
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [DominiosReferencia::declarar(['name' => 'ID_CINE_CAMPO_DETALLADO'])]]]];
        $valores = static fn (array $d) => $d['sheets'][0]['columns'][0]['allowed_values'];

        self::assertContains('11', $valores(DominiosReferencia::aplicar($definicion, 2020, 2)), 'Vigente en 2020-2.');
        DominiosReferencia::olvidar();
        self::assertNotContains('11', $valores(DominiosReferencia::aplicar($definicion, 2026, 1)), 'Vencido para 2026-1.');
        self::assertContains('731', $valores(DominiosReferencia::aplicar($definicion, 2026, 1)));
    }

    /** Tabla ausente, vacía o sin códigos vigentes, y fallo de consulta: excepción explícita, nunca aprobación. */
    public function test_tabla_no_disponible(): void
    {
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [DominiosReferencia::declarar(['name' => 'ID_CINE_CAMPO_DETALLADO'])]]]];
        $falla = function (callable $accion, string $texto): void {
            DominiosReferencia::olvidar();
            try {
                $accion();
                self::fail("Debió lanzar ReferenciaNoDisponible: {$texto}");
            } catch (ReferenciaNoDisponible $e) {
                self::assertStringContainsString($texto, $e->getMessage());
            }
        };

        $falla(static fn () => DominiosReferencia::aplicar($definicion, 2026, 1), 'no está registrada');

        $this->registrarTablaCine("ID_CINE_CAMPO_DETALLADO;FECHA_INICIAL;FECHA_FINAL\n");
        $falla(static fn () => DominiosReferencia::aplicar($definicion, 2026, 1), 'está vacía');
        $this->eliminarTablasDePrueba();

        $this->registrarTablaCine("ID_CINE_CAMPO_DETALLADO;FECHA_INICIAL;FECHA_FINAL\n11;01/01/1900;31/12/2000\n");
        $falla(static fn () => DominiosReferencia::aplicar($definicion, 2026, 1), 'no tiene códigos vigentes');

        $roto = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $falla(static fn () => DominiosReferencia::aplicar($definicion, 2026, 1, $roto), 'No fue posible consultar');

        DominiosReferencia::olvidar();
        self::assertSame(['sheets' => [['name' => 'H', 'columns' => [['name' => 'OTRA']]]]], DominiosReferencia::aplicar(['sheets' => [['name' => 'H', 'columns' => [['name' => 'OTRA']]]]], 2026, 1, $roto), 'Sin columnas marcadas no se consulta nada.');
    }

    private function registrarTablaInstitucional(): void
    {
        if (!is_file(base_path(self::TABLA_INSTITUCIONAL))) {
            self::markTestSkipped('No está el CSV institucional de la tabla CINE en storage/tablas_referencia.');
        }

        $this->registrarTablaCine((string) file_get_contents(base_path(self::TABLA_INSTITUCIONAL)));
    }
}
