<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Env;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;

/**
 * INC-007-A y D1: ID_FUENTE_NACIONAL_INVESTIG / VALOR_FINANCIACION_NACIONAL en
 * la movilidad hacia Colombia: 2618 (código 100) MOV_DOCENTE_HACIA_COLOMBIA,
 * 2620 MOV_ESTUD_HACIA_COLOMBIA y 2622 MOV_ADMITIVO_HACIA_COLOMBIA, con la
 * matriz aprobada por el propietario. Recorrido real: Excel oficial → lector →
 * adaptador → motor. Las demás hojas con la misma pareja no cambian.
 */
class FinanciacionNacionalMovilidadTest extends TestCase
{
    use LibroOficialTrait;

    private const HOJA = 'MOV_DOCENTE_HACIA_COLOMBIA';

    /** Hojas con la Regla 06 (plantilla => hoja). */
    private const HACIA_COLOMBIA = [2618 => 'MOV_DOCENTE_HACIA_COLOMBIA', 2620 => 'MOV_ESTUD_HACIA_COLOMBIA', 2622 => 'MOV_ADMITIVO_HACIA_COLOMBIA'];

    /** Las 8 hojas con ID_FUENTE_NACIONAL_INVESTIG (Regla 07). */
    private const OCHO_HOJAS = self::HACIA_COLOMBIA + [
        2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR',
        2627 => 'OTRAS_ACTIV_FTE_NACIONAL', 2629 => 'PROY_INVEST_FTE_NACIONAL',
    ];
    private const FUENTE = 'ID_FUENTE_NACIONAL_INVESTIG';
    private const VALOR = 'VALOR_FINANCIACION_NACIONAL';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    /** Matriz obligatoria y casos adicionales: resultado exacto por fila, sin errores derivados en otras columnas. */
    public function test_matriz_de_financiacion_nacional(): void
    {
        $sinError = [];
        $importe = ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY@' . self::VALOR];
        $fuenteObligatoria = ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY@' . self::FUENTE];
        $dominio = ['FORMAT_INVALID_VALUE@' . self::FUENTE];
        $longitudYDominio = ['FORMAT_MAX_LENGTH@' . self::FUENTE, 'FORMAT_INVALID_VALUE@' . self::FUENTE];
        $formatoImporte = ['FORMAT_INVALID_TYPE@' . self::VALOR];

        $casos = [
            // Matriz obligatoria del propietario (INC-007 D7: dominio documental 1..22).
            ['', '', $sinError],
            ['1', '5000000', $sinError],
            ['2', '', $importe],
            ['12', '25000000', $sinError],
            ['20', '', $importe],
            ['21', '5000000', $sinError],
            ['21', '', $importe],
            ['22', '5000000', $sinError],
            ['22', '', $importe],
            ['23', '', $dominio],
            ['ABC', '', $longitudYDominio],
            ['', '5000000', $fuenteObligatoria],
            ['1', 'ABC', $formatoImporte],
            ['', '0', $fuenteObligatoria],
            // Fuentes fuera del dominio: error solo en la fuente, nunca exigen el importe.
            ['0', '', $dominio],
            ['-1', '', $dominio],
            ['1.5', '', $longitudYDominio],
            ['001', '', $longitudYDominio],
            ['021', '', $longitudYDominio],
            ['01', '', $dominio],
            ['99', '', $dominio],
            ['23', '5000000', $dominio],
            ['23', 'ABC', [...$dominio, ...$formatoImporte]],
            // Importe: 0 es un valor informado; negativo y decimal no cumplen «numérico (10) en pesos».
            ['1', '0', $sinError],
            ['', '0', $fuenteObligatoria],
            ['1', '-5', $formatoImporte],
            ['1', '5.5', $formatoImporte],
            ['1', '12345678901', ['FORMAT_MAX_LENGTH@' . self::VALOR]],
            ['', 'ABC', [...$fuenteObligatoria, ...$formatoImporte]],
            // Espacios exteriores: tratamiento existente de las columnas numéricas (sin recortar).
            [' 1 ', '', $dominio],
            ['1', ' 5000000 ', $formatoImporte],
        ];

        foreach (ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG as $codigo) {
            $casos[] = [$codigo, '', $importe];
            $casos[] = [$codigo, '1000', $sinError];
        }

        foreach (self::HACIA_COLOMBIA as $id => $hoja) {
            [, $porFila] = $this->prevalidarCasos(array_map(static fn ($c) => [$c[0], $c[1]], $casos), $id, $hoja);

            foreach ($casos as $i => [$fuente, $valor, $esperado]) {
                $obtenido = $porFila[$i + 2] ?? [];
                sort($obtenido);
                sort($esperado);
                self::assertSame($esperado, $obtenido, sprintf('%d %s · fila %d: fuente %s, importe %s.', $id, $hoja, $i + 2, json_encode($fuente), json_encode($valor)));
            }

            self::assertSame([], array_diff_key($porFila, array_flip(range(2, count($casos) + 1))), "{$id}: ningún error fuera de las filas de los casos.");
        }
    }

