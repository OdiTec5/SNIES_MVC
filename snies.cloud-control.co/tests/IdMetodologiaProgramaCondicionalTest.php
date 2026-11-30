<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\ObligatoriedadDocumental;

/**
 * INC-003-B: ID_METODOLOGIA_PROGRAMA (2199, DOCENTE_UNIVERSIDAD_PUBLICA) es
 * obligatoria solo para el docente con título (ID_NIVEL_MAX_ESTUDIO 1..9 u
 * 11); con nivel 10 (docente sin título) puede quedar vacía. Aprobación
 * funcional expresa del propietario y respaldo documental indirecto (ver
 * ObligatoriedadDocumental). Motor completo sobre el archivo oficial real.
 */
class IdMetodologiaProgramaCondicionalTest extends TestCase
{
    use LibroOficialTrait;

    private const HOJA = 'DOCENTE_UNIVERSIDAD_PUBLICA';

    private const CAMPO = 'ID_METODOLOGIA_PROGRAMA';

    /** Las demás columnas «docente con título» diligenciadas: la prueba aísla la regla de INC-003-B. */
    private const CON_TITULO_COMPLETO = ['TITULO_RECIBIDO' => 'MAGISTER', 'FECHA_GRADO' => '01/01/2010', 'ID_PAIS_INSTITUCION_ESTUDIO' => '170', 'ID_IES_ESTUDIO' => '1'];

    private static ?array $definicion = null;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    /** Declaración: condición reutilizada (DOCENTE_CON_TITULO), sin `empty_when` y sin obligatoriedad absoluta. */
    public function test_declaracion_reutiliza_la_condicion_docente_con_titulo(): void
    {
        $columna = $this->columna(self::CAMPO);
        $hermana = $this->columna('TITULO_RECIBIDO');

        self::assertFalse($columna['required']);
        self::assertSame('A', $columna['condicional_documental']);
        self::assertSame($hermana['required_when'], $columna['required_when'], 'Misma condición que D-6.6-2.');
        self::assertSame(['column' => 'ID_NIVEL_MAX_ESTUDIO', 'in' => ['1', '2', '3', '4', '5', '6', '7', '8', '9', '11']], $columna['required_when']);
        self::assertArrayNotHasKey('empty_when', $columna, 'No se obliga a dejarla vacía con nivel 10.');
        self::assertSame('digits', $columna['type'], 'Formato conservado.');
        self::assertSame(1, $columna['max_length'], 'Longitud conservada.');
        self::assertSame('6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73', ObligatoriedadDocumental::para(self::HOJA, self::CAMPO)['fuente']);
    }

