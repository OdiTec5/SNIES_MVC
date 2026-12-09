<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\ObligatoriedadDocumental;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Controlador\PrevalidacionController;

/**
 * Sprint 6.6 (D-6.6-1 a D-6.6-6): tipo `numero`, `min_value`/`max_value`,
 * `min_length` y su catálogo documental sobre las 57 plantillas activas.
 * Los oráculos son literales (no se derivan del catálogo que se prueba).
 */
class RangosDocumentalesTest extends TestCase
{
    use LibroOficialTrait;

    private const HISTORICO_MAYOR_O_IGUAL_A_0 = [
        'CANT_PERSONAL_AUXILIAR', 'CANT_PERSONAL_TECNICO', 'CANT_PERSONAL_PROFESIONAL', 'CANT_PERSONAL_DIRECTIVO',
        'NUM_PROGRAMAS_EXTENSION', 'PROGR_EXTENSION_FINANC_EXTERN', 'PROGR_EXTENSION_FINANCIADO_IES', 'ANCHO_BANDA_INTERNET',
        'NUM_PUNTOS_DE_RED', 'NUM_COMPUTADORES_ESTUDIANTES', 'NUM_COMPUTADORES_PROFESORES', 'NUM_COMPUTADORES_PERS_ADMINIST',
        'NUM_BIBLIOTECAS', 'NUM_VOLUMENES_PROPIOS', 'NUM_TITULOS_PUBLIC_PERIODICAS', 'NUM_BASE_DATOS_ESPECIALIZADAS',
        'NUM_REFERENCIAS_ELECTRONICAS', 'NUM_LIBROS_ELECTRONICOS', 'NUM_TITULOS_ADQUIRIDOS', 'NUM_VOLUMENES_ADQUIRIDOS',
        'NUM_TITULOS_PROPIOS', 'M2_AREA_TOTAL_CONSTRUIDA', 'M2_AREA_UTIL', 'M2_AREA_DEPORTIVA', 'M2_AREA_AULAS',
        'M2_AREA_LABORATORIOS', 'NUM_AULAS_DE_CLASE', 'NUM_ASIENTOS_POR_AULA', 'NUM_AULAS_COMPUTO', 'NUM_AUDITORIOS',
        'NUM_LABORATORIOS', 'NUM_AULAS_ESPECIALIZADAS', 'NUM_PUESTOS_DISPONIBLES_AULAS', 'NUM_PUESTOS_DISPONIBLES_LAB',
        'NUM_CONTENIDOS_VIRTUALES', 'NUM_CURSO_VIRTUAL_PARA_ESTUD', 'NUM_CURSO_VIRTUAL_PARA_PROF', 'NUM_COMP_ACCESO_A_INTRANET',
        'NUM_PROG_PARA_DOC_COMPET_TICS',
    ];

    private const PORCENTAJES = ['PORCENTAJE_DOCENCIA', 'PORCENTAJE_INVESTIGACION', 'PORCENTAJE_ADMINISTRATIVA', 'PORCENTAJE_EXTENSION', 'PORCENTAJE_OTRAS_ACTIVIDADES'];

    private const MOVILIDAD = [
        2618 => 'MOV_DOCENTE_HACIA_COLOMBIA', 2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2620 => 'MOV_ESTUD_HACIA_COLOMBIA',
        2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2622 => 'MOV_ADMITIVO_HACIA_COLOMBIA', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR',
    ];

    private const TELEFONOS = [1022 => 'PARTICIPANTE', 1327 => 'ADMITIDO', 1333 => 'GRADUADO', 2642 => 'PROYECTOS_EXTENSION', 2643 => 'SERVICIOS_EXTENSION'];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $definiciones = null;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    // ===================== Mecanismo (FormatValidator) =====================