    /**
     * D7: el dominio es exactamente el documentado en la nota oficial de la fuente (1..22),
     * idéntica en las 8 hojas que la tienen; 21 y 22 se aceptan y 23 no.
     */
    public function test_dominio_documental_1_a_22(): void
    {
        self::assertSame(array_map('strval', range(1, 22)), ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG);

        foreach (self::OCHO_HOJAS as $id => $hoja) {
            $nota = preg_replace('/\s+/u', ' ', (string) IOFactory::load(base_path($this->archivoOficialVigente((string) self::catalogo()[$id]['slug'])))
                ->getSheetByName($hoja)->getComment($this->celdaEncabezado($id, $hoja, self::FUENTE))->getText()->getPlainText());
            foreach (range(1, 22) as $codigo) {
                self::assertMatchesRegularExpression("/(?<![0-9]){$codigo} [A-ZÁÉÍÓÚ]/u", $nota, "{$id} {$hoja}: la nota documenta el código {$codigo}.");
            }
            self::assertStringContainsString('21 Recursos Personales', $nota, "{$id}");
            self::assertStringContainsString('22 Ministerio de la Igualdad y Equidad', $nota, "{$id}");
            self::assertDoesNotMatchRegularExpression('/(?<![0-9(])23 [A-ZÁÉÍÓÚ]/u', $nota, "{$id}: no hay código 23.");
        }
    }

