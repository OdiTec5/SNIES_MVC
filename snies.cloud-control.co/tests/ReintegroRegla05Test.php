<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;

/**
 * Sprint 4, regla 05: reintegro de estudiantes antes de 1998, solo en la
 * plantilla oficial "Matriculados" (1337). Excel oficial local (equivalente,
 * no verificado contra producción) en solo lectura; libros sintéticos en el
 * directorio temporal; catálogo de la base aislada en solo lectura.
 */
class ReintegroRegla05Test extends TestCase
{
    use LibroOficialTrait;

    private const HOJA = 'MATRICULADO';

    private const CONTROL = 'ES_REINTEGRO_ESTD_ANTES_DE1998';

    protected function setUp(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    private function definicion(): array
    {
        return $this->definicionOficial(self::catalogo()[1337]);
    }

    private function fila(array $cambios, int $n = 1): array
    {
        return $cambios + $this->filaValida($this->hojasDeDatos($this->definicion())[self::HOJA], $n);
    }

    /** @param list<array<string,mixed>> $filas */
    private function libro(array $filas): array
    {
        $libro = $this->libroValido($this->definicion());
        $libro[self::HOJA]['f'] = $filas;

        return $libro;
    }

    public function test_la_plantilla_y_sus_tres_encabezados_existen_en_el_oficial(): void
    {
        $p = self::catalogo()[1337];
        self::assertSame(['Matriculados', 'matriculados', 'estudiantil'], [$p['nombre'], $p['slug'], $p['modulo']]);

        $encabezados = IOFactory::load(base_path($p['archivo']))->getSheetByName(self::HOJA)->rangeToArray('M1:O1')[0];
        self::assertSame([self::CONTROL, 'AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO'], $encabezados);

        $columnas = array_column($this->hojasDeDatos($this->definicion())[self::HOJA]['columns'], null, 'name');
        self::assertSame(['S', 'N'], $columnas[self::CONTROL]['allowed_values']);
        self::assertTrue($columnas[self::CONTROL]['required'], 'Obligatoriedad original del control.');

        foreach (['AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO'] as $dependiente) {
            self::assertSame(['column' => self::CONTROL, 'in' => ['S']], $columnas[$dependiente]['required_when']);
            self::assertArrayNotHasKey('empty_when', $columnas[$dependiente]);
            self::assertArrayNotHasKey('periodo_ref', $columnas[$dependiente], 'No se compara con el periodo.');
            self::assertTrue($columnas[$dependiente]['must_exist']);
        }
    }

    public function test_matriz_de_casos(): void
    {
        $casos = [
            ['S', '1997', '1', []],
            ['S', '1997', '', ['SEMESTRE_PRIMER_CURSO']],
            ['S', '', '2', ['AÑO_PRIMER_CURSO']],
            ['S', '', '', ['AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO']],
            ['S', '   ', '1', ['AÑO_PRIMER_CURSO']],
            ['S', '1997', "\u{00A0} ", ['SEMESTRE_PRIMER_CURSO']],
            ['N', '', '', []],
            ['N', '1997', '1', []],
            ['N', '1997', '', []],
            ['N', '', '2', []],
        ];
        $filas = [];
        $esperado = [];

        foreach ($casos as $i => [$control, $anio, $semestre, $faltan]) {
            $filas[] = $this->fila([self::CONTROL => $control, 'AÑO_PRIMER_CURSO' => $anio, 'SEMESTRE_PRIMER_CURSO' => $semestre], $i + 1);

            foreach ($faltan as $columna) {
                $esperado[] = 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|' . ($i + 2) . "|{$columna}";
            }
        }

        sort($esperado);
        $errores = $this->prevalidarRuta($this->escribir($this->libro($filas)), $this->definicion());
        self::assertSame($esperado, $this->claves($errores), 'Cada fila se evalúa de forma independiente.');

        foreach ($errores as $e) {
            self::assertSame(['N', 'O'][$e->column === 'AÑO_PRIMER_CURSO' ? 0 : 1] . $e->row, $e->cell, 'Coordenada física real.');
            self::assertSame("El campo {$e->column} es obligatorio cuando " . self::CONTROL . ' es S.', $e->message);
        }
    }

    public function test_control_invalido_o_vacio_no_genera_errores_derivados(): void
    {
        foreach (['X', 's', 'n', 'SI', 'NO', '1', '0'] as $i => $valor) {
            $filas = [$this->fila([self::CONTROL => $valor, 'AÑO_PRIMER_CURSO' => '', 'SEMESTRE_PRIMER_CURSO' => ''], $i + 1)];
            $claves = $this->claves($this->prevalidarRuta($this->escribir($this->libro($filas)), $this->definicion()));
            // Solo formato sobre el control ("SI"/"NO" además exceden su longitud original de 1).
            $esperado = ['FORMAT_INVALID_VALUE|' . self::HOJA . '|2|' . self::CONTROL];
            if (mb_strlen($valor) > 1) {
                $esperado[] = 'FORMAT_MAX_LENGTH|' . self::HOJA . '|2|' . self::CONTROL;
            }
            self::assertSame($esperado, $claves, $valor);
        }

        $filas = [$this->fila([self::CONTROL => '', 'AÑO_PRIMER_CURSO' => '', 'SEMESTRE_PRIMER_CURSO' => ''])];
        self::assertSame(
            ['COMPLETENESS_REQUIRED_EMPTY|' . self::HOJA . '|2|' . self::CONTROL],
            $this->claves($this->prevalidarRuta($this->escribir($this->libro($filas)), $this->definicion())),
            'Vacío: solo su obligatoriedad original.'
        );
    }

    public function test_con_n_los_campos_informados_conservan_sus_reglas_originales(): void
    {
        $filas = [$this->fila([self::CONTROL => 'N', 'AÑO_PRIMER_CURSO' => '19975', 'SEMESTRE_PRIMER_CURSO' => '12'])];

        self::assertSame(
            ['FORMAT_MAX_LENGTH|' . self::HOJA . '|2|AÑO_PRIMER_CURSO', 'FORMAT_MAX_LENGTH|' . self::HOJA . '|2|SEMESTRE_PRIMER_CURSO'],
            $this->claves($this->prevalidarRuta($this->escribir($this->libro($filas)), $this->definicion()))
        );
    }

    public function test_cada_encabezado_eliminado_es_error_estructural(): void
    {
        foreach ([self::CONTROL, 'AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO'] as $columna) {
            $libro = $this->libro([$this->fila([self::CONTROL => 'S', 'AÑO_PRIMER_CURSO' => '', 'SEMESTRE_PRIMER_CURSO' => ''])]);
            $libro[self::HOJA]['h'] = array_values(array_diff($libro[self::HOJA]['h'], [$columna]));
            $claves = $this->claves($this->prevalidarRuta($this->escribir($libro), $this->definicion()));

            self::assertContains('STRUCTURE_MISSING_COLUMN|' . self::HOJA . "|-|{$columna}", $claves);
        }
    }

    public function test_es_independiente_del_periodo_de_la_carga(): void
    {
        // La carga es del periodo 2026-1; 1997 y 2 no generan errores de periodo.
        $filas = [$this->fila([self::CONTROL => 'S', 'AÑO_PRIMER_CURSO' => '1997', 'SEMESTRE_PRIMER_CURSO' => '2'])];

        self::assertSame([], $this->claves($this->prevalidarRuta($this->escribir($this->libro($filas)), $this->definicion())));
    }

    public function test_resaltado_correccion_y_recarga(): void
    {
        $def = $this->definicion();
        $ruta = $this->escribir($this->libro([
            $this->fila([self::CONTROL => 'S', 'AÑO_PRIMER_CURSO' => '', 'SEMESTRE_PRIMER_CURSO' => '1'], 1),
            $this->fila([self::CONTROL => 'S', 'AÑO_PRIMER_CURSO' => '1990', 'SEMESTRE_PRIMER_CURSO' => ''], 2),
        ]));
        $errores = $this->prevalidarRuta($ruta, $def);
        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($errores), $anotado);
        $wb = IOFactory::load($anotado);
        $hoja = $wb->getSheetByName(self::HOJA);

        foreach (['N2', 'O3'] as $celda) {
            self::assertSame(Fill::FILL_SOLID, $hoja->getStyle($celda)->getFill()->getFillType(), $celda);
        }

        $hoja->setCellValueExplicit('N2', '1995', 's')->setCellValueExplicit('O3', '1', 's');
        $corregido = $this->temporal();
        (new Xlsx($wb))->save($corregido);
        self::assertSame([], $this->claves($this->prevalidarRuta($corregido, $def)));
    }