    /** @param array<string, mixed> $columna @return list<string> códigos de error */
    private function errores(array $columna, mixed $valor): array
    {
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'C'] + $columna]]]];
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['H' => [['C' => $valor]]], $definicion, $resultado);

        return array_map(static fn ($e) => $e->code, $resultado->errors());
    }

    public function test_numero_acepta_solo_numeros_sin_signo_con_un_separador_decimal_inequivoco(): void
    {
        $numero = ['type' => 'numero'];

        foreach (['0', '000', '12', '12.5', '12,5', ' 7 ', "7\u{00A0}", '33.33', '33,333333', '0.125', '0,125', '1234.567', '1234,567', '100.00', '1.5', '08001'] as $valido) {
            self::assertSame([], $this->errores($numero, $valido), "'{$valido}'");
        }

        foreach (['-1', '+1', '1e3', '1.0E-7', '12.', '.5', ',5', '1.2.3', '1,234.50', '50%', '$5', 'abc', '1 000', '1.234', '12,500', '999.999', '1 2'] as $invalido) {
            self::assertSame(['FORMAT_INVALID_TYPE'], $this->errores($numero, $invalido), "'{$invalido}'");
        }

        self::assertSame([], $this->errores($numero, ''), 'Vacío: lo decide CompletenessValidator.');
        self::assertSame([], $this->errores($numero, null));
    }

    public function test_limites_incluidos_y_comparacion_exacta_sin_coma_flotante(): void
    {
        $porcentaje = ['type' => 'numero', 'min_value' => 0, 'max_value' => 100];

        foreach (['0', '0.0', '00', '100', '100.0', '100,00', '99.999999999999999999', '0.000001', '50'] as $dentro) {
            self::assertSame([], $this->errores($porcentaje, $dentro), "'{$dentro}'");
        }

        foreach (['100.000000000000000001', '100,01', '101', '1000', '0100.5'] as $fuera) {
            self::assertSame(['FORMAT_OUT_OF_RANGE'], $this->errores($porcentaje, $fuera), "'{$fuera}'");
        }

        self::assertSame(['FORMAT_INVALID_TYPE'], $this->errores($porcentaje, '-0.5'), 'Signo: un solo error (tipo), sin rango.');

        $dias = ['type' => 'digits', 'min_value' => 1, 'max_value' => 180];
        self::assertSame(['FORMAT_OUT_OF_RANGE'], $this->errores($dias, '0'));
        self::assertSame([], $this->errores($dias, '1'));
        self::assertSame([], $this->errores($dias, '001'), 'Ceros iniciales: el valor sigue siendo 1.');
        self::assertSame([], $this->errores($dias, '180'));
        self::assertSame([], $this->errores($dias, ' 180 '), 'Espacios exteriores ignorados (D-6.4-3).');
        self::assertSame(['FORMAT_OUT_OF_RANGE'], $this->errores($dias, '181'));
        self::assertSame(['FORMAT_INVALID_TYPE'], $this->errores($dias, '1.5'), 'digits conserva su tipo: sin decimales.');

        $minimo = ['type' => 'digits', 'min_value' => 1];
        self::assertSame(['FORMAT_OUT_OF_RANGE'], $this->errores($minimo, '00'));
        self::assertSame([], $this->errores($minimo, '99999999999999999999999'), 'Sin desbordamiento: comparación sobre el texto.');
    }

    public function test_longitud_minima_sin_contar_espacios_e_independiente_del_tipo(): void
    {
        $telefono = ['type' => 'digits', 'min_length' => 7, 'max_length' => 15];

        self::assertSame(['FORMAT_MIN_LENGTH'], $this->errores($telefono, '123456'));
        self::assertSame([], $this->errores($telefono, '1234567'));
        self::assertSame([], $this->errores($telefono, '  1234567 '), 'Espacios exteriores: ni tipo ni longitud.');
        self::assertSame(['FORMAT_MAX_LENGTH'], $this->errores($telefono, '1234567890123456'));
        self::assertSame(['FORMAT_MIN_LENGTH'], $this->errores(['min_length' => 2], 'A'));
        self::assertSame(['FORMAT_MIN_LENGTH'], $this->errores(['min_length' => 2], ' A '), 'Los espacios no cuentan.');
        self::assertSame([], $this->errores(['min_length' => 2], 'DE LA CRUZ'));
        self::assertSame([], $this->errores(['min_length' => 8], ''), 'Opcional vacío: sin error.');
        self::assertSame([], $this->errores(['min_length' => 8], '12345678'));
        self::assertSame(['FORMAT_MIN_LENGTH'], $this->errores(['min_length' => 8], '1234567'), '«mayor a 7».');
    }

    public function test_mensajes_claros_con_la_celda_fisica(): void
    {
        $definicion = ['sheets' => [['name' => 'H', 'columns' => [
            ['name' => 'A', 'type' => 'numero', 'min_value' => 0, 'max_value' => 100],
            ['name' => 'B', 'type' => 'digits', 'min_value' => 1],
            ['name' => 'C', 'min_length' => 7],
        ]]]];
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['H' => [['A' => '100.5', 'B' => '0', 'C' => '12']]], $definicion, $resultado);
        $mensajes = array_map(static fn ($e) => [$e->cell, $e->message], $resultado->errors());

        self::assertSame([
            ['A2', 'El campo A debe estar entre 0 y 100 (límites incluidos).'],
            ['B2', 'El campo B debe ser mayor o igual a 1.'],
            ['C2', 'El campo C debe tener al menos 7 caracteres (sin contar espacios).'],
        ], $mensajes);
    }

    /** Valores reales de Excel (celdas numéricas con formato): llegan como texto formateado. */
    public function test_valores_formateados_de_excel(): void
    {
        $casos = [
            [33.33, 'General', true], [33.33, '0.00', true], [50, '0.00', true], [100, 'General', true], [0.1, 'General', true],
            [1234.5, '#,##0.00', false], [0.5, '0%', false], [1e-7, 'General', false], [0, 'General', true],
        ];
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('H');
        $hoja->setCellValue('A1', 'C');
        foreach ($casos as $i => [$valor, $formato]) {
            $hoja->setCellValue('A' . ($i + 2), $valor);
            $hoja->getStyle('A' . ($i + 2))->getNumberFormat()->setFormatCode($formato);
        }
        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        $definicion = ['sheets' => [['name' => 'H', 'columns' => [['name' => 'C', 'read_as' => 'text', 'type' => 'numero', 'min_value' => 0, 'max_value' => 100]]]]];
        $datos = (new ExcelToDataAdapter())->adapt((new ExcelReader())->read($ruta), $definicion);
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate($datos, $definicion, $resultado);
        $conError = array_map(static fn ($e) => $e->row, $resultado->errors());

        self::assertSame('33.33', $datos['H'][0]['C'], 'El valor original no se modifica.');
        foreach ($casos as $i => [$valor, $formato, $valido]) {
            self::assertSame(!$valido, in_array($i + 2, $conError, true), "{$valor} ({$formato}) -> '{$datos['H'][$i]['C']}'");
        }
    }

    // ===================== Catálogo =====================

    /** @return array<int, array<string, mixed>> */
    private function definiciones(): array
    {
        if (self::$definiciones === null) {
            if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
                self::markTestSkipped('No hay Excel oficiales en storage/templates.');
            }
            self::$definiciones = [];
            foreach (self::catalogo() as $id => $plantilla) {
                self::$definiciones[$id] = $this->definicionOficial($plantilla);
            }
        }

        return self::$definiciones;
    }

    /** @return array<string, mixed> */
    private function columna(int $plantilla, string $hoja, string $campo): array
    {
        return array_column(array_column($this->definiciones()[$plantilla]['sheets'], null, 'name')[$hoja]['columns'], null, 'name')[$campo];
    }

    /** @return array<string, array<string, mixed>> «plantilla|hoja|columna» => restricciones esperadas */
    private static function esperadas(): array
    {
        $e = [];
        foreach (self::HISTORICO_MAYOR_O_IGUAL_A_0 as $c) {
            $e["2194|RECURSO_HISTORICO|{$c}"] = ['type' => 'numero', 'min_value' => 0];
        }
        $e['2194|RECURSO_HISTORICO|PCTJ_CUBRIM_RED_INALAMBRICA'] = ['type' => 'numero', 'min_value' => 0, 'max_value' => 100];
        foreach (['CUPOS_NUEVOS_PROYECTADOS', 'CUPOS_TOTALES_PROYECTADOS', 'MATRICULA_TOTAL_ESPERADA'] as $c) {
            $e["1329|CUPOS_PROYECT_MATRIC_ESPERADA|{$c}"] = ['type' => 'numero', 'min_value' => 0];
        }
        foreach (['CRED_ACAD_PROGRAMA_RC', 'CREDIT_ACADEM_ACUMU_SEM_ANTE', 'CREDIT_ACAD_A_MATRIC_REGU_SEM'] as $c) {
            $e["900629|CARACTERIZACION_DESDE_2025_2|{$c}"] = ['type' => 'numero', 'min_value' => 0];
        }
        $e['1336|MATERIAS_MATRICULADO|NUM_MATERIAS_INSCRITAS'] = ['type' => 'digits', 'min_value' => 1];
        foreach (self::MOVILIDAD as $id => $hoja) {
            $e["{$id}|{$hoja}|NUM_DIAS_MOVILIDAD"] = ['type' => 'digits', 'min_value' => 1, 'max_value' => 180];
        }
        $e['2633|INGRESOS_UNIVERSIDADES_V2|PERIODO'] = ['type' => 'digits', 'min_value' => 1, 'max_value' => 13];
        $e['2633|GASTOS_UNIVERSIDADES_V2|PERIODO'] = ['type' => 'digits', 'min_value' => 1, 'max_value' => 13];
        foreach (self::PORCENTAJES as $c) {
            $e["2199|DOCENTE_CONTRATO|{$c}"] = ['type' => 'numero', 'min_value' => 0, 'max_value' => 100];
        }
        $e['1330|ESTUDIANTE_PRIMER_CURSO|COD_PRUEBA_SABER_11'] = ['min_length' => 8];
        $e['900628|PRIMER_CURSO_MASIVO|COD_PRUEBA_SABER_11'] = ['min_length' => 8];
        foreach (['PRIMER_NOMBRE', 'SEGUNDO_NOMBRE', 'PRIMER_APELLIDO', 'SEGUNDO_APELLIDO'] as $c) {
            $e["1022|PARTICIPANTE|{$c}"] = ['min_length' => 2];
        }
        foreach (self::TELEFONOS as $id => $hoja) {
            $e["{$id}|{$hoja}|TELEFONO_CONTACTO"] = ['min_length' => 7];
        }

        return $e;
    }

    public function test_catalogo_de_71_columnas_con_fuente_y_limites_enteros(): void
    {
        $rangos = ObligatoriedadDocumental::formatos()['rangos'];
        $total = 0;

        foreach ($rangos as $hoja => $columnas) {
            foreach ($columnas as $campo => $regla) {
                $total++;
                self::assertMatchesRegularExpression('/^\S.*, p\. \d+$/u', $regla['fuente'], "{$hoja}.{$campo}");
                foreach (['min_value', 'max_value', 'min_length'] as $clave) {
                    if (isset($regla[$clave])) {
                        self::assertIsInt($regla[$clave]);
                        self::assertGreaterThanOrEqual(0, $regla[$clave]);
                    }
                }
                self::assertContains($regla['type'] ?? null, [null, 'numero'], "{$hoja}.{$campo}");
            }
        }

        self::assertSame(71, $total);
        self::assertCount(71, self::esperadas());
    }

    /** Las 57 definiciones: exactamente las 71 columnas esperadas reciben restricciones, y cada clave de hoja es única. */
    public function test_las_57_definiciones_tienen_exactamente_las_restricciones_esperadas(): void
    {
        $halladas = [];

        foreach ($this->definiciones() as $id => $definicion) {
            foreach ($definicion['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $c) {
                    $r = array_intersect_key($c, array_flip(['min_value', 'max_value', 'min_length']));
                    if ($r !== []) {
                        if (isset($r['min_value']) || isset($r['max_value'])) {
                            $r['type'] = $c['type'] ?? null;
                        }
                        ksort($r);
                        $halladas["{$id}|{$hoja['name']}|{$c['name']}"] = $r;
                    }
                }
            }
        }

        $esperadas = array_map(static function (array $r): array {
            ksort($r);

            return $r;
        }, self::esperadas());
        ksort($esperadas);
        ksort($halladas);

        self::assertSame($esperadas, $halladas);
        self::assertArrayNotHasKey('min_length', $this->columna(900627, 'GRADUADO_MASIVO', 'TELEFONO_CONTACTO'), '900627: su sección (3.18) no documenta el teléfono; no se usa la similitud con 3.11.');
    }

    // ===================== Plantillas reales (mismo motor que la prevalidación) =====================

    /** @return array{0: list<string>, 1: list<string>, 2: list<\Servicio\Prevalidacion\ValidationError>} */
    private function validar(int $plantilla, string $hoja, array $valores): array
    {
        $definicion = $this->definiciones()[$plantilla];
        $libro = $this->libroValido($definicion);
        $libro[$hoja]['f'][0] = $valores + $libro[$hoja]['f'][0];
        $ruta = $this->escribir($libro);
        $crudo = (new ExcelReader())->read($ruta);
        self::assertSame([], (new DuplicateHeaderDetector())->detectar($crudo));

        $controlador = new PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke(
            $controlador,
            ['periodo_anio' => 2026, 'periodo_semestre' => 1],
            MapaColumnas::desdeHojasCrudas($crudo),
            EstructuraOficialDefinicion::identidad($crudo)
        );
        $resultado = $this->validarConMaestroDePrueba($motor, (new ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion);

        return [$this->claves($resultado->errors()), $this->claves($resultado->warnings()), $resultado->errors()];
    }

    private function errorEn(int $plantilla, string $hoja, string $campo, string $valor, array $extra = []): array
    {
        return array_values(array_filter($this->validar($plantilla, $hoja, [$campo => $valor] + $extra)[0], static fn ($e) => str_ends_with($e, "|{$campo}")));
    }

    public function test_libros_validos_de_las_57_sin_errores(): void
    {
        foreach ($this->definiciones() as $id => $definicion) {
            self::assertSame([], $this->clavesDe($this->libroValido($definicion), $definicion), "{$id}: libro válido");
        }
    }

    public function test_recursos_historicos_y_cupos_mayor_o_igual_a_0(): void
    {
        $h = 'RECURSO_HISTORICO';
        foreach (self::HISTORICO_MAYOR_O_IGUAL_A_0 as $c) {
            self::assertSame(["FORMAT_INVALID_TYPE|{$h}|2|{$c}"], $this->errorEn(2194, $h, $c, '-1'), $c);
        }
        self::assertSame([], $this->errorEn(2194, $h, 'M2_AREA_UTIL', '0'));
        self::assertSame([], $this->errorEn(2194, $h, 'M2_AREA_UTIL', '1500,75'));
        self::assertSame([], $this->errorEn(2194, $h, 'ANCHO_BANDA_INTERNET', '100.5'));
        self::assertSame(["FORMAT_INVALID_TYPE|{$h}|2|NUM_BIBLIOTECAS"], $this->errorEn(2194, $h, 'NUM_BIBLIOTECAS', '1.500'), 'Ambiguo: no se interpreta.');
        self::assertSame([], $this->errorEn(2194, $h, 'PCTJ_CUBRIM_RED_INALAMBRICA', '100'));
        self::assertSame(["FORMAT_OUT_OF_RANGE|{$h}|2|PCTJ_CUBRIM_RED_INALAMBRICA"], $this->errorEn(2194, $h, 'PCTJ_CUBRIM_RED_INALAMBRICA', '100.01'));

        foreach (['CUPOS_NUEVOS_PROYECTADOS', 'CUPOS_TOTALES_PROYECTADOS', 'MATRICULA_TOTAL_ESPERADA'] as $c) {
            self::assertSame(["FORMAT_INVALID_TYPE|CUPOS_PROYECT_MATRIC_ESPERADA|2|{$c}"], $this->errorEn(1329, 'CUPOS_PROYECT_MATRIC_ESPERADA', $c, '-3'), $c);
            self::assertSame([], $this->errorEn(1329, 'CUPOS_PROYECT_MATRIC_ESPERADA', $c, '0'), $c);
        }
        foreach (['CRED_ACAD_PROGRAMA_RC', 'CREDIT_ACADEM_ACUMU_SEM_ANTE', 'CREDIT_ACAD_A_MATRIC_REGU_SEM'] as $c) {
            self::assertSame(["FORMAT_INVALID_TYPE|CARACTERIZACION_DESDE_2025_2|2|{$c}"], $this->errorEn(900629, 'CARACTERIZACION_DESDE_2025_2', $c, '-1'), $c);
        }
        self::assertSame([], $this->errorEn(900629, 'CARACTERIZACION_DESDE_2025_2', 'CREDIT_ACAD_A_MATRIC_REGU_SEM', '17.5'), 'Promedio: admite decimales.');
    }

    public function test_dias_de_movilidad_periodo_y_materias(): void
    {
        foreach (self::MOVILIDAD as $id => $hoja) {
            self::assertSame(["FORMAT_OUT_OF_RANGE|{$hoja}|2|NUM_DIAS_MOVILIDAD"], $this->errorEn($id, $hoja, 'NUM_DIAS_MOVILIDAD', '0'), "{$id}");
            self::assertSame(["FORMAT_OUT_OF_RANGE|{$hoja}|2|NUM_DIAS_MOVILIDAD"], $this->errorEn($id, $hoja, 'NUM_DIAS_MOVILIDAD', '181'), "{$id}");
            self::assertSame([], $this->errorEn($id, $hoja, 'NUM_DIAS_MOVILIDAD', '180'), "{$id}");
            self::assertSame([], $this->errorEn($id, $hoja, 'NUM_DIAS_MOVILIDAD', '1'), "{$id}");
        }
        foreach (['INGRESOS_UNIVERSIDADES_V2', 'GASTOS_UNIVERSIDADES_V2'] as $hoja) {
            self::assertSame(["FORMAT_OUT_OF_RANGE|{$hoja}|2|PERIODO"], $this->errorEn(2633, $hoja, 'PERIODO', '14'));
            self::assertSame([], $this->errorEn(2633, $hoja, 'PERIODO', '13'));
        }
        self::assertSame(['FORMAT_OUT_OF_RANGE|MATERIAS_MATRICULADO|2|NUM_MATERIAS_INSCRITAS'], $this->errorEn(1336, 'MATERIAS_MATRICULADO', 'NUM_MATERIAS_INSCRITAS', '0'));
    }

    /** D-6.6-5: 0 a 100 incluidos; punto o coma; sin escala (5,2); sin relación con el Decreto 1279. */
    public function test_cinco_porcentajes_de_2199(): void
    {
        $h = 'DOCENTE_CONTRATO';
        foreach (self::PORCENTAJES as $c) {
            foreach (['0', '100', '100,00', '33.33', '33,3333', '12.5'] as $valido) {
                self::assertSame([], $this->errorEn(2199, $h, $c, $valido), "{$c} '{$valido}'");
            }
            self::assertSame(["FORMAT_OUT_OF_RANGE|{$h}|2|{$c}"], $this->errorEn(2199, $h, $c, '100.5'), $c);
            foreach (['-1', '50%', '1e2', '1.234', '33,333', '1,234.5'] as $invalido) {
                self::assertSame(["FORMAT_INVALID_TYPE|{$h}|2|{$c}"], $this->errorEn(2199, $h, $c, $invalido), "{$c} '{$invalido}'");
            }
            self::assertArrayNotHasKey('required_when', $this->columna(2199, $h, $c));
        }
    }

    public function test_longitudes_minimas_reales(): void
    {
        self::assertSame(['FORMAT_MIN_LENGTH|PARTICIPANTE|2|PRIMER_NOMBRE'], $this->errorEn(1022, 'PARTICIPANTE', 'PRIMER_NOMBRE', 'A'));
        self::assertSame([], $this->errorEn(1022, 'PARTICIPANTE', 'SEGUNDO_NOMBRE', ''), 'Opcional vacío.');
        self::assertSame(['FORMAT_MIN_LENGTH|PARTICIPANTE|2|SEGUNDO_APELLIDO'], $this->errorEn(1022, 'PARTICIPANTE', 'SEGUNDO_APELLIDO', 'Z'));
        foreach (self::TELEFONOS as $id => $hoja) {
            self::assertSame(["FORMAT_MIN_LENGTH|{$hoja}|2|TELEFONO_CONTACTO"], $this->errorEn($id, $hoja, 'TELEFONO_CONTACTO', '123456'), "{$id}");
            self::assertSame([], $this->errorEn($id, $hoja, 'TELEFONO_CONTACTO', '3001234'), "{$id}");
        }
        self::assertSame([], $this->errorEn(900627, 'GRADUADO_MASIVO', 'TELEFONO_CONTACTO', '123'), '900627 excluida.');
        foreach ([1330 => 'ESTUDIANTE_PRIMER_CURSO', 900628 => 'PRIMER_CURSO_MASIVO'] as $id => $hoja) {
            self::assertSame(["FORMAT_MIN_LENGTH|{$hoja}|2|COD_PRUEBA_SABER_11"], $this->errorEn($id, $hoja, 'COD_PRUEBA_SABER_11', '1234567'), "{$id}");
            self::assertSame([], $this->errorEn($id, $hoja, 'COD_PRUEBA_SABER_11', 'AC20211234'), "{$id}");
        }
    }

    /** D-6.6-6: códigos y TRIMESTRE con digits; AUMENTO/DISMINUCION enteros ≥ 0; valores restantes sin cambios. */
    public function test_columnas_financieras(): void
    {
        self::assertSame([], $this->errorEn(2631, 'SITUACION_FINANCIERA_Y_ERI', 'ID_RENGLON', '001'), 'Ceros iniciales.');
        self::assertSame(['FORMAT_INVALID_TYPE|SITUACION_FINANCIERA_Y_ERI|2|ID_RENGLON'], $this->errorEn(2631, 'SITUACION_FINANCIERA_Y_ERI', 'ID_RENGLON', 'X'));
        self::assertSame(['FORMAT_INVALID_TYPE|PLAN_UNICO_DE_CUENTAS_2018|2|TRIMESTRE'], $this->errorEn(900699, 'PLAN_UNICO_DE_CUENTAS_2018', 'TRIMESTRE', 'I'));
        self::assertSame([], $this->errorEn(900631, 'FLUJO_EFECTIVO', 'ID_ITEM_FLUJO_EFECTIVO', '0012'));
        foreach (['AUMENTO', 'DISMINUCION'] as $c) {
            self::assertSame([], $this->errorEn(900630, 'CAMBIO_PATRIMONIO_IES_PUBLICAS', $c, '0'));
            self::assertSame(["FORMAT_INVALID_TYPE|CAMBIO_PATRIMONIO_IES_PUBLICAS|2|{$c}"], $this->errorEn(900630, 'CAMBIO_PATRIMONIO_IES_PUBLICAS', $c, '-1'));
            self::assertSame(["FORMAT_INVALID_TYPE|CAMBIO_PATRIMONIO_IES_PUBLICAS|2|{$c}"], $this->errorEn(900630, 'CAMBIO_PATRIMONIO_IES_PUBLICAS', $c, '1.5'), '«en pesos sin decimales».');
        }
        foreach ([[2631, 'SITUACION_FINANCIERA_Y_ERI', 'VALOR'], [900630, 'CAMBIO_PATRIMONIO_IES_PUBLICAS', 'SALDO_AÑO_ANTERIOR'], [900631, 'FLUJO_EFECTIVO', 'VALOR_PERIODO_ACTUAL'], [900699, 'PLAN_UNICO_DE_CUENTAS_2018', 'SALDO_CORRIENTE']] as [$id, $hoja, $c]) {
            self::assertSame([], $this->errorEn($id, $hoja, $c, '-500'), "{$id} {$c}: signo no documentado");
            self::assertArrayNotHasKey('type', $this->columna($id, $hoja, $c));
        }
        self::assertSame('anio', $this->columna(2631, 'SITUACION_FINANCIERA_Y_ERI', 'AÑO')['periodo_ref'], 'AÑO: lo valida R01.');
        self::assertArrayNotHasKey('type', $this->columna(2631, 'SITUACION_FINANCIERA_Y_ERI', 'AÑO'));
    }

    // ===================== Obligatoriedad (lote 1) =====================

    public function test_docentes_con_y_sin_titulo_y_niveles_invalidos(): void
    {
        $h = 'DOCENTE_UNIVERSIDAD_PUBLICA';
        $vacias = ['TITULO_RECIBIDO' => '', 'FECHA_GRADO' => '', 'ID_PAIS_INSTITUCION_ESTUDIO' => '', 'TITULO_CONVALIDADO' => '', 'ID_IES_ESTUDIO' => '1'];
        $condicionales = static fn (array $e) => array_values(array_filter($e, static fn ($x) => str_starts_with($x, 'COMPLETENESS')));

        self::assertSame([
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|FECHA_GRADO",
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|ID_PAIS_INSTITUCION_ESTUDIO",
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|TITULO_RECIBIDO",
        ], $condicionales($this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '3'] + $vacias)[0]), 'Con título.');
        self::assertSame([], $condicionales($this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '10'] + $vacias)[0]), 'Sin título (nivel 10).');
        self::assertCount(3, $condicionales($this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '11'] + $vacias)[0]), 'Nivel 11 (especialización médico quirúrgica): con título.');
        self::assertSame(["COMPLETENESS_REQUIRED_EMPTY|{$h}|2|ID_NIVEL_MAX_ESTUDIO"], $condicionales($this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => ''] + $vacias)[0]), 'Nivel vacío: solo su propia obligatoriedad.');
        self::assertSame(["FORMAT_INVALID_VALUE|{$h}|2|ID_NIVEL_MAX_ESTUDIO"], $this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '12'] + $vacias)[0], 'Nivel inválido: solo su dominio.');
        self::assertSame([], $this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '3', 'TITULO_RECIBIDO' => 'MAGISTER', 'FECHA_GRADO' => '01/01/2010', 'ID_PAIS_INSTITUCION_ESTUDIO' => '170', 'TITULO_CONVALIDADO' => ''] + $vacias)[0], 'Con título, país nacional: sin convalidación.');
        self::assertSame(["COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|TITULO_CONVALIDADO"], $this->validar(2199, $h, ['ID_NIVEL_MAX_ESTUDIO' => '3', 'TITULO_RECIBIDO' => 'PHD', 'FECHA_GRADO' => '01/01/2010', 'ID_PAIS_INSTITUCION_ESTUDIO' => '840', 'TITULO_CONVALIDADO' => ''] + $vacias)[0], 'Con título, país extranjero.');
    }

    public function test_convenio_con_institucion_multilateral_s_n_e_invalida(): void
    {
        $h = 'CONVENIOS_INTERNAC_INSTUCIONES';
        self::assertSame([], $this->validar(2617, $h, ['INSTITUCION_MULTILATERAL' => 'S', 'ID_PAIS_INSTITUCION_ASOCIADA' => ''])[0]);
        self::assertSame(["COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|ID_PAIS_INSTITUCION_ASOCIADA"], $this->validar(2617, $h, ['INSTITUCION_MULTILATERAL' => 'N', 'ID_PAIS_INSTITUCION_ASOCIADA' => ''])[0]);
        self::assertSame([], $this->validar(2617, $h, ['INSTITUCION_MULTILATERAL' => 'N', 'ID_PAIS_INSTITUCION_ASOCIADA' => '840'])[0]);
        self::assertSame(["FORMAT_INVALID_VALUE|{$h}|2|INSTITUCION_MULTILATERAL"], $this->validar(2617, $h, ['INSTITUCION_MULTILATERAL' => 'X', 'ID_PAIS_INSTITUCION_ASOCIADA' => ''])[0], 'Disparador inválido: no activa la condición.');
        self::assertSame(["COMPLETENESS_REQUIRED_EMPTY|{$h}|2|INSTITUCION_MULTILATERAL"], $this->validar(2617, $h, ['INSTITUCION_MULTILATERAL' => '', 'ID_PAIS_INSTITUCION_ASOCIADA' => ''])[0]);
    }

    public function test_2622_regla_06_y_2636_fuente_vacia_valida_e_invalida(): void
    {
        // INC-007 D1 sustituye la decisión provisional Q-07 del Sprint 6.6 para 2622.
        self::assertSame([], $this->validar(2622, 'MOV_ADMITIVO_HACIA_COLOMBIA', ['VALOR_FINANCIACION_NACIONAL' => '', 'ID_FUENTE_NACIONAL_INVESTIG' => ''])[0], '2622: sin fuente ni importe, válido.');
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|MOV_ADMITIVO_HACIA_COLOMBIA|2|VALOR_FINANCIACION_NACIONAL'], $this->validar(2622, 'MOV_ADMITIVO_HACIA_COLOMBIA', ['VALOR_FINANCIACION_NACIONAL' => '', 'ID_FUENTE_NACIONAL_INVESTIG' => '2'])[0], '2622: fuente válida exige el importe.');

        $h = 'ACTIVIDAD_BIENESTAR';
        $sinFuente = ['ID_FUENTE_INTERNACIONAL' => '', 'ID_PAIS_FINANCIADOR' => '', 'NOMBRE_ENTIDAD_FTE_INTERNAC' => '', 'VLR_FINANCIACION_INTERNACIONAL' => ''];
        self::assertSame([], $this->validar(2636, $h, $sinFuente)[0], 'Fuente vacía: sin error.');
        self::assertSame([
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|ID_PAIS_FINANCIADOR",
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|NOMBRE_ENTIDAD_FTE_INTERNAC",
            "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$h}|2|VLR_FINANCIACION_INTERNACIONAL",
        ], $this->validar(2636, $h, ['ID_FUENTE_INTERNACIONAL' => '2'] + $sinFuente)[0], 'Fuente válida: dependientes exigidos.');
        self::assertSame(["FORMAT_INVALID_VALUE|{$h}|2|ID_FUENTE_INTERNACIONAL"], $this->validar(2636, $h, ['ID_FUENTE_INTERNACIONAL' => '9'] + $sinFuente)[0], 'Fuente inválida: solo su dominio.');
    }

    /** Errores y advertencias simultáneos; coordenada física del error nuevo. */
    public function test_errores_y_advertencias_simultaneos_con_celda_fisica(): void
    {
        [$errores, $advertencias, $objetos] = $this->validar(1022, 'PARTICIPANTE', ['TELEFONO_CONTACTO' => '123', 'EMAIL_PERSONAL' => '', 'FECHA_NACIMIENTO' => '']);

        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|PARTICIPANTE|2|FECHA_NACIMIENTO', 'FORMAT_MIN_LENGTH|PARTICIPANTE|2|TELEFONO_CONTACTO'], $errores);
        self::assertNotSame([], array_filter($advertencias, static fn ($a) => str_starts_with($a, 'ADV_ROL_DEL_PARTICIPANTE|PARTICIPANTE|')), 'La advertencia del 6.5 se conserva.');

        $encabezados = array_column(array_column($this->definiciones()[1022]['sheets'], null, 'name')['PARTICIPANTE']['columns'], 'name');
        $letra = chr(65 + array_search('TELEFONO_CONTACTO', $encabezados, true));
        $minimo = array_values(array_filter($objetos, static fn ($e) => $e->code === 'FORMAT_MIN_LENGTH'))[0];
        self::assertSame($letra . '2', $minimo->cell);
    }
}