    /**
     * D2 y D3: dominio 1..22 en la movilidad hacia el exterior (fuente opcional, sin dependencia con
     * el importe) y en 2627/2629 (fuente obligatoria, sin condiciones nuevas).
     */
    public function test_dominio_en_exterior_y_en_investigacion(): void
    {
        $dominio = ['FORMAT_INVALID_VALUE@' . self::FUENTE];
        foreach ([2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'] as $id => $hoja) {
            $casos = [['', '', []], ['1', '', []], ['21', '', []], ['22', '5000000', []], ['', '5000000', []], ['23', '', $dominio], ['0', '', $dominio], ['01', '', $dominio],
                ['ABC', '', ['FORMAT_MAX_LENGTH@' . self::FUENTE, 'FORMAT_INVALID_VALUE@' . self::FUENTE]], ['1', 'ABC', ['FORMAT_INVALID_TYPE@' . self::VALOR]]];
            [, $porFila] = $this->prevalidarCasos(array_map(static fn ($c) => [$c[0], $c[1]], $casos), $id, $hoja);
            foreach ($casos as $i => [$f, $v, $esperado]) {
                $obtenido = $porFila[$i + 2] ?? [];
                sort($obtenido);
                sort($esperado);
                self::assertSame($esperado, $obtenido, sprintf('%d · fuente %s, importe %s', $id, json_encode($f), json_encode($v)));
            }
        }

        foreach ([2627 => 'OTRAS_ACTIV_FTE_NACIONAL', 2629 => 'PROY_INVEST_FTE_NACIONAL'] as $id => $hoja) {
            $casos = [['', ['COMPLETENESS_REQUIRED_EMPTY@' . self::FUENTE]], ['1', []], ['21', []], ['22', []], ['23', $dominio], ['01', $dominio], ['0', $dominio]];
            [, $porFila] = $this->prevalidarCasos(array_map(static fn ($c) => [$c[0], null], $casos), $id, $hoja);
            foreach ($casos as $i => [$f, $esperado]) {
                self::assertSame($esperado, $porFila[$i + 2] ?? [], sprintf('%d · fuente %s', $id, json_encode($f)));
            }
        }
    }

    /** Importes nativos de Excel (contable y separador de miles) se validan por su valor; el texto con símbolos sigue siendo error. */
    public function test_importes_nativos_y_textuales(): void
    {
        [, $porFila] = $this->prevalidarCasos([['1', 'NATIVO_CONTABLE'], ['1', 'NATIVO_MILES'], ['1', '$ 2.899.923.500'], ['', 'NATIVO_MILES']]);

        self::assertSame([], $porFila[2] ?? [], 'Contable nativo: sin error.');
        self::assertSame([], $porFila[3] ?? [], 'Miles nativo: sin error.');
        self::assertEqualsCanonicalizing(['FORMAT_MAX_LENGTH@' . self::VALOR, 'FORMAT_INVALID_TYPE@' . self::VALOR], $porFila[4] ?? [], 'Texto con símbolos: 15 caracteres y no dígitos.');
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY@' . self::FUENTE], $porFila[5] ?? [], 'Importe nativo sin fuente: fuente obligatoria.');
    }

    /** Celda exacta, mensaje y severidad; el Excel anotado conserva contenido y formato originales. */
    public function test_celda_mensaje_y_anotado(): void
    {
        $definicion = $this->definicionOficial(self::catalogo()[2618]);
        $libro = $this->libroCon($definicion, [['2', ''], ['', '5000000'], ['', '']]);
        $ruta = $this->escribir($libro);
        $errores = $this->prevalidarRuta($ruta, $definicion);
        $columna = static fn (string $n) => Coordinate::stringFromColumnIndex(array_search($n, $libro[self::HOJA]['h'], true) + 1);

        $porCelda = [];
        foreach ($errores as $e) {
            $porCelda[$e->cell] = [$e->code, $e->severity, $e->message];
        }

        self::assertCount(2, $errores);
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'error', 'El campo VALOR_FINANCIACION_NACIONAL es obligatorio cuando ID_FUENTE_NACIONAL_INVESTIG es 2.'], $porCelda[$columna(self::VALOR) . '2']);
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'error', 'El campo ID_FUENTE_NACIONAL_INVESTIG es obligatorio cuando VALOR_FINANCIACION_NACIONAL es 5000000.'], $porCelda[$columna(self::FUENTE) . '3']);

        $anotado = $this->temporal();
        (new \Servicio\Prevalidacion\Excel\ExcelAnnotator())->anotar($ruta, $this->comoDetalles($errores), $anotado);
        $original = IOFactory::load($ruta)->getSheetByName(self::HOJA);
        $resultado = IOFactory::load($anotado)->getSheetByName(self::HOJA);

        foreach ([2, 3, 4] as $fila) {
            foreach ([self::FUENTE, self::VALOR] as $n) {
                $celda = $columna($n) . $fila;
                self::assertSame($original->getCell($celda)->getValue(), $resultado->getCell($celda)->getValue(), "{$celda}: contenido intacto.");
            }
        }

        self::assertSame('FFC7CE', $resultado->getStyle($columna(self::VALOR) . '2')->getFill()->getStartColor()->getRGB());
        self::assertSame('FFC7CE', $resultado->getStyle($columna(self::FUENTE) . '3')->getFill()->getStartColor()->getRGB());
        self::assertNotSame('FFC7CE', $resultado->getStyle($columna(self::VALOR) . '4')->getFill()->getStartColor()->getRGB(), 'Fila sin fuente ni importe: sin marca.');
    }

    /** Alcance: la regla cambia solo las 3 hojas autorizadas; las demás hojas con la fuente conservan su definición. */
    public function test_alcance_limitado_a_las_hojas_autorizadas(): void
    {
        $columnas = function (int $id, string $hoja): array {
            return array_column($this->hojasDeDatos($this->definicionOficial(self::catalogo()[$id]))[$hoja]['columns'], null, 'name');
        };

        foreach (self::HACIA_COLOMBIA as $id => $hoja) {
            $c = $columnas($id, $hoja);
            self::assertFalse($c[self::VALOR]['required'], "{$id}");
            self::assertSame(['column' => self::FUENTE, 'in' => ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG], $c[self::VALOR]['required_when']);
            self::assertSame(['column' => self::VALOR, 'not_in' => ['']], $c[self::FUENTE]['required_when']);
            self::assertSame(ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG, $c[self::FUENTE]['allowed_values']);
            self::assertSame(['digits', 2, 'digits', 10], [$c[self::FUENTE]['type'], $c[self::FUENTE]['max_length'], $c[self::VALOR]['type'], $c[self::VALOR]['max_length']], "{$id}: formato y longitud documentales intactos.");
        }

        // D2: movilidad hacia el exterior; solo el dominio documental de la fuente, sin condiciones nuevas.
        foreach ([2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'] as $id => $hoja) {
            $c = $columnas($id, $hoja);
            self::assertFalse($c[self::FUENTE]['required'], "{$id}: fuente opcional, como su nota.");
            self::assertFalse($c[self::VALOR]['required'], "{$id}: importe opcional (clase C).");
            self::assertSame('C', $c[self::VALOR]['condicional_documental'], "{$id}");
            self::assertArrayNotHasKey('required_when', $c[self::VALOR]);
            self::assertArrayNotHasKey('required_when', $c[self::FUENTE]);
            self::assertSame(ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG, $c[self::FUENTE]['allowed_values']);
            self::assertSame(['digits', 2, 'digits', 10], [$c[self::FUENTE]['type'], $c[self::FUENTE]['max_length'], $c[self::VALOR]['type'], $c[self::VALOR]['max_length']], "{$id}");
        }

        // D3: fuente obligatoria de investigación con el dominio documental; sin condiciones nuevas.
        foreach ([2627 => 'OTRAS_ACTIV_FTE_NACIONAL', 2629 => 'PROY_INVEST_FTE_NACIONAL'] as $id => $hoja) {
            $c = $columnas($id, $hoja);
            self::assertTrue($c[self::FUENTE]['required'], "{$id}: conserva su obligatoriedad.");
            self::assertSame(ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG, $c[self::FUENTE]['allowed_values']);
            self::assertArrayNotHasKey('required_when', $c[self::FUENTE]);
            self::assertSame(['digits', 2], [$c[self::FUENTE]['type'], $c[self::FUENTE]['max_length']], "{$id}");
        }
    }

    // ---------- Utilidades ----------

    /**
     * @param list<array{0: string, 1: ?string}> $casos fuente/importe por fila; NATIVO_CONTABLE y NATIVO_MILES escriben 2899923500 como número
     * @return array{0: array, 1: array<int, list<string>>} definición y "CODIGO@COLUMNA" por fila física
     */
    private function prevalidarCasos(array $casos, int $id = 2618, string $nombreHoja = self::HOJA): array
    {
        $definicion = $this->definicionOficial(self::catalogo()[$id]);
        $libro = $this->libroCon($definicion, $casos, $nombreHoja);
        $ruta = $this->escribir($libro);

        $nativos = array_filter($casos, static fn ($c) => $c[1] !== null && str_starts_with($c[1], 'NATIVO_'));
        if ($nativos !== []) {
            $wb = IOFactory::load($ruta);
            $hoja = $wb->getSheetByName($nombreHoja);
            $col = array_search(self::VALOR, $libro[$nombreHoja]['h'], true) + 1;
            foreach ($nativos as $i => [, $tipo]) {
                $celda = Coordinate::stringFromColumnIndex($col) . ($i + 2);
                $hoja->setCellValueExplicit($celda, 2899923500, DataType::TYPE_NUMERIC);
                $hoja->getStyle($celda)->getNumberFormat()->setFormatCode(
                    $tipo === 'NATIVO_CONTABLE' ? '_-"$"* #,##0_-;-"$"* #,##0_-;_-"$"* "-"_-;_-@_-' : '#,##0'
                );
            }
            (new Xlsx($wb))->save($ruta);
            $wb->disconnectWorksheets();
        }

        $porFila = [];
        foreach ($this->prevalidarRuta($ruta, $definicion) as $e) {
            $porFila[$e->row ?? 0][] = "{$e->code}@{$e->column}";
        }

        return [$definicion, $porFila];
    }

    /** @param list<array{0: string, 1: string}> $casos */
    private function libroCon(array $definicion, array $casos, string $nombreHoja = self::HOJA): array
    {
        $libro = $this->libroValido($definicion);
        $hoja = $this->hojasDeDatos($definicion)[$nombreHoja];
        $libro[$nombreHoja]['f'] = [];

        foreach ($casos as $i => [$fuente, $valor]) {
            $fila = $this->filaValida($hoja, $i + 1);
            $fila[self::FUENTE] = $fuente;
            if ($valor !== null) { // null: la hoja no tiene columna de importe (2627, 2629).
                $fila[self::VALOR] = str_starts_with($valor, 'NATIVO_') ? '' : $valor;
            }
            $libro[$nombreHoja]['f'][] = $fila;
        }

        return $libro;
    }

    /** Coordenada del encabezado de una columna en la hoja oficial. */
    private function celdaEncabezado(int $id, string $hoja, string $columna): string
    {
        $nombres = array_column($this->hojasDeDatos($this->definicionOficial(self::catalogo()[$id]))[$hoja]['columns'], 'name');

        return Coordinate::stringFromColumnIndex(array_search($columna, $nombres, true) + 1) . '1';
    }
}
