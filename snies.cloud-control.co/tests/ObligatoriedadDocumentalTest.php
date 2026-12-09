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

    /**
     * Sprint 6.6 (D-6.6-1): la condición atribuida venía de la columna contigua
     * del manual aplanado; la nota propia dice «Obligatorio» sin condición.
     */
    private const RECUPERADAS = [
        [1022, 'PARTICIPANTE', 'FECHA_NACIMIENTO'],
        [1327, 'ADMITIDO', 'ID_MUNICIPIO'],
        [1333, 'GRADUADO', 'ID_MUNICIPIO'],
        [1337, 'MATRICULADO', 'ID_MUNICIPIO'],
        [2196, 'AUTORIDAD', 'FECHA_INGRESO'],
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

        // Sprint 6.3 (D-6.3-1): 3 columnas A reclasificadas provisionalmente como C.
        // Sprint 6.5 (D-6.5-1): 2 columnas B de Participante añadidas.
        // Sprint 6.6: -6 B recuperadas (D-6.6-1); ID_PAIS_INSTITUCION_ESTUDIO B -> A y
        // +2 A (D-6.6-2); +1 A en 2617 y +1 B en 2636 (D-6.6-3).
        // INC-003-B: +1 A (2199 ID_METODOLOGIA_PROGRAMA, docente con título).
        self::assertCount(82, $clases);
        self::assertSame(['A' => 48, 'B' => 31, 'C' => 3], $porClase);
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

    /** Cobertura de las 57: exactamente las 82 columnas son condicionales y ninguna queda obligatoria (81 + INC-003-B). */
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
        // INC-003-B: +1 (2199 ID_METODOLOGIA_PROGRAMA, docente con título).
        self::assertSame(82, $condicionales);
    }

    /** Sprint 6.6 (Q-07, D-6.6-2/3): las 5 columnas C originales, resueltas una por una. */
    public function test_las_5_columnas_c_originales_resueltas(): void
    {
        $titulo = ['column' => 'ID_NIVEL_MAX_ESTUDIO', 'in' => ['1', '2', '3', '4', '5', '6', '7', '8', '9', '11']];

        foreach (['FECHA_GRADO', 'TITULO_RECIBIDO', 'ID_PAIS_INSTITUCION_ESTUDIO'] as $campo) {
            $columna = $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', $campo);
            self::assertFalse($columna['required'], $campo);
            self::assertSame('A', $columna['condicional_documental'], $campo);
            self::assertSame($titulo, $columna['required_when'], $campo);
        }

        $asociada = $this->columna(2617, 'CONVENIOS_INTERNAC_INSTUCIONES', 'ID_PAIS_INSTITUCION_ASOCIADA');
        self::assertSame(['column' => 'INSTITUCION_MULTILATERAL', 'in' => ['N']], $asociada['required_when']);
        self::assertSame(['S', 'N'], $this->columna(2617, 'CONVENIOS_INTERNAC_INSTUCIONES', 'INSTITUCION_MULTILATERAL')['allowed_values']);

        // 2622: el Sprint 6.6 (Q-07) conservó la obligatoriedad absoluta a la espera de la consulta;
        // INC-007 D1 la sustituye por decisión expresa del propietario (Regla 06 de
        // ReglasNegocioDefinicion, no ObligatoriedadDocumental): importe obligatorio solo con fuente válida.
        $valor = $this->columna(2622, 'MOV_ADMITIVO_HACIA_COLOMBIA', 'VALOR_FINANCIACION_NACIONAL');
        self::assertNull(ObligatoriedadDocumental::para('MOV_ADMITIVO_HACIA_COLOMBIA', 'VALOR_FINANCIACION_NACIONAL'));
        self::assertFalse($valor['required']);
        self::assertSame(['column' => 'ID_FUENTE_NACIONAL_INVESTIG', 'in' => \Servicio\Prevalidacion\ReglasNegocioDefinicion::FUENTES_NACIONALES_INVESTIG], $valor['required_when']);
        self::assertArrayNotHasKey('condicional_documental', $valor);

        // 2636: nota autorreferente; opcional, con dominio y condiciones dependientes conservados.
        $fuente = $this->columna(2636, 'ACTIVIDAD_BIENESTAR', 'ID_FUENTE_INTERNACIONAL');
        self::assertFalse($fuente['required']);
        self::assertSame('B', $fuente['condicional_documental']);
        self::assertArrayNotHasKey('advertencia_documental', $fuente);
        self::assertSame(\Servicio\Prevalidacion\ReglasNegocioDefinicion::FUENTES_VALIDAS, $fuente['allowed_values']);
        self::assertSame('ID_FUENTE_INTERNACIONAL', $this->columna(2636, 'ACTIVIDAD_BIENESTAR', 'ID_PAIS_FINANCIADOR')['required_when']['column']);
    }

    /** Sprint 6.6 (D-6.6-1): obligatoriedad absoluta recuperada; sin metadatos condicionales. */
    public function test_las_6_obligatoriedades_recuperadas(): void
    {
        foreach (self::RECUPERADAS as [$plantilla, $hoja, $campo]) {
            $columna = $this->columna($plantilla, $hoja, $campo);
            self::assertNull(ObligatoriedadDocumental::para($hoja, $campo), "{$hoja}.{$campo}");
            self::assertTrue($columna['required'], "{$plantilla} {$hoja}.{$campo}");
            self::assertArrayNotHasKey('condicional_documental', $columna);
            self::assertArrayNotHasKey('required_when', $columna);
            self::assertArrayNotHasKey('advertencia_documental', $columna);

            $definicion = $this->definiciones()[$plantilla];
            $libro = $this->libroValido($definicion);
            $libro[$hoja]['f'][0][$campo] = '';
            self::assertContains("COMPLETENESS_REQUIRED_EMPTY|{$hoja}|2|{$campo}", $this->validar($libro, $definicion)[0], "{$plantilla} vacía");
            $libro = $this->libroValido($definicion);
            self::assertNotContains("COMPLETENESS_REQUIRED_EMPTY|{$hoja}|2|{$campo}", $this->validar($libro, $definicion)[0], "{$plantilla} diligenciada");
        }

        // Se conservan sus demás validaciones (tipo del Sprint 6.4).
        self::assertSame('date', $this->columna(1022, 'PARTICIPANTE', 'FECHA_NACIMIENTO')['type']);
        self::assertSame('digits', $this->columna(1337, 'MATRICULADO', 'ID_MUNICIPIO')['type']);
        self::assertSame(5, $this->columna(1333, 'GRADUADO', 'ID_MUNICIPIO')['max_length']);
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
            // Sprint 6.4: APLICA_DECRETO_1279 tiene dominio (S/N) y la fila válida usa 'S';
            // con 'N' las columnas del decreto pueden quedar vacías.
            if (isset($libro[$hoja]['f'][0]['APLICA_DECRETO_1279'])) {
                $libro[$hoja]['f'][0]['APLICA_DECRETO_1279'] = 'N';
                // Sprint 6.6 (D-6.6-2): docente sin título (nivel 10): las columnas de título pueden quedar vacías.
                $libro[$hoja]['f'][0]['ID_NIVEL_MAX_ESTUDIO'] = '10';
            }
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

    // ===================== Sprint 6.3: condiciones por fila =====================

    private const HOJA_DOCENTE = 'DOCENTE_UNIVERSIDAD_PUBLICA';

    /** Las 4 nulidades añadidas en el cierre del 6.3 (Q-03; manual 6.8 p. 73 y 74). */
    private const NULIDAD_Q03 = ['PUNTOS_PATENTES' => 74, 'PUNTOS_PREGRADO' => 73, 'PUNTOS_PREMIOS' => 74, 'PUNTOS_TRADUCCIONES' => 74];

    /** @return list<string> columnas de una hoja con la clave dada en la definición efectiva */
    private function conClave(int $plantilla, string $hoja, string $clave): array
    {
        $definicion = $this->definiciones()[$plantilla];
        $columnas = array_column(array_column($definicion['sheets'], null, 'name')[$hoja]['columns'], null, 'name');

        return array_keys(array_filter($columnas, static fn ($c) => isset($c[$clave])));
    }

    /** @return list<string> errores de un libro válido de la plantilla con la fila 2 de `$hoja` ajustada */
    private function erroresCon(int $plantilla, string $hoja, array $valores): array
    {
        $definicion = $this->definiciones()[$plantilla];
        $libro = $this->libroValido($definicion);
        $libro[$hoja]['f'][0] = $valores + $libro[$hoja]['f'][0];

        return $this->validar($libro, $definicion)[0];
    }

    public function test_definiciones_con_las_condiciones_aprobadas(): void
    {
        $condiciones = 0;
        $nulidades = 0;

        foreach (ObligatoriedadDocumental::todas() as $columnas) {
            foreach ($columnas as $regla) {
                $condiciones += isset($regla['cuando']) ? 1 : 0;
                $nulidades += isset($regla['vacia_cuando']) ? 1 : 0;
            }
        }

        // Sprint 6.6: +4 (FECHA_GRADO, TITULO_RECIBIDO, ID_PAIS_INSTITUCION_ESTUDIO, 2617).
        // INC-003-B: +1 (ID_METODOLOGIA_PROGRAMA).
        self::assertSame(45, $condiciones);
        self::assertSame(23, $nulidades);
        self::assertCount(23, array_filter(
            $this->conClave(2199, self::HOJA_DOCENTE, 'required_when'),
            static fn ($c) => str_contains($c, 'PUNTOS')
        ));
        // Las 23 nulidades coinciden exactamente con las 23 obligatoriedades del decreto 1279.
        self::assertSame(
            array_values(array_filter($this->conClave(2199, self::HOJA_DOCENTE, 'required_when'), static fn ($c) => str_contains($c, 'PUNTOS'))),
            $this->conClave(2199, self::HOJA_DOCENTE, 'empty_when')
        );
        foreach (self::NULIDAD_Q03 as $columna => $pagina) {
            self::assertSame('6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. ' . $pagina, ObligatoriedadDocumental::para(self::HOJA_DOCENTE, $columna)['fuente_vacia']);
        }

        // Q-02: condición compuesta; reclasificadas (D-6.3-1): sin condición, opcionales.
        self::assertSame(['todas' => [
            ['column' => 'ID_IES_ESTUDIO', 'vacia' => true],
            ['column' => 'ID_NIVEL_MAX_ESTUDIO', 'in' => ['1', '2', '3', '4', '5', '6', '7', '8', '9', '11']],
        ]], $this->columna(2199, self::HOJA_DOCENTE, 'NOMBRE_INSTITUCION_ESTUDIO')['required_when']);
        self::assertFalse($this->columna(2199, self::HOJA_DOCENTE, 'NOMBRE_INSTITUCION_ESTUDIO')['required']);
        foreach ([2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'] as $id => $hoja) {
            $columna = $this->columna($id, $hoja, 'VALOR_FINANCIACION_NACIONAL');
            self::assertSame('C', $columna['condicional_documental']);
            self::assertFalse($columna['required']);
            self::assertArrayNotHasKey('required_when', $columna);
            self::assertArrayHasKey('max_length', $columna);
        }

        // D-6.5-1 (sustituye a D-6.3-4): Participante pasa a clase B, opcional con advertencia.
        foreach (['DIRECCION_INSTITUCIONAL', 'EMAIL_INSTITUCIONAL'] as $campo) {
            self::assertFalse($this->columna(1022, 'PARTICIPANTE', $campo)['required']);
            self::assertSame('B', $this->columna(1022, 'PARTICIPANTE', $campo)['condicional_documental']);
            self::assertSame(200, $this->columna(1022, 'PARTICIPANTE', $campo)['max_length'], 'Longitud conservada.');
        }
    }

    public function test_decreto_1279_con_s_n_vacio_e_invalido(): void
    {
        $puntos = array_values(array_filter(
            $this->conClave(2199, self::HOJA_DOCENTE, 'required_when'),
            fn ($c) => ($this->columna(2199, self::HOJA_DOCENTE, $c)['required_when']['column'] ?? null) === 'APLICA_DECRETO_1279'
        ));
        self::assertCount(23, $puntos);
        $vacios = array_fill_keys($puntos, '');
        $llenos = array_fill_keys($puntos, '5');
        $nulas = $this->conClave(2199, self::HOJA_DOCENTE, 'empty_when');
        $codigos = static fn (array $errores, string $prefijo) => array_values(array_filter($errores, static fn ($e) => str_starts_with($e, $prefijo)));

        // S: obligatorias (23 errores con campo vacío; ninguno diligenciadas).
        self::assertCount(23, $codigos($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S'] + $vacios), 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY'));
        self::assertSame([], $codigos($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S'] + $llenos), 'COMPLETENESS'));
        self::assertSame([], $codigos($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S'] + $llenos), 'CONSISTENCY'));

        // N: vacías sin error; diligenciadas -> las 23 deben estar vacías.
        self::assertSame([], $this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'N'] + $vacios));
        $conValor = $codigos($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'N'] + $llenos), 'CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY');
        self::assertCount(23, $conValor);
        foreach ($nulas as $columna) {
            self::assertContains("CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY|" . self::HOJA_DOCENTE . "|2|{$columna}", $conValor);
        }

        // Vacío: solo el error propio del disparador (obligatorio); sin derivados.
        self::assertSame(
            ['COMPLETENESS_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|APLICA_DECRETO_1279'],
            $this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => ''] + $vacios)
        );

        // Inválido: ni obligatoriedad ni nulidad derivadas (solo los errores propios del
        // disparador, p. ej. la longitud de "SI").
        $derivados = static fn (array $errores) => array_values(array_filter($errores, static fn ($e) => !str_ends_with($e, '|APLICA_DECRETO_1279')));
        foreach (['s', 'X', ' S', 'SI'] as $invalido) {
            self::assertSame([], $derivados($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => $invalido] + $vacios)), "'{$invalido}'");
            self::assertSame([], $derivados($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => $invalido] + $llenos)), "'{$invalido}'");
        }
        // Sprint 6.4 (D-6.4-7): dominio S/N; "SI" incumple además la longitud (infracciones distintas).
        self::assertSame(
            ['FORMAT_INVALID_VALUE|' . self::HOJA_DOCENTE . '|2|APLICA_DECRETO_1279', 'FORMAT_MAX_LENGTH|' . self::HOJA_DOCENTE . '|2|APLICA_DECRETO_1279'],
            $this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'SI'] + $vacios)
        );

        // Longitud conservada con S.
        self::assertContains(
            'FORMAT_MAX_LENGTH|' . self::HOJA_DOCENTE . '|2|PUNTOS_CATEGORIA',
            $this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S', 'PUNTOS_CATEGORIA' => '1234567'] + $llenos)
        );
    }

    public function test_titulo_convalidado_y_pais_170(): void
    {
        $error = 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|TITULO_CONVALIDADO';
        $con = fn (string $pais, string $titulo = '') => $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_PAIS_INSTITUCION_ESTUDIO' => $pais, 'TITULO_CONVALIDADO' => $titulo]);

        self::assertContains($error, $con('032'));
        self::assertNotContains($error, $con('032', 'S'));
        self::assertNotContains($error, $con('170'));
        self::assertNotContains($error, $con(''));
        self::assertNotContains($error, $con('ABC'));
        self::assertNotContains($error, $con('1700'));
        self::assertContains('FORMAT_MAX_LENGTH|' . self::HOJA_DOCENTE . '|2|TITULO_CONVALIDADO', $con('032', 'SS'));

        $errores = $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_PAIS_INSTITUCION_ESTUDIO' => '032', 'TITULO_CONVALIDADO' => '']);
        $mensaje = array_values(array_filter($errores, static fn ($e) => str_ends_with($e, 'TITULO_CONVALIDADO')));
        self::assertCount(1, $mensaje, 'Un solo error por celda y causa.');
    }

    public function test_titulo_pregrado_y_documento_nt(): void
    {
        $error = 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|DIRECTIVO|2|TITULO_PREGRADO';
        $con = fn (string $tipo, string $titulo = '') => $this->erroresCon(2197, 'DIRECTIVO', ['ID_TIPO_DOCUMENTO' => $tipo, 'TITULO_PREGRADO' => $titulo]);

        foreach (['CC', 'DE', 'CE', 'PS'] as $tipo) {
            self::assertContains($error, $con($tipo), $tipo);
            self::assertNotContains($error, $con($tipo, 'Ingeniero'), $tipo);
        }

        self::assertNotContains($error, $con('NT'));
        self::assertNotContains($error, $con('cc'));
        self::assertNotContains($error, $con('XX'));
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|DIRECTIVO|2|ID_TIPO_DOCUMENTO'], $con(''));
    }

    public function test_fuentes_nacional_e_internacional_de_1_a_8_y_fuera_del_conjunto(): void
    {
        $casos = [];

        foreach (ObligatoriedadDocumental::todas() as $hoja => $columnas) {
            foreach ($columnas as $campo => $regla) {
                if (in_array($regla['cuando']['column'] ?? null, ['ID_FUENTE_INTERNACIONAL', 'ID_FUENTE_NACIONAL'], true)) {
                    $casos[] = [$hoja, $campo, $regla['cuando']['column']];
                }
            }
        }

        self::assertCount(14, $casos);
        $porHoja = [];

        foreach ($this->definiciones() as $id => $definicion) {
            foreach ($definicion['sheets'] as $hoja) {
                $porHoja[$hoja['name']] = $id;
            }
        }

        foreach ($casos as [$hoja, $campo, $fuente]) {
            $id = $porHoja[$hoja];
            $error = "COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|{$hoja}|2|{$campo}";

            foreach (['1', '8'] as $valor) {
                self::assertContains($error, $this->erroresCon($id, $hoja, [$fuente => $valor, $campo => '']), "{$hoja}.{$campo} {$valor}");
            }

            self::assertNotContains($error, $this->erroresCon($id, $hoja, [$fuente => '1', $campo => '9']), "{$hoja}.{$campo} diligenciado");

            foreach (['9', '0', '01', ''] as $fuera) {
                self::assertNotContains($error, $this->erroresCon($id, $hoja, [$fuente => $fuera, $campo => '']), "{$hoja}.{$campo} '{$fuera}'");
            }
        }

        // Todos los valores 1..8 en una columna.
        foreach (['1', '2', '3', '4', '5', '6', '7', '8'] as $valor) {
            self::assertContains(
                'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|ACTIVIDAD_BIENESTAR|2|VLR_FINANCIACION_NACIONAL',
                $this->erroresCon(2636, 'ACTIVIDAD_BIENESTAR', ['ID_FUENTE_NACIONAL' => $valor, 'VLR_FINANCIACION_NACIONAL' => ''])
            );
        }
    }

    public function test_financiacion_nacional_reclasificada_c_no_se_exige(): void
    {
        foreach ([2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'] as $id => $hoja) {
            $errores = $this->erroresCon($id, $hoja, ['ID_FUENTE_INTERNACIONAL' => '1', 'VALOR_FINANCIACION_NACIONAL' => '']);
            self::assertSame([], array_values(array_filter($errores, static fn ($e) => str_ends_with($e, 'VALOR_FINANCIACION_NACIONAL'))), "{$id}");

            $largo = str_repeat('9', $this->columna($id, $hoja, 'VALOR_FINANCIACION_NACIONAL')['max_length'] + 1);
            self::assertContains("FORMAT_MAX_LENGTH|{$hoja}|2|VALOR_FINANCIACION_NACIONAL", $this->erroresCon($id, $hoja, ['VALOR_FINANCIACION_NACIONAL' => $largo]));
        }
    }

    /** Q-02: ID_IES_ESTUDIO vacío Y docente con título (ID_NIVEL_MAX_ESTUDIO en 1..9 u 11). */
    public function test_nombre_institucion_estudio_condicion_compuesta(): void
    {
        $error = 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|NOMBRE_INSTITUCION_ESTUDIO';
        $con = fn (string $nivel, string $ies, string $nombre = '') => $this->erroresCon(2199, self::HOJA_DOCENTE, [
            'ID_NIVEL_MAX_ESTUDIO' => $nivel, 'ID_IES_ESTUDIO' => $ies, 'NOMBRE_INSTITUCION_ESTUDIO' => $nombre,
        ]);

        foreach (['1', '3', '9', '11'] as $nivel) {
            self::assertContains($error, $con($nivel, ''), "con título {$nivel}, IES vacía");
            self::assertNotContains($error, $con($nivel, '', 'Universidad X'), "con título {$nivel}, nombre diligenciado");
            self::assertNotContains($error, $con($nivel, '1101'), "con título {$nivel}, IES diligenciada");
        }

        self::assertNotContains($error, $con('10', ''), 'Docente sin título (10).');
        foreach (['', ' ', '0', '12', '03', 'X', '10 '] as $nivel) {
            self::assertNotContains($error, $con($nivel, ''), "nivel vacío o inválido '{$nivel}'");
        }
        self::assertContains($error, $con('3', '   '), 'IES solo espacios cuenta como vacía.');

        $errores = $con('3', '');
        $mensaje = array_values(array_filter($errores, static fn ($e) => str_ends_with($e, 'NOMBRE_INSTITUCION_ESTUDIO')));
        self::assertCount(1, $mensaje, 'Un solo error por celda y causa.');

        $largo = str_repeat('A', $this->columna(2199, self::HOJA_DOCENTE, 'NOMBRE_INSTITUCION_ESTUDIO')['max_length'] + 1);
        self::assertContains('FORMAT_MAX_LENGTH|' . self::HOJA_DOCENTE . '|2|NOMBRE_INSTITUCION_ESTUDIO', $con('10', '', $largo));
    }

    /** Q-03: cada una de las 4 nulidades añadidas, con S, N, cero, disparador vacío e inválido y su celda. */
    public function test_cuatro_nulidades_q03_individualmente(): void
    {
        $definicion = $this->definiciones()[2199];
        $encabezados = array_column(array_column($definicion['sheets'], null, 'name')[self::HOJA_DOCENTE]['columns'], 'name');

        foreach (array_keys(self::NULIDAD_Q03) as $columna) {
            $nulidad = 'CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY|' . self::HOJA_DOCENTE . "|2|{$columna}";
            $propios = fn (array $errores) => array_values(array_filter($errores, static fn ($e) => str_ends_with($e, "|{$columna}")));

            self::assertSame([], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S', $columna => '7'])), "{$columna} S");
            self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . "|2|{$columna}"], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'S', $columna => ''])), "{$columna} S vacío");
            self::assertSame([], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'N', $columna => ''])), "{$columna} N vacío");
            self::assertSame([$nulidad], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'N', $columna => '7'])), "{$columna} N diligenciado");
            // Cero: es un valor informado (no vacío), igual que en el resto del motor.
            self::assertSame([$nulidad], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => 'N', $columna => '0'])), "{$columna} N con 0");
            foreach (['', 'n', 'X'] as $control) {
                self::assertSame([], $propios($this->erroresCon(2199, self::HOJA_DOCENTE, ['APLICA_DECRETO_1279' => $control, $columna => '7'])), "{$columna} control '{$control}'");
            }

            // Celda física.
            $libro = $this->libroValido($definicion);
            $libro[self::HOJA_DOCENTE]['f'][0] = ['APLICA_DECRETO_1279' => 'N', $columna => '7'] + $libro[self::HOJA_DOCENTE]['f'][0];
            $ruta = $this->escribir($libro);
            $crudo = (new ExcelReader())->read($ruta);
            $controlador = new PrevalidacionController();
            $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke($controlador, ['periodo_anio' => 2026, 'periodo_semestre' => 1], MapaColumnas::desdeHojasCrudas($crudo), EstructuraOficialDefinicion::identidad($crudo));
            $error = array_values(array_filter($this->validarConMaestroDePrueba($motor, (new ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion)->errors(), static fn ($e) => $e->column === $columna))[0];
            self::assertSame(MapaColumnas::letraColumna(array_search($columna, $encabezados, true)) . '2', $error->cell, $columna);
        }
    }

    /** Q-05 resuelto (D-6.6-2): un docente sin título (nivel 10) con país extranjero ya no exige TITULO_CONVALIDADO. */
    public function test_caso_residual_titulo_convalidado_en_docente_sin_titulo(): void
    {
        $error = 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|TITULO_CONVALIDADO';

        self::assertNotContains($error, $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_NIVEL_MAX_ESTUDIO' => '10', 'ID_PAIS_INSTITUCION_ESTUDIO' => '032', 'TITULO_CONVALIDADO' => '']));
        self::assertContains($error, $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_NIVEL_MAX_ESTUDIO' => '3', 'ID_PAIS_INSTITUCION_ESTUDIO' => '032', 'TITULO_CONVALIDADO' => '']));
        self::assertNotContains($error, $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_NIVEL_MAX_ESTUDIO' => '3', 'ID_PAIS_INSTITUCION_ESTUDIO' => '170', 'TITULO_CONVALIDADO' => '']));
        self::assertNotContains($error, $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_NIVEL_MAX_ESTUDIO' => '', 'ID_PAIS_INSTITUCION_ESTUDIO' => '032', 'TITULO_CONVALIDADO' => '']), 'Nivel vacío: no activa.');
        self::assertNotContains(
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|TITULO_CONVALIDADO',
            $this->erroresCon(2199, self::HOJA_DOCENTE, ['ID_NIVEL_MAX_ESTUDIO' => '10', 'ID_PAIS_INSTITUCION_ESTUDIO' => '', 'TITULO_CONVALIDADO' => '']),
            'Sin país informado no se exige.'
        );
    }

    /** Las advertencias del 6.1 no dependen de las nuevas condiciones. */
    public function test_advertencias_independientes_de_las_condiciones(): void
    {
        $definicion = $this->definiciones()[2199];
        $libro = $this->libroValido($definicion);
        [, $antes] = $this->validar($libro, $definicion);

        $libro[self::HOJA_DOCENTE]['f'][0]['APLICA_DECRETO_1279'] = 'S';
        $libro[self::HOJA_DOCENTE]['f'][0]['PUNTOS_CATEGORIA'] = '';
        [$errores, $despues] = $this->validar($libro, $definicion);

        self::assertContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|' . self::HOJA_DOCENTE . '|2|PUNTOS_CATEGORIA', $errores);
        self::assertNotEmpty($antes);
        self::assertSame($antes, $despues);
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
        $resultado = $this->validarConMaestroDePrueba($motor, (new ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion);

        return [$this->claves($resultado->errors()), $this->claves($resultado->warnings())];
    }
}
