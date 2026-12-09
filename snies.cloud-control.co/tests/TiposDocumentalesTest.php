<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\PlantillaMetadataReader;
use Servicio\Prevalidacion\ObligatoriedadDocumental;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 6.4 (6B-4) — tipos documentales (`digits`, `date`) y dominios de los
 * disparadores. Los oráculos son literales (valores y cifras esperadas
 * escritos aquí), no derivados de la lógica que se comprueba.
 */
class TiposDocumentalesTest extends TestCase
{
    use LibroOficialTrait;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $definiciones = null;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    // ===================== Lector: declaración anclada =====================

    public function test_tipo_anclado_a_la_declaracion_de_la_nota(): void
    {
        $notas = [
            'DIVIPOLA' => ['Obligatario, numérico (5). Código Divipola del municipio.', 'digits'],
            'PESOS' => ['Numérico (20). Adiciones. Valor en pesos sin decimales.', 'digits'],
            'REPETIDO' => ['Obligatario, numérico (2). Entidad. Los valores válidos son: Obligatario, numérico (2). 1 Uno.', 'digits'],
            'PORCENTAJE' => ['Obligatorio, numérico (5,2). Porcentaje de tiempo.', null],
            'FECHA' => ['Obligatario, tipo fecha (dd/mm/aaaa o dd-mm-aaaa) Fecha de nacimiento.', 'date'],
            'SOLO_PALABRA' => ['Fecha de expedición del documento.', null],
            'ALFABETICO' => ['Obligatario, alfabético (150). Primer nombre.', null],
            'ALFANUMERICO' => ['Alfanumérico (30). Código.', null],
            'MIXTO' => ['Alfanumérico (30). También numérico (5).', null],
            'AMBIGUO' => ['tipo fecha (dd/mm/aaaa) y numérico (4).', null],
        ];
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('HOJA');
        $columna = 1;
        foreach ($notas as $nombre => [$nota]) {
            $celda = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columna) . '1';
            $hoja->setCellValue($celda, $nombre);
            $hoja->getComment($celda)->getText()->createTextRun($nota);
            $columna++;
        }
        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        $meta = (new PlantillaMetadataReader())->leerObligatoriedadDeEncabezados($ruta, 'HOJA');

