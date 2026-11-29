<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\Excel\PlantillaMetadataReader;
use Servicio\Prevalidacion\ObligatoriedadDocumental;
use Controlador\PrevalidacionController;

/**
 * Sprint 6.2 (6B-2) — obligatoriedad derivada de las notas documentales sobre
 * los Excel oficiales locales de las 57 plantillas activas.
 */
class ObligatoriedadDocumentalTest extends TestCase
{
    use LibroOficialTrait;

    /** Las 5 columnas de clase C (decisión pendiente): deben seguir obligatorias. */
    private const CLASE_C = [
        [2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'FECHA_GRADO'],
        [2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'TITULO_RECIBIDO'],
        [2617, 'CONVENIOS_INTERNAC_INSTUCIONES', 'ID_PAIS_INSTITUCION_ASOCIADA'],
        [2622, 'MOV_ADMITIVO_HACIA_COLOMBIA', 'VALOR_FINANCIACION_NACIONAL'],
        [2636, 'ACTIVIDAD_BIENESTAR', 'ID_FUENTE_INTERNACIONAL'],
    ];

    /** Notas atípicas: la condición no sigue a «Obligatorio» (consta en el manual). */
    private const ATIPICAS_B = [
        [1022, 'PARTICIPANTE', 'FECHA_NACIMIENTO'],
        [1327, 'ADMITIDO', 'ID_MUNICIPIO'],
        [1333, 'GRADUADO', 'ID_MUNICIPIO'],
        [1337, 'MATRICULADO', 'ID_MUNICIPIO'],
        [2196, 'AUTORIDAD', 'FECHA_INGRESO'],
        [2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'ID_PAIS_INSTITUCION_ESTUDIO'],
        [2620, 'MOV_ESTUD_HACIA_COLOMBIA', 'ID_PAIS_EXTRANJERO'],
    ];

    /** @var array<int, array<string, mixed>>|null definición efectiva por plantilla */
    private static ?array $definiciones = null;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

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
        $definicion = $this->definiciones()[$plantilla] ?? self::fail("Plantilla {$plantilla} ausente del catálogo de pruebas.");
        $columnas = array_column(array_column($definicion['sheets'], null, 'name')[$hoja]['columns'] ?? [], null, 'name');