    /** B1: nivel 10 y metodología vacía -> sin error. */
    public function test_b1_nivel_10_metodologia_vacia_sin_error(): void
    {
        self::assertSame([], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '10', self::CAMPO => '']));
    }

    /** B2: niveles con título (incluido 11) y metodología vacía -> error condicional en su celda. */
    public function test_b2_niveles_con_titulo_exigen_la_metodologia(): void
    {
        foreach (['1', '3', '9', '11'] as $nivel) {
            self::assertSame(
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|' . self::CAMPO],
                $this->errores(['ID_NIVEL_MAX_ESTUDIO' => $nivel, self::CAMPO => ''] + self::CON_TITULO_COMPLETO),
                "Nivel {$nivel}"
            );
        }
    }

    /** B3: nivel válido y metodología válida -> sin errores. */
    public function test_b3_nivel_y_metodologia_validos(): void
    {
        self::assertSame([], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '3', self::CAMPO => '1'] + self::CON_TITULO_COMPLETO));
        self::assertSame([], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '10', self::CAMPO => '2']), 'Nivel 10 puede diligenciarla.');
    }

    /** B4: metodología diligenciada inválida -> se conservan formato y longitud, con y sin título. */
    public function test_b4_metodologia_invalida_conserva_formato_y_longitud(): void
    {
        foreach (['3', '10'] as $nivel) {
            $base = ['ID_NIVEL_MAX_ESTUDIO' => $nivel] + ($nivel === '3' ? self::CON_TITULO_COMPLETO : []);
            self::assertSame(['FORMAT_INVALID_TYPE|' . self::HOJA . '|2|' . self::CAMPO], $this->errores([self::CAMPO => 'A'] + $base), "Nivel {$nivel}");
            self::assertSame(['FORMAT_MAX_LENGTH|' . self::HOJA . '|2|' . self::CAMPO], $this->errores([self::CAMPO => '12'] + $base), "Nivel {$nivel}");
        }
    }

    /** B5: nivel vacío -> solo su propia obligatoriedad (sin obligatoriedad derivada ni suposición de «sin título»). */
    public function test_b5_nivel_vacio(): void
    {
        self::assertSame(
            ['COMPLETENESS_REQUIRED_EMPTY|' . self::HOJA . '|2|ID_NIVEL_MAX_ESTUDIO'],
            $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '', self::CAMPO => ''] + self::CON_TITULO_COMPLETO)
        );
    }

    /** B6: nivel inválido -> solo su dominio. */
    public function test_b6_nivel_invalido(): void
    {
        foreach (['12', '0', 'X'] as $nivel) {
            $errores = $this->errores(['ID_NIVEL_MAX_ESTUDIO' => $nivel, self::CAMPO => ''] + self::CON_TITULO_COMPLETO);
            self::assertSame([], array_values(array_filter($errores, static fn ($e) => str_contains($e, self::CAMPO))), "Nivel '{$nivel}'");
            self::assertNotSame([], $errores, "Nivel '{$nivel}': el nivel inválido se sigue reportando.");
        }
    }

    /** B7: las demás reglas de titulación docente no cambian. */
    public function test_b7_demas_reglas_de_titulacion_sin_cambios(): void
    {
        $vacias = ['TITULO_RECIBIDO' => '', 'FECHA_GRADO' => '', 'ID_PAIS_INSTITUCION_ESTUDIO' => '', 'TITULO_CONVALIDADO' => '', 'ID_IES_ESTUDIO' => '', 'NOMBRE_INSTITUCION_ESTUDIO' => ''];

        self::assertSame([
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|FECHA_GRADO',
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|ID_METODOLOGIA_PROGRAMA',
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|ID_PAIS_INSTITUCION_ESTUDIO',
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|NOMBRE_INSTITUCION_ESTUDIO',
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|TITULO_RECIBIDO',
        ], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '3', self::CAMPO => ''] + $vacias), 'Con título: las 4 anteriores + la nueva.');
        self::assertSame([], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '10', self::CAMPO => ''] + $vacias), 'Sin título: ninguna.');

        foreach (['FECHA_INGRESO', 'APLICA_DECRETO_1279', 'ID_NIVEL_MAX_ESTUDIO', 'NUM_DOCUMENTO', 'ID_TIPO_DOCUMENTO'] as $absoluta) {
            self::assertTrue($this->columna($absoluta)['required'], "{$absoluta} sigue obligatoria.");
        }
    }

    /** B8: obligatoriedad y formato son independientes; un mismo valor no produce dos errores. */
    public function test_b8_interaccion_obligatoriedad_y_formato(): void
    {
        self::assertSame(['FORMAT_INVALID_TYPE|' . self::HOJA . '|2|' . self::CAMPO], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '3', self::CAMPO => 'Z'] + self::CON_TITULO_COMPLETO));
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|2|' . self::CAMPO], $this->errores(['ID_NIVEL_MAX_ESTUDIO' => '3', self::CAMPO => " \u{00A0}"] + self::CON_TITULO_COMPLETO), 'Solo espacios = vacía.');
    }

    /** B9: DOCENTE_CONTRATO.ID_METODOLOGIA (programa de contratación) sigue obligatoria. */
    public function test_b9_docente_contrato_id_metodologia_sin_cambios(): void
    {
        $contrato = array_column(array_column($this->definicion()['sheets'], null, 'name')['DOCENTE_CONTRATO']['columns'], null, 'name')['ID_METODOLOGIA'];

        self::assertTrue($contrato['required']);
        self::assertArrayNotHasKey('required_when', $contrato);
        self::assertNull(ObligatoriedadDocumental::para('DOCENTE_CONTRATO', 'ID_METODOLOGIA'));
    }

    /** B10: flujo real con .xlsx: coordenada física y anotado con la celda resaltada; el original intacto. */
    public function test_b10_flujo_real_con_celda_y_anotado(): void
    {
        $definicion = $this->definicion();
        $libro = $this->libroValido($definicion);
        $libro[self::HOJA]['f'] = [
            ['ID_NIVEL_MAX_ESTUDIO' => '10', self::CAMPO => ''] + $libro[self::HOJA]['f'][0],
            ['ID_NIVEL_MAX_ESTUDIO' => '3', self::CAMPO => ''] + self::CON_TITULO_COMPLETO + $libro[self::HOJA]['f'][0],
        ];
        $ruta = $this->escribir($libro);
        $huella = hash_file('sha256', $ruta);

        $errores = $this->prevalidarRuta($ruta, $definicion);
        $encabezados = $libro[self::HOJA]['h'];
        $celda = MapaColumnas::letraColumna(array_search(self::CAMPO, $encabezados, true)) . '3';

        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA . '|3|' . self::CAMPO], $this->claves($errores));
        self::assertSame($celda, $errores[0]->cell);

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($errores), $anotado);
        $wb = IOFactory::load($anotado);

        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        self::assertSame(2, $wb->getSheetByName('Errores')->getHighestDataRow(), 'Un único hallazgo en la hoja Errores.');
        self::assertNotSame('', trim($wb->getSheetByName(self::HOJA)->getComment($celda)->getText()->getPlainText()), 'La celda queda anotada.');
        self::assertSame('', trim($wb->getSheetByName(self::HOJA)->getComment(MapaColumnas::letraColumna(array_search(self::CAMPO, $encabezados, true)) . '2')->getText()->getPlainText()), 'Nivel 10: sin anotación.');
        $wb->disconnectWorksheets();
    }

    // ===================== Apoyo =====================

    /** @return list<string> claves de error "CODIGO|hoja|fila|columna" */
    private function errores(array $valores): array
    {
        $definicion = $this->definicion();
        $libro = $this->libroValido($definicion);
        $libro[self::HOJA]['f'][0] = $valores + $libro[self::HOJA]['f'][0];

        return $this->clavesDe($libro, $definicion);
    }

    private function definicion(): array
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        return self::$definicion ??= $this->definicionOficial(self::catalogo()[2199]);
    }

    /** @return array<string, mixed> */
    private function columna(string $campo): array
    {
        return array_column(array_column($this->definicion()['sheets'], null, 'name')[self::HOJA]['columns'], null, 'name')[$campo];
    }
}