    public function test_alcance_exclusivo(): void
    {
        $sinRegla = static function (array $definicion): bool {
            foreach ($definicion['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $c) {
                    if (($c['required_when']['column'] ?? null) === self::CONTROL) {
                        return false;
                    }
                }
            }

            return true;
        };

        foreach (self::catalogo() as $id => $p) {
            if ($id !== 1337) {
                self::assertTrue($sinRegla($this->definicionOficial($p)), "Plantilla {$id}");
            }
        }

        // Mismos encabezados en otra hoja, plantilla o módulo: sin regla.
        $hoja = ['name' => self::HOJA, 'columns' => [['name' => self::CONTROL], ['name' => 'AÑO_PRIMER_CURSO'], ['name' => 'SEMESTRE_PRIMER_CURSO']]];
        $otraHoja = ['name' => 'OTRA'] + $hoja;

        self::assertTrue($sinRegla(ReglasNegocioDefinicion::aplicar(['sheets' => [$hoja]], 'estudiantil', null)), 'complementaria sin slug');
        self::assertTrue($sinRegla(ReglasNegocioDefinicion::aplicar(['sheets' => [$hoja]], 'estudiantil', 'admitidos')));
        self::assertTrue($sinRegla(ReglasNegocioDefinicion::aplicar(['sheets' => [$hoja]], 'internacionalizacion', 'matriculados')));
        self::assertTrue($sinRegla(ReglasNegocioDefinicion::aplicar(['sheets' => [$otraHoja]], 'estudiantil', 'matriculados')));
        self::assertFalse($sinRegla(ReglasNegocioDefinicion::aplicar(['sheets' => [$hoja]], 'estudiantil', 'matriculados')));

        $una = ReglasNegocioDefinicion::aplicar(['sheets' => [$hoja]], 'estudiantil', 'matriculados');
        self::assertSame($una, ReglasNegocioDefinicion::aplicar($una, 'estudiantil', 'matriculados'), 'Idempotente.');
    }
}