        return $columnas[$campo] ?? self::fail("{$plantilla} {$hoja}.{$campo} no existe.");
    }

    public function test_catalogo_cerrado_de_81_columnas_con_su_clase_y_fuente(): void
    {
        $clases = [];
        $desde = [];

        foreach (ObligatoriedadDocumental::todas() as $hoja => $columnas) {
            foreach ($columnas as $campo => $regla) {
                $clases[] = $regla['clase'];
                self::assertMatchesRegularExpression('/^\S.*, p\. \d+$/u', $regla['fuente'], "{$hoja}.{$campo} sin referencia documental");

                if (isset($regla['required_from'])) {
                    $desde["{$hoja}.{$campo}"] = $regla['required_from'];
                }
            }
        }

        $porClase = array_count_values($clases);
        ksort($porClase);

        self::assertCount(81, $clases);
        self::assertSame(['A' => 46, 'B' => 35], $porClase);
        self::assertSame([
            'ADMITIDO.ID_BENEFICIARIO_LEY_VETERANOS' => ['anio' => 2023, 'semestre' => 1],
            'ADMITIDO.ID_ESTRATO' => ['anio' => 2022, 'semestre' => 1],
            'MATRICULADO.ID_ESTRATO' => ['anio' => 2021, 'semestre' => 2],
        ], $desde);
    }

    /**
     * Cada entrada corresponde a UNA sola columna de las 57 plantillas activas
     * (la clave hoja+encabezado no colisiona) y su nota oficial la declara
     * obligatoria; `required_from` coincide con el periodo escrito en la nota.
     */
    public function test_cada_entrada_ancla_en_una_unica_nota_oficial(): void
    {
        $this->definiciones();
        $lector = new PlantillaMetadataReader();
        $apariciones = [];

        foreach (self::catalogo() as $id => $plantilla) {
            foreach (array_keys((new ExcelReader())->read(base_path($plantilla['archivo']))) as $hoja) {
                if (ObligatoriedadDocumental::todas()[$hoja] ?? null) {
                    foreach ($lector->leerObligatoriedadDeEncabezados(base_path($plantilla['archivo']), (string) $hoja) as $campo => $meta) {
                        if (ObligatoriedadDocumental::para((string) $hoja, $campo) !== null) {
                            $apariciones["{$hoja}.{$campo}"][] = ['id' => $id, 'meta' => $meta];
                        }
                    }
                }
            }
        }

        foreach (ObligatoriedadDocumental::todas() as $hoja => $columnas) {
            foreach ($columnas as $campo => $regla) {
                $hallado = $apariciones["{$hoja}.{$campo}"] ?? [];
                self::assertCount(1, $hallado, "{$hoja}.{$campo} debe existir en una sola plantilla activa");
                self::assertTrue($hallado[0]['meta']['required'], "{$hoja}.{$campo}: la nota oficial debe decir «Obligatorio»");

                if (isset($regla['required_from'])) {
                    self::assertStringContainsString(
                        "a partir del periodo {$regla['required_from']['anio']}-{$regla['required_from']['semestre']}",
                        (string) $hallado[0]['meta']['comentario']
                    );
                }
            }
        }
    }

    /** Cobertura de las 57: exactamente las 81 columnas son condicionales y ninguna queda obligatoria. */
    public function test_cobertura_de_las_57_plantillas(): void
    {
        $condicionales = 0;

        foreach ($this->definiciones() as $id => $definicion) {
            foreach ($definicion['sheets'] as $hoja) {
                foreach ($hoja['columns'] as $columna) {
                    if (isset($columna['condicional_documental'])) {
                        $condicionales++;
                        self::assertFalse($columna['required'], "{$id} {$hoja['name']}.{$columna['name']}");
                        if (isset($columna['required_from'])) {
                            self::assertSame('A', $columna['condicional_documental'], 'required_from solo en clase A');
                        }
                    }
                }
            }
        }

        self::assertCount(57, $this->definiciones());
        self::assertSame(81, $condicionales);
    }

    public function test_las_5_columnas_de_clase_c_conservan_su_obligatoriedad(): void
    {
        foreach (self::CLASE_C as [$plantilla, $hoja, $campo]) {
            $columna = $this->columna($plantilla, $hoja, $campo);
            self::assertNull(ObligatoriedadDocumental::para($hoja, $campo));
            self::assertArrayNotHasKey('condicional_documental', $columna);
            self::assertTrue($columna['required'] || isset($columna['required_when']), "{$plantilla} {$hoja}.{$campo}");
        }
    }

    public function test_las_9_notas_atipicas_siguen_la_clasificacion_documental(): void
    {
        foreach (self::ATIPICAS_B as [$plantilla, $hoja, $campo]) {
            $columna = $this->columna($plantilla, $hoja, $campo);
            self::assertFalse($columna['required'], "{$plantilla} {$hoja}.{$campo}");
            self::assertSame('B', $columna['condicional_documental']);
        }

        // Las otras 2 atípicas son de clase C: sin cambios.
        self::assertTrue($this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'FECHA_GRADO')['required']);
        self::assertTrue($this->columna(2622, 'MOV_ADMITIVO_HACIA_COLOMBIA', 'VALOR_FINANCIACION_NACIONAL')['required']);
    }

    public function test_required_from_en_las_3_columnas_por_periodo(): void
    {
        self::assertSame(['anio' => 2022, 'semestre' => 1], $this->columna(1327, 'ADMITIDO', 'ID_ESTRATO')['required_from']);
        self::assertSame(['anio' => 2023, 'semestre' => 1], $this->columna(1327, 'ADMITIDO', 'ID_BENEFICIARIO_LEY_VETERANOS')['required_from']);
        self::assertSame(['anio' => 2021, 'semestre' => 2], $this->columna(1337, 'MATRICULADO', 'ID_ESTRATO')['required_from']);
    }

    public function test_aplicar_no_altera_columnas_fuera_del_catalogo_ni_notas_no_obligatorias(): void
    {
        $ajena = ['name' => 'NUM_DOCUMENTO', 'required' => true, 'read_as' => 'text'];
        self::assertSame($ajena, ObligatoriedadDocumental::aplicar($ajena, 'ADMITIDO'));

        $yaOpcional = ['name' => 'ID_ESTRATO', 'required' => false, 'read_as' => 'text'];
        self::assertSame($yaOpcional, ObligatoriedadDocumental::aplicar($yaOpcional, 'ADMITIDO'));

        self::assertNull(ObligatoriedadDocumental::para('OTRA_HOJA', 'ID_ESTRATO'));
    }

    /**
     * Motor completo (mismo recorrido que la prevalidación real, periodo 2026-1)
     * sobre 2199 y 1327: condicionales vacías sin error; absolutas vacías con
     * error; longitud conservada; advertencias del Sprint 6.1 independientes.
     */
    public function test_independencia_en_las_plantillas_2199_y_1327(): void
    {
        foreach ([2199 => 'DOCENTE_UNIVERSIDAD_PUBLICA', 1327 => 'ADMITIDO'] as $id => $hoja) {
            $definicion = $this->definiciones()[$id];
            $columnas = array_column(array_column($definicion['sheets'], null, 'name')[$hoja]['columns'], null, 'name');
            // Las de `required_from` sí se exigen en una carga 2026-1 (ver la prueba siguiente).
            $condicionales = array_keys(array_filter($columnas, static fn ($c) => isset($c['condicional_documental']) && !isset($c['required_from'])));
            $absoluta = array_key_first(array_filter($columnas, static fn ($c) => $c['required'] === true && !isset($c['required_when'])));
            $conLongitud = array_values(array_filter($condicionales, static fn ($c) => isset($columnas[$c]['max_length'])))[0];

            $libro = $this->libroValido($definicion);
            foreach ($condicionales as $campo) {
                $libro[$hoja]['f'][0][$campo] = '';
            }
            [$errores, $advertencias] = $this->validar($libro, $definicion);
            self::assertSame([], array_values(array_filter($errores, static fn ($e) => str_starts_with($e, 'COMPLETENESS'))), "{$id}: condicionales vacías");
            $totalAdvertencias = count($advertencias);
            self::assertGreaterThan(0, $totalAdvertencias, "{$id}: advertencia piloto del 6.1");

            $libro[$hoja]['f'][0][$absoluta] = '';
            $libro[$hoja]['f'][0][$conLongitud] = str_repeat('9', $columnas[$conLongitud]['max_length'] + 1);
            [$errores, $advertencias] = $this->validar($libro, $definicion);
            self::assertContains("COMPLETENESS_REQUIRED_EMPTY|{$hoja}|2|{$absoluta}", $errores);
            self::assertContains("FORMAT_MAX_LENGTH|{$hoja}|2|{$conLongitud}", $errores);
            self::assertCount($totalAdvertencias, $advertencias, "{$id}: las advertencias no dependen de los errores");
        }
    }

    /** 1327 ID_ESTRATO: en una carga 2026-1 sigue siendo obligatorio (ya pasó 2022-1). */
    public function test_required_from_en_la_carga_real_de_admitidos(): void
    {
        $definicion = $this->definiciones()[1327];
        $libro = $this->libroValido($definicion);
        $libro['ADMITIDO']['f'][0]['ID_ESTRATO'] = '';

        [$errores] = $this->validar($libro, $definicion);

        self::assertContains('COMPLETENESS_REQUIRED_EMPTY|ADMITIDO|2|ID_ESTRATO', $errores);
    }

    /** @return array{0: list<string>, 1: list<string>} claves de errores y de advertencias */
    private function validar(array $libro, array $definicion): array
    {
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
        $resultado = $motor->validate((new ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion);

        return [$this->claves($resultado->errors()), $this->claves($resultado->warnings())];
    }
}