        foreach ($notas as $nombre => [, $esperado]) {
            self::assertSame($esperado, $meta[$nombre]['type'], $nombre);
        }
        self::assertNull($meta['PORCENTAJE']['max_length'], 'La longitud usa la misma ancla: «(5,2)» no la declara.');
        self::assertSame(20, $meta['PESOS']['max_length']);
    }

    // ===================== FormatValidator: digits, date, dominio y disparadores =====================

    private const HOJA = ['sheets' => [[
        'name' => 'H',
        'columns' => [
            ['name' => 'COD', 'type' => 'digits', 'max_length' => 5],
            ['name' => 'FECHA', 'type' => 'date'],
            ['name' => 'PAIS', 'type' => 'digits', 'max_length' => 3],
            ['name' => 'DEP', 'required_when' => ['column' => 'PAIS', 'not_in' => ['170'], 'dominio' => '/^[0-9]{1,3}$/']],
            ['name' => 'FUENTE', 'type' => 'digits', 'max_length' => 2, 'allowed_values' => ['1', '2', '3', '4', '5', '6', '7', '8']],
            ['name' => 'OBLIG', 'type' => 'digits', 'required' => true],
        ],
    ]]];

    /** @return list<string> "CODIGO|columna" */
    private function errores(array $fila): array
    {
        $fila += ['COD' => null, 'FECHA' => null, 'PAIS' => null, 'DEP' => 'x', 'FUENTE' => null, 'OBLIG' => '1'];
        $resultado = new PrevalidationResult();
        (new CompletenessValidator())->validate(['H' => [$fila]], self::HOJA, $resultado);
        (new FormatValidator())->validate(['H' => [$fila]], self::HOJA, $resultado);

        return array_map(static fn ($e) => "{$e->code}|{$e->column}", $resultado->errors());
    }

    public function test_digits_acepta_codigos_cantidades_y_ceros(): void
    {
        foreach (['08001', '00000', '0', '123', 7, ' 123 ', "\u{00A0}123"] as $valor) {
            self::assertSame([], $this->errores(['COD' => $valor]), var_export($valor, true));
        }
    }

    public function test_digits_rechaza_signos_decimales_separadores_porcentajes_y_notacion(): void
    {
        foreach (['-5', '+5', '12.5', '12,5', '1,234', '25%', '1e3', '1 234', 'A1', '0x1F'] as $valor) {
            self::assertSame(['FORMAT_INVALID_TYPE|COD'], $this->errores(['COD' => $valor]), $valor);
        }

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['H' => [['COD' => '1,234']]], self::HOJA, $resultado);
        self::assertSame(
            'El campo COD debe contener solo dígitos (0-9), sin signos, decimales, separadores de miles, porcentajes, notación científica ni espacios internos.',
            $resultado->errors()[0]->message
        );
    }

    public function test_date_exige_una_fecha_real_dd_mm_aaaa(): void
    {
        // INC-004-C (D-C1): los espacios y saltos de línea exteriores se ignoran en la comprobación.
        // INC-009: día y mes con uno o dos dígitos (16/3/1995 y 6/03/1995 pasan a ser válidas).
        foreach (['16/03/1995', '16-03-1995', '29/02/2024', '29/02/2000', '01/01/1900', ' 16/03/1995', '16/03/1995 ', "16/03/1995\n", '16/3/1995', '6/03/1995'] as $valida) {
            self::assertSame([], $this->errores(['FECHA' => $valida]), $valida);
        }

        foreach (['29/02/2023', '29/02/1900', '31/04/2026', '00/01/2026', '3/16/1995', '1995-03-16', '16/03/95', '16/03-1995', '34774', '16/03/ 1995', '016/3/1995', '6/003/1995'] as $invalida) {
            self::assertSame(['FORMAT_INVALID_TYPE|FECHA'], $this->errores(['FECHA' => $invalida]), "'{$invalida}'");
        }

        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['H' => [['FECHA' => '3/16/1995']]], self::HOJA, $resultado);
        // INC-004-C (C5): mensaje común a fechas de texto y fechas de Excel (texto actualizado en INC-009).
        self::assertSame('La fecha de FECHA debe tener el formato día/mes/año con barra o guion (d/m/aaaa, dd/mm/aaaa, d-m-aaaa o dd-mm-aaaa): día y mes con uno o dos dígitos, año con cuatro dígitos, el mismo separador en toda la fecha, y ser una fecha real. Si la celda es una fecha de Excel, use un formato de celda día/mes/año con año de cuatro dígitos (p. ej. dd/mm/aaaa o d/m/aaaa).', $resultado->errors()[0]->message);
    }

    public function test_vacios_y_obligatoriedad_sin_errores_duplicados(): void
    {
        self::assertSame([], $this->errores(['COD' => '', 'FECHA' => '   ']), 'Opcionales vacíos.');
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|OBLIG'], $this->errores(['OBLIG' => '']), 'Obligatorio vacío: un solo error.');
    }

    public function test_dominio_prevalece_sobre_digits_con_un_solo_error(): void
    {
        self::assertSame([], $this->errores(['FUENTE' => '8']));
        self::assertSame(['FORMAT_INVALID_VALUE|FUENTE'], $this->errores(['FUENTE' => 'X']));
        self::assertSame(['FORMAT_INVALID_VALUE|FUENTE'], $this->errores(['FUENTE' => '9']));
        self::assertSame(['FORMAT_INVALID_VALUE|FUENTE'], $this->errores(['FUENTE' => ' 1']), 'Dominio: comparación exacta (6.3).');
        self::assertSame(['FORMAT_INVALID_VALUE|FUENTE'], $this->errores(['FUENTE' => '01']));
    }

    /**
     * Coherencia (D-6.4-3): un disparador nunca es válido por el tipo e inválido
     * para la condición. Con espacios exteriores, el tipo lo rechaza (estricto) y
     * la condición no se activa: hay un error y no se omite nada en silencio.
     */
    public function test_disparador_estricto_y_coherente_con_su_condicion(): void
    {
        self::assertSame(['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|DEP'], $this->errores(['PAIS' => '032', 'DEP' => '']));
        self::assertSame([], $this->errores(['PAIS' => '170', 'DEP' => '']));
        self::assertSame(['FORMAT_INVALID_TYPE|PAIS'], $this->errores(['PAIS' => ' 032', 'DEP' => '']));
        self::assertSame(['FORMAT_INVALID_TYPE|PAIS'], $this->errores(['PAIS' => '3.2', 'DEP' => '']));
        self::assertSame(['FORMAT_MAX_LENGTH|PAIS', 'FORMAT_INVALID_TYPE|PAIS'], $this->errores(['PAIS' => '32.0', 'DEP' => '']), 'Longitud y tipo: infracciones distintas.');
        self::assertSame([], $this->errores(['COD' => ' 032']), 'Una columna que no es disparador sí tolera espacios exteriores.');
    }

    /**
     * Celdas nativas de Excel por el flujo real (ExcelReader + adaptador): se
     * valida el texto visible de la celda, salvo los números y fechas nativos
     * (INC-004: número por su valor real; fecha por su valor y su formato de
     * celda, ver FechasNativasExcelTest).
     */
    public function test_celdas_nativas_y_formateadas_de_excel(): void
    {
        $casos = [
            // [valor, formato, tipo, ¿válido?]
            'COD_CERO' => [8001, '00000', 'digits', true],        // se ve "08001"
            'COD_TEXTO' => ['08001', null, 'digits', true],
            'ENTERO' => [42, null, 'digits', true],
            'FORMULA' => ['=40+2', null, 'digits', true],          // resultado visible "42"
            // INC-004-B: un número nativo se valida por su valor real, no por su presentación.
            'MILES' => [1234567, '#,##0', 'digits', true],          // se ve "1,234,567"; valor 1234567
            'PORCENTAJE' => [0.25, '0%', 'digits', false],          // "25%"
            'DECIMAL' => [12.5, null, 'digits', false],             // "12.5"
            'NEGATIVO' => [-5, null, 'digits', false],
            'FECHA_DMY' => [34774, 'dd/mm/yyyy', 'date', true],     // "16/03/1995"
            // INC-004-C (decisión del propietario, sustituye el criterio de 2026-11-30):
            // una fecha nativa también debe tener formato de celda dd/mm/aaaa o dd-mm-aaaa.
            'FECHA_MDY' => [34774, 'm/d/yyyy', 'date', false],
            'FECHA_DMY_GUION' => [34774, 'dd-mm-yyyy', 'date', true],
            'FECHA_TEXTO' => ['29/02/2024', null, 'date', true],
            'FECHA_TEXTO_MALA' => ['29/02/2023', null, 'date', false],
        ];
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('H');
        $columnas = [];
        $i = 1;
        foreach ($casos as $nombre => [$valor, $formato, $tipo]) {
            $letra = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i++);
            $hoja->setCellValue("{$letra}1", $nombre);
            is_string($valor) && !str_starts_with($valor, '=')
                ? $hoja->setCellValueExplicit("{$letra}2", $valor, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING)
                : $hoja->setCellValue("{$letra}2", $valor);
            if ($formato !== null) {
                $hoja->getStyle("{$letra}2")->getNumberFormat()->setFormatCode($formato);
            }
            $columnas[] = ['name' => $nombre, 'type' => $tipo, 'read_as' => 'text'];
        }
        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        $definicion = ['sheets' => [['name' => 'H', 'columns' => $columnas]]];
        $datos = (new \Servicio\Prevalidacion\Excel\ExcelToDataAdapter())->adapt((new \Servicio\Prevalidacion\Excel\ExcelReader())->read($ruta), $definicion);
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate($datos, $definicion, $resultado);
        $conError = array_map(static fn ($e) => $e->column, $resultado->errors());

        self::assertSame('08001', $datos['H'][0]['COD_CERO'], 'El cero inicial visible se conserva.');
        foreach ($casos as $nombre => [, , , $valido]) {
            self::assertSame(!$valido, in_array($nombre, $conError, true), "{$nombre}: '{$datos['H'][0][$nombre]}'");
        }
    }

    // ===================== Catálogo de formatos =====================

    public function test_dominios_y_exclusiones_del_catalogo(): void
    {
        $formatos = ObligatoriedadDocumental::formatos();
        $dominios = array_merge(...array_values(array_map(static fn ($h) => array_keys($h), $formatos['dominios'])));

        // Sprint 6.6 (D-6.6-3): + INSTITUCION_MULTILATERAL (S/N), disparador de 2617.
        self::assertCount(13, $dominios);
        self::assertSame(['S', 'N'], $formatos['dominios']['CONVENIOS_INTERNAC_INSTUCIONES']['INSTITUCION_MULTILATERAL']);
        self::assertSame(['CC', 'DE', 'CE', 'PS', 'NT'], $formatos['dominios']['DIRECTIVO']['ID_TIPO_DOCUMENTO']);
        self::assertSame(['S', 'N'], $formatos['dominios']['DOCENTE_UNIVERSIDAD_PUBLICA']['APLICA_DECRETO_1279']);
        self::assertEqualsCanonicalizing(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11'], $formatos['dominios']['DOCENTE_UNIVERSIDAD_PUBLICA']['ID_NIVEL_MAX_ESTUDIO']);
        self::assertSame(ReglasNegocioDefinicion::FUENTES_VALIDAS, $formatos['dominios']['ACTIVIDAD_BIENESTAR']['ID_FUENTE_INTERNACIONAL']);
        self::assertSame(['1', '2', '3', '4', '5', '6', '7', '8'], $formatos['dominios']['CONSULTORIA']['ID_FUENTE_NACIONAL']);
        // Sprint 6.6 (D-6.6-6): salen 10 financieras (4 códigos, 4 TRIMESTRE, AUMENTO, DISMINUCION).
        self::assertSame(19, array_sum(array_map('count', $formatos['sin_tipo'])));
    }

    // ===================== Definiciones reales de las 57 plantillas =====================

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

    private function columna(int $plantilla, string $hoja, string $campo): array
    {
        return array_column(array_column($this->definiciones()[$plantilla]['sheets'], null, 'name')[$hoja]['columns'], null, 'name')[$campo];
    }

    public function test_cifras_y_muestras_de_las_57_definiciones(): void
    {
        $tipos = [];
        foreach ($this->definiciones() as $definicion) {
            foreach ($this->hojasDeDatos($definicion) as $hoja) {
                foreach ($hoja['columns'] as $c) {
                    $tipos[$c['type'] ?? '-'] = ($tipos[$c['type'] ?? '-'] ?? 0) + 1;
                }
            }
        }

        self::assertCount(57, $this->definiciones());
        // Sprint 6.6 (D-6.6-6): +10 financieras con digits.
        self::assertSame(401, $tipos['digits']);
        self::assertSame(52, $tipos['date']);

        // Muestras literales.
        self::assertSame('digits', $this->columna(1327, 'ADMITIDO', 'ID_MUNICIPIO')['type']);
        self::assertSame('date', $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'FECHA_NACIMIENTO')['type']);
        self::assertSame('numero', $this->columna(2199, 'DOCENTE_CONTRATO', 'PORCENTAJE_DOCENCIA')['type'], 'numérico (5,2): `numero` 0-100 sin escala (D-6.6-5).');
        self::assertArrayNotHasKey('type', $this->columna(2631, 'SITUACION_FINANCIERA_Y_ERI', 'VALOR'), 'D-6.4-2.');
        self::assertArrayNotHasKey('type', $this->columna(1330, 'ESTUDIANTE_PRIMER_CURSO', 'AÑO'), 'R01 valida el periodo.');
        self::assertArrayNotHasKey('type', $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'TITULO_RECIBIDO'), 'Alfabético sin cambios (D-6.4-4).');
        self::assertSame(['S', 'N'], $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'APLICA_DECRETO_1279')['allowed_values']);
        self::assertSame('digits', $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'ID_PAIS_INSTITUCION_ESTUDIO')['type']);
        self::assertArrayNotHasKey('allowed_values', $this->columna(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'ID_PAIS_INSTITUCION_ESTUDIO'), 'Sin catálogo ISO inventado.');

        // Curadas intactas: sin digits ni date nuevos.
        foreach ([1, 1335] as $curada) {
            foreach ($this->hojasDeDatos($this->definiciones()[$curada]) as $hoja) {
                foreach ($hoja['columns'] as $c) {
                    self::assertNotContains($c['type'] ?? null, ['digits', 'date'], "{$curada} {$c['name']}");
                }
            }
        }
    }

    /**
     * Para cada plantilla: el libro sintético válido sigue sin errores, y un
     * valor de tipo incorrecto en la primera columna `digits` y `date` de cada
     * hoja produce exactamente un FORMAT_INVALID_TYPE en su celda.
     */
    public function test_cada_plantilla_valida_sin_errores_y_detecta_tipos_incorrectos(): void
    {
        $negativos = 0;

        foreach ($this->definiciones() as $id => $definicion) {
            $valido = $this->libroValido($definicion);
            self::assertSame([], $this->clavesDe($valido, $definicion), "{$id}: libro válido");

            foreach ($this->hojasDeDatos($definicion) as $nombre => $hoja) {
                // Valores incorrectos que respetan cualquier longitud máxima (≥ 1).
                foreach (['digits' => 'X', 'date' => '31/02/2020'] as $tipo => $malo) {
                    $columna = array_values(array_filter($hoja['columns'], static fn ($c) => ($c['type'] ?? null) === $tipo && !isset($c['allowed_values'])))[0] ?? null;
                    if ($columna === null) {
                        continue;
                    }
                    $libro = $valido;
                    $libro[$nombre]['f'][0][$columna['name']] = $malo;
                    $errores = array_values(array_filter($this->clavesDe($libro, $definicion), static fn ($e) => str_ends_with($e, '|' . $columna['name'])));
                    self::assertSame(["FORMAT_INVALID_TYPE|{$nombre}|2|{$columna['name']}"], $errores, "{$id} {$nombre}.{$columna['name']}");
                    $negativos++;
                }
            }
        }

        self::assertGreaterThan(40, $negativos);
    }

    public function test_exclusiones_conservan_el_comportamiento_anterior(): void
    {
        $con = function (int $id, string $hoja, array $valores): array {
            $definicion = $this->definiciones()[$id];
            $libro = $this->libroValido($definicion);
            $libro[$hoja]['f'][0] = $valores + $libro[$hoja]['f'][0];

            return $this->clavesDe($libro, $definicion);
        };

        self::assertSame([], $con(2631, 'SITUACION_FINANCIERA_Y_ERI', ['VALOR' => '-500']), 'Financiera: sin tipo (D-6.4-2).');
        self::assertSame([], $con(2199, 'DOCENTE_CONTRATO', ['PORCENTAJE_DOCENCIA' => '12.5']), 'numérico (5,2).');

        $periodo = $con(1330, 'ESTUDIANTE_PRIMER_CURSO', ['AÑO' => '20a6']);
        self::assertSame(['PERIODO_ANIO_NO_ENTERO|ESTUDIANTE_PRIMER_CURSO|2|AÑO'], $periodo, 'R01: un solo error de formato del periodo.');
    }

    public function test_disparadores_reales_con_dominio_sin_errores_derivados(): void
    {
        $con = function (int $id, string $hoja, array $valores): array {
            $definicion = $this->definiciones()[$id];
            $libro = $this->libroValido($definicion);
            $libro[$hoja]['f'][0] = $valores + $libro[$hoja]['f'][0];

            return $this->clavesDe($libro, $definicion);
        };

        self::assertSame(['FORMAT_INVALID_VALUE|DOCENTE_UNIVERSIDAD_PUBLICA|2|ID_NIVEL_MAX_ESTUDIO'], $con(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', ['ID_NIVEL_MAX_ESTUDIO' => '12', 'ID_IES_ESTUDIO' => '', 'NOMBRE_INSTITUCION_ESTUDIO' => '']));
        self::assertSame(['FORMAT_INVALID_VALUE|DIRECTIVO|2|ID_TIPO_DOCUMENTO'], $con(2197, 'DIRECTIVO', ['ID_TIPO_DOCUMENTO' => 'XX', 'TITULO_PREGRADO' => '']));
        self::assertSame(['FORMAT_INVALID_VALUE|ACTIVIDAD_BIENESTAR|2|ID_FUENTE_NACIONAL'], $con(2636, 'ACTIVIDAD_BIENESTAR', ['ID_FUENTE_NACIONAL' => '9', 'VLR_FINANCIACION_NACIONAL' => '']));
        self::assertSame(['FORMAT_INVALID_VALUE|PROY_INVEST_FTE_INTERNACIONAL|2|ID_FUENTE_INTERNACIONAL'], $con(2629, 'PROY_INVEST_FTE_INTERNACIONAL', ['ID_FUENTE_INTERNACIONAL' => '0', 'ID_PAIS_FINANCIADOR' => '']));
        self::assertSame(
            ['FORMAT_INVALID_TYPE|DOCENTE_UNIVERSIDAD_PUBLICA|2|ID_PAIS_INSTITUCION_ESTUDIO'],
            $con(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', ['ID_PAIS_INSTITUCION_ESTUDIO' => ' 032', 'TITULO_CONVALIDADO' => ''])
        );
    }
}
