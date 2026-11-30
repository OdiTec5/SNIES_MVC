<?php

declare(strict_types=1);

namespace Tests;

use Controlador\PrevalidacionController;
use Nucleo\Database;
use Nucleo\Env;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\CargaService;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\PrevalidationResultService;

/**
 * Sprint 3B — recorrido real de las tres reglas:
 *
 *   Excel oficial local (SOLO LECTURA) -> resolverParaPrevalidar()
 *   (AutoDefinicionService + saneador + ReglasNegocioDefinicion)
 *   -> archivo de carga SINTÉTICO (directorio temporal del sistema, se
 *   borra en tearDown) -> ExcelReader -> ExcelToDataAdapter -> motor REAL
 *   de `PrevalidacionController::construirMotor()` (por reflexión, mismo
 *   orden de validadores que producción) -> errores por hoja/fila/columna.
 *
 * Los Excel oficiales usados son los de `storage/templates/` identificados
 * en la auditoría del Sprint 3A por sus hojas oficiales (no verificados
 * byte a byte contra producción). Ningún dato personal real: todos los
 * valores son sintéticos ("1", "CONV001"...).
 *
 * Única escritura en BD (base aislada): una fila desechable en `cargas`
 * para la prueba de contexto, borrada en tearDown.
 */
class ReglasNuevasIntegracionTest extends TestCase
{
    use MaestroDePruebaTrait;

    /** id => [slug real, nombre, archivo oficial local, hoja de datos] — módulo internacionalizacion. */
    private const MOVILIDADES = [
        2618 => ['Movilidad de docentes del exterior', 'Movilidad de docentes del exterior hacia Colombia', 'f8d53b2ef32a15661303a4578e551d55.xlsx', 'MOV_DOCENTE_HACIA_COLOMBIA'],
        2619 => ['movilidad de docentes hacia el exterior', 'Movilidad de docentes hacia el exterior', '73c83a07b014d6ff4fb70f1d7b63bd9c.xlsx', 'MOV_DOCENTE_HACIA_EL_EXTERIOR'],
        2620 => ['movilidad de estudiantes del exterior hacia Colombia', 'Movilidad de estudiantes del exterior hacia Colombia', 'e1ba85e768229b3b8b747cf3fe763235.xlsx', 'MOV_ESTUD_HACIA_COLOMBIA'],
        2621 => ['movilidad de estudiantes hacia el exterior', 'Movilidad de estudiantes hacia el exterior', '72991fb4a51c522026903f0bf679635c.xlsx', 'MOV_ESTUD_HACIA_EL_EXTERIOR'],
        2622 => ['movilidad de personal administrativo del exterior hacia Colombia', 'Movilidad de personal administrativo del exterior hacia Colombia', '1e85c508f9dfbdaf6a55a71aa90eb064.xlsx', 'MOV_ADMITIVO_HACIA_COLOMBIA'],
        2623 => ['movilidad de personal administrativo hacia el exterior', 'Movilidad de personal administrativo hacia el exterior', 'e7f8a8339a4b26a00f840d918876dc56.xlsx', 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'],
    ];

    private const VALORES_POR_DEFECTO = [
        'AÑO' => '2026',
        'SEMESTRE' => '1',
        'MOVILIDAD_POR_CONVENIO' => 'N',
        'CODIGO_CONVENIO' => null,
        'ID_FUENTE_INTERNACIONAL' => null,
        'ID_PAIS_FINANCIADOR' => null,
        'VALOR_FINANCIACION_INTERNAC' => null,
        'VLR_FINANCIACION_INTERNACIONAL' => null,
    ];

    /** @var list<string> */
    private array $archivos = [];

    /** @var list<int> */
    private array $cargasCreadas = [];

    private ?\PDO $pdo = null;

    /** @var list<int> */
    private array $versionesCreadas = [];

    /** @var list<string> marcas únicas de los mensajes del sistema generados por el subproceso */
    private array $marcasMensaje = [];

    protected function tearDown(): void
    {
        foreach ($this->archivos as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        // Limpieza dirigida, en orden de claves foráneas (RESTRICT): prevalidaciones -> carga -> versión.
        foreach ($this->cargasCreadas as $id) {
            $ids = $this->pdo->prepare('SELECT id FROM prevalidaciones WHERE carga_id = :id');
            $ids->execute(['id' => $id]);

            foreach ($ids->fetchAll(\PDO::FETCH_COLUMN) as $prevalidacionId) {
                $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id = :id")->execute(['id' => $prevalidacionId]);
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE id = :id')->execute(['id' => $prevalidacionId]);
            }

            $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'cargas' AND subject_id = :id")->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM cargas WHERE id = :id')->execute(['id' => $id]);
        }

        foreach ($this->marcasMensaje as $marca) {
            $this->pdo->prepare('DELETE FROM mensajes WHERE remitente_id IS NULL AND cuerpo LIKE :marca')->execute(['marca' => '%' . $marca . '%']);
        }

        foreach ($this->versionesCreadas as $id) {
            $this->pdo->prepare('DELETE FROM plantilla_versiones WHERE id = :id')->execute(['id' => $id]);
        }
    }

    // ===================== Utilidades =====================

    private function definicion(?string $slug, string $nombre, string $archivo, ?string $modulo): array
    {
        $relativo = 'storage/templates/' . $archivo;

        if (!is_file(base_path($relativo))) {
            self::markTestSkipped("Archivo oficial local no disponible: {$relativo}");
        }

        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar($slug, $nombre, $relativo, $modulo);
        self::assertSame('auto', $resolucion['origen']);

        return $resolucion['definicion'];
    }

    /**
     * Escribe un archivo de carga sintético con TODAS las hojas y columnas de
     * la definición (mismo encabezado que la plantilla oficial). `null` en
     * `$filas` = fila completamente vacía (el adaptador la omite).
     *
     * Sprint 3D: `$vaciasAntesDe` inserta una columna física SIN encabezado
     * (con un dato ajeno, "NO_ES_DATO") justo antes de cada encabezado
     * indicado, para reproducir el caso que desplazaba las coordenadas.
     *
     * @param array<string, list<array<string, mixed>|null>> $filasPorHoja
     * @param list<string> $vaciasAntesDe
     */
    private function escribirCarga(array $definicion, array $filasPorHoja, bool $invertirColumnas = false, array $vaciasAntesDe = []): string
    {
        $libro = new Spreadsheet();
        $libro->removeSheetByIndex(0);

        foreach ($definicion['sheets'] as $hojaDef) {
            $hoja = $libro->createSheet();
            $hoja->setTitle($hojaDef['name']);

            // INC-001: un archivo válido conserva la hoja INFO con la identidad oficial.
            if ($hojaDef['name'] === 'INFO') {
                $hoja->fromArray([
                    ['Información de Control. No editar, mover o eliminar esta hoja.'],
                    ['Nombre de la Plantilla', $definicion['identidad']['nombre'] ?? ''],
                    ['Descripción de la Plantilla', $definicion['identidad']['nombre'] ?? ''],
                    ['Código de la Plantilla', $definicion['identidad']['codigo'] ?? ''],
                ]);
                continue;
            }

            $nombres = array_column($hojaDef['columns'], 'name');

            if ($invertirColumnas) {
                $nombres = array_reverse($nombres);
            }

            $encabezados = [];

            foreach ($nombres as $nombre) {
                if (in_array($nombre, $vaciasAntesDe, true)) {
                    $encabezados[] = null;
                }

                $encabezados[] = $nombre;
            }

            foreach ($encabezados as $c => $encabezado) {
                if ($encabezado !== null) {
                    $hoja->setCellValueExplicit([$c + 1, 1], $encabezado, DataType::TYPE_STRING);
                }
            }

            // Sprint 6.4: una columna de fecha recibe por defecto una fecha válida, no '1'.
            $tipos = array_column($hojaDef['columns'], 'type', 'name');

            foreach ($filasPorHoja[$hojaDef['name']] ?? [] as $i => $fila) {
                if ($fila === null) {
                    continue;
                }

                foreach ($encabezados as $c => $encabezado) {
                    if ($encabezado === null) {
                        $hoja->setCellValueExplicit([$c + 1, $i + 2], 'NO_ES_DATO', DataType::TYPE_STRING);
                        continue;
                    }

                    $valor = array_key_exists($encabezado, $fila)
                        ? $fila[$encabezado]
                        : (array_key_exists($encabezado, self::VALORES_POR_DEFECTO) ? self::VALORES_POR_DEFECTO[$encabezado] : (($tipos[$encabezado] ?? null) === 'date' ? '01/01/2000' : '1'));

                    if ($valor === null || $valor === '') {
                        continue;
                    }

                    if (is_int($valor)) {
                        $hoja->setCellValue([$c + 1, $i + 2], $valor); // celda numérica real de Excel
                    } else {
                        $hoja->setCellValueExplicit([$c + 1, $i + 2], (string) $valor, DataType::TYPE_STRING);
                    }
                }
            }
        }

        $ruta = sys_get_temp_dir() . '/snies_phpunit_sprint3b_' . uniqid('', true) . '.xlsx';
        (new Xlsx($libro))->save($ruta);
        $this->archivos[] = $ruta;

        return $ruta;
    }

    /** Mismo recorrido que `PrevalidacionController::ejecutar()`: lectura, mapa de columnas, adaptación y motor. */
    private function prevalidar(array $definicion, string $ruta, array $carga = ['periodo_anio' => 2026, 'periodo_semestre' => 1]): PrevalidationResult
    {
        $crudo = (new ExcelReader())->read($ruta);
        $datos = (new ExcelToDataAdapter())->adapt($crudo, $definicion);
        $controlador = new PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke($controlador, $carga, MapaColumnas::desdeHojasCrudas($crudo), EstructuraOficialDefinicion::identidad($crudo));

        return $this->validarConMaestroDePrueba($motor, $datos, $definicion);
    }

    /** @return list<string> "CODIGO|hoja|fila|columna", ordenados */
    private function errores(PrevalidationResult $resultado): array
    {
        $lista = array_map(
            static fn ($e) => $e->code . '|' . $e->sheet . '|' . ($e->row ?? '-') . '|' . ($e->column ?? '-'),
            $resultado->errors()
        );
        sort($lista);

        return $lista;
    }

    /** @return list<string> */
    private function esperados(string $hoja, array $pares): array
    {
        $lista = array_map(static fn (array $p) => $p[0] . '|' . $hoja . '|' . $p[1] . '|' . $p[2], $pares);
        sort($lista);

        return $lista;
    }

    private function columnasHoja(array $definicion, string $hoja): array
    {
        foreach ($definicion['sheets'] as $h) {
            if ($h['name'] === $hoja) {
                return array_column($h['columns'], null, 'name');
            }
        }

        self::fail("La hoja {$hoja} no está en la definición.");
    }

    // ===================== Las seis movilidades: reglas 01, 02 y 03 =====================

    public static function movilidades(): array
    {
        $casos = [];

        foreach (self::MOVILIDADES as $id => $datos) {
            $casos["{$id} {$datos[3]}"] = [$id, false];
        }

        $casos['2621 con columnas en orden inverso'] = [2621, true];

        return $casos;
    }

    #[DataProvider('movilidades')]
    public function test_movilidad_aplica_las_tres_reglas_fila_por_fila(int $id, bool $invertir): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[$id];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        // Obligatoriedad ORIGINAL derivada del comentario oficial, conservada en la definición.
        $columnas = $this->columnasHoja($definicion, $hoja);
        self::assertTrue($columnas['CODIGO_CONVENIO']['required']);
        self::assertTrue($columnas['ID_PAIS_FINANCIADOR']['required']);
        self::assertTrue($columnas['VALOR_FINANCIACION_INTERNAC']['required']);
        self::assertFalse($columnas['ID_FUENTE_INTERNACIONAL']['required']);
        self::assertSame(30, $columnas['CODIGO_CONVENIO']['max_length']);

        $filas = [
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => 'CONV001'],          // 2  correcto
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => ''],                 // 3  S sin código
            ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => ''],                 // 4  N sin código (antes: falso error)
            null,                                                                       // 5  fila vacía intermedia
            ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'CONV001'],          // 6  N con código
            ['MOVILIDAD_POR_CONVENIO' => 'X', 'CODIGO_CONVENIO' => ''],                 // 7  movilidad inválida
            ['MOVILIDAD_POR_CONVENIO' => 's', 'CODIGO_CONVENIO' => 'CONV001'],          // 8  minúscula
            ['MOVILIDAD_POR_CONVENIO' => 'n', 'CODIGO_CONVENIO' => ''],                 // 9  minúscula
            ['MOVILIDAD_POR_CONVENIO' => '', 'CODIGO_CONVENIO' => ''],                  // 10 movilidad vacía
            ['ID_FUENTE_INTERNACIONAL' => '3', 'ID_PAIS_FINANCIADOR' => '170', 'VALOR_FINANCIACION_INTERNAC' => '1000'], // 11
            ['ID_FUENTE_INTERNACIONAL' => 3, 'VALOR_FINANCIACION_INTERNAC' => '500'],    // 12 fuente numérica, sin país
            ['ID_FUENTE_INTERNACIONAL' => '7', 'ID_PAIS_FINANCIADOR' => '0'],           // 13 sin valor; país 0 es un valor
            ['ID_FUENTE_INTERNACIONAL' => '9'],                                         // 14 fuera de rango, sin derivados
            ['ID_PAIS_FINANCIADOR' => '170', 'VALOR_FINANCIACION_INTERNAC' => '0'],     // 15 sin fuente, con datos
            ['AÑO' => 2025],                                                            // 16 año distinto (celda numérica)
            ['SEMESTRE' => '01'],                                                       // 17 semestre 01
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => str_repeat('C', 31)], // 18 longitud original
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => '0'],                // 19 código 0
            ['ID_FUENTE_INTERNACIONAL' => '1.5'],                                       // 20 fuente decimal
            ['ID_FUENTE_INTERNACIONAL' => 'A'],                                         // 21 fuente alfabética
            ['ID_FUENTE_INTERNACIONAL' => '2', 'ID_PAIS_FINANCIADOR' => '1234', 'VALOR_FINANCIACION_INTERNAC' => '1'], // 22
            ['AÑO' => '2026.00'],                                                       // 23 año con decimales
            ['ID_FUENTE_INTERNACIONAL' => '01'],                                        // 24 representación ambigua
            [],                                                                          // 25 fila por defecto, correcta
        ];

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => $filas], $invertir));

        self::assertSame($this->esperados($hoja, [
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 3, 'CODIGO_CONVENIO'],
            ['CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY', 6, 'CODIGO_CONVENIO'],
            ['FORMAT_INVALID_VALUE', 7, 'MOVILIDAD_POR_CONVENIO'],
            ['FORMAT_INVALID_VALUE', 8, 'MOVILIDAD_POR_CONVENIO'],
            ['FORMAT_INVALID_VALUE', 9, 'MOVILIDAD_POR_CONVENIO'],
            ['COMPLETENESS_REQUIRED_EMPTY', 10, 'MOVILIDAD_POR_CONVENIO'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 12, 'ID_PAIS_FINANCIADOR'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 13, 'VALOR_FINANCIACION_INTERNAC'],
            ['FORMAT_INVALID_VALUE', 14, 'ID_FUENTE_INTERNACIONAL'],
            ['PERIODO_ANIO_NO_CORRESPONDE', 16, 'AÑO'],
            ['PERIODO_SEMESTRE_INVALIDO', 17, 'SEMESTRE'],
            ['FORMAT_MAX_LENGTH', 18, 'CODIGO_CONVENIO'],
            ['FORMAT_INVALID_VALUE', 20, 'ID_FUENTE_INTERNACIONAL'],
            // "1.5" además supera la longitud ORIGINAL de la fuente (numérico (2)): se conserva esa validación.
            ['FORMAT_MAX_LENGTH', 20, 'ID_FUENTE_INTERNACIONAL'],
            ['FORMAT_INVALID_VALUE', 21, 'ID_FUENTE_INTERNACIONAL'],
            ['FORMAT_MAX_LENGTH', 22, 'ID_PAIS_FINANCIADOR'],
            ['PERIODO_ANIO_NO_ENTERO', 23, 'AÑO'],
            ['FORMAT_INVALID_VALUE', 24, 'ID_FUENTE_INTERNACIONAL'],
        ]), $this->errores($resultado));
    }

    public static function fuentes(): array
    {
        $casos = [];

        foreach (['1', '2', '3', '4', '5', '6', '7', '8'] as $fuente) {
            $casos["fuente {$fuente}"] = [$fuente];
        }

        return $casos;
    }

    #[DataProvider('fuentes')]
    public function test_cada_fuente_valida_exige_pais_y_valor_en_su_fila(string $fuente): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2620];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        $filas = [
            ['ID_FUENTE_INTERNACIONAL' => $fuente, 'ID_PAIS_FINANCIADOR' => '170', 'VALOR_FINANCIACION_INTERNAC' => '1000'], // 2
            ['ID_FUENTE_INTERNACIONAL' => $fuente, 'VALOR_FINANCIACION_INTERNAC' => '1000'],                                 // 3
            ['ID_FUENTE_INTERNACIONAL' => $fuente, 'ID_PAIS_FINANCIADOR' => '170'],                                         // 4
            ['ID_FUENTE_INTERNACIONAL' => $fuente],                                                                         // 5
            [],                                                                                                              // 6 sin fuente
        ];

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => $filas]));

        self::assertSame($this->esperados($hoja, [
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 3, 'ID_PAIS_FINANCIADOR'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 4, 'VALOR_FINANCIACION_INTERNAC'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 5, 'ID_PAIS_FINANCIADOR'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 5, 'VALOR_FINANCIACION_INTERNAC'],
        ]), $this->errores($resultado));
    }

    public function test_sin_modulo_las_movilidades_conservan_el_comportamiento_original(): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2621];
        $definicion = $this->definicion($slug, $nombre, $archivo, null);

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => [
            ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => ''],
        ]]));

        // Sin contexto de módulo no se aplican las reglas 02/03: se conservan los errores originales.
        self::assertSame($this->esperados($hoja, [
            ['COMPLETENESS_REQUIRED_EMPTY', 2, 'CODIGO_CONVENIO'],
            ['COMPLETENESS_REQUIRED_EMPTY', 2, 'ID_PAIS_FINANCIADOR'],
            ['COMPLETENESS_REQUIRED_EMPTY', 2, 'VALOR_FINANCIACION_INTERNAC'],
        ]), $this->errores($resultado));
    }

    // ===================== Hojas fuera de alcance: comportamiento original =====================

    public function test_convenios_internacionales_conserva_la_obligatoriedad_de_codigo_convenio(): void
    {
        $definicion = $this->definicion('convenios int', 'Convenios internacionales', '4303f7437d0a64373d932de66c9c08fe.xlsx', 'internacionalizacion');

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'CONVENIOS_INTERNACIONALES' => [['CODIGO_CONVENIO' => '']],
        ]));

        self::assertContains('COMPLETENESS_REQUIRED_EMPTY|CONVENIOS_INTERNACIONALES|2|CODIGO_CONVENIO', $this->errores($resultado));
        self::assertArrayNotHasKey('required_when', $this->columnasHoja($definicion, 'CONVENIOS_INTERNACIONALES')['CODIGO_CONVENIO']);
    }

    public function test_hoja_de_fuente_internacional_de_investigacion_sin_el_conjunto_completo_conserva_sus_reglas(): void
    {
        $definicion = $this->definicion('proyectos de investigación', 'Proyectos de investigación', 'b8af766fc077ef008d639875cf5811d4.xlsx', 'investigacion');
        $columnas = $this->columnasHoja($definicion, 'PROY_INVEST_FTE_INTERNACIONAL');

        self::assertArrayNotHasKey('VALOR_FINANCIACION_INTERNAC', $columnas);
        self::assertTrue($columnas['ID_FUENTE_INTERNACIONAL']['required']);
        // Sprint 6.4 (D-6.4-7): dominio documentado del disparador (lista de R03); R03 sigue sin aplicarse.
        self::assertSame(\Servicio\Prevalidacion\ReglasNegocioDefinicion::FUENTES_VALIDAS, $columnas['ID_FUENTE_INTERNACIONAL']['allowed_values']);
        self::assertArrayNotHasKey('required_when', $columnas['ID_FUENTE_INTERNACIONAL']);

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'PROY_INVEST_FTE_INTERNACIONAL' => [[]],
        ]));

        self::assertContains('COMPLETENESS_REQUIRED_EMPTY|PROY_INVEST_FTE_INTERNACIONAL|2|ID_FUENTE_INTERNACIONAL', $this->errores($resultado));
        // Sprint 6.3: ID_PAIS_FINANCIADOR es obligatorio para fuente internacional (catálogo
        // documental, misma lista que R03). R03 sigue sin aplicarse en esta hoja (sin allowed_values).
        self::assertSame('A', $columnas['ID_PAIS_FINANCIADOR']['condicional_documental']);
        self::assertSame('ID_FUENTE_INTERNACIONAL', $columnas['ID_PAIS_FINANCIADOR']['required_when']['column']);
        self::assertNotContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|PROY_INVEST_FTE_INTERNACIONAL|2|ID_PAIS_FINANCIADOR', $this->errores($resultado), 'Fuente vacía: sin error derivado.');

        $conFuente = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'PROY_INVEST_FTE_INTERNACIONAL' => [['ID_FUENTE_INTERNACIONAL' => '3', 'ID_PAIS_FINANCIADOR' => '']],
        ]));
        self::assertContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|PROY_INVEST_FTE_INTERNACIONAL|2|ID_PAIS_FINANCIADOR', $this->errores($conFuente));
    }

    public function test_bienestar_con_encabezado_alternativo_conserva_el_comportamiento_original(): void
    {
        $definicion = $this->definicion('actividad de bienestar', 'Actividad de bienestar', '06355b1b9fbd25fb108563a3d7b00b8d.xlsx', 'bienestar');
        $columnas = $this->columnasHoja($definicion, 'ACTIVIDAD_BIENESTAR');

        // R03 sigue sin aplicarse: sin allowed_values en los dependientes y sin condición en la fuente.
        foreach (['ID_PAIS_FINANCIADOR', 'VLR_FINANCIACION_INTERNACIONAL'] as $nombre) {
            self::assertArrayNotHasKey('allowed_values', $columnas[$nombre], $nombre);
        }
        // Sprint 6.4 (D-6.4-7): la fuente, disparador de condiciones aprobadas, recibe su dominio documentado.
        self::assertSame(\Servicio\Prevalidacion\ReglasNegocioDefinicion::FUENTES_VALIDAS, $columnas['ID_FUENTE_INTERNACIONAL']['allowed_values']);
        self::assertArrayNotHasKey('required_when', $columnas['ID_FUENTE_INTERNACIONAL']);

        // Sprint 6.3: PAIS y VLR internacionales son obligatorios para fuente internacional (catálogo documental).
        foreach (['ID_PAIS_FINANCIADOR', 'VLR_FINANCIACION_INTERNACIONAL'] as $nombre) {
            self::assertSame('ID_FUENTE_INTERNACIONAL', $columnas[$nombre]['required_when']['column'], $nombre);
        }

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, ['ACTIVIDAD_BIENESTAR' => [[]]]));

        // Sprint 6.6 (D-6.6-3): ID_FUENTE_INTERNACIONAL deja de ser obligatoria (nota autorreferente);
        // sin fuente no hay derivados.
        self::assertNotContains('COMPLETENESS_REQUIRED_EMPTY|ACTIVIDAD_BIENESTAR|2|ID_FUENTE_INTERNACIONAL', $this->errores($resultado));
        self::assertNotContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|ACTIVIDAD_BIENESTAR|2|ID_PAIS_FINANCIADOR', $this->errores($resultado));

        $conFuente = $this->prevalidar($definicion, $this->escribirCarga($definicion, ['ACTIVIDAD_BIENESTAR' => [['ID_FUENTE_INTERNACIONAL' => '2']]]));
        self::assertContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|ACTIVIDAD_BIENESTAR|2|ID_PAIS_FINANCIADOR', $this->errores($conFuente));
        self::assertContains('COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|ACTIVIDAD_BIENESTAR|2|VLR_FINANCIACION_INTERNACIONAL', $this->errores($conFuente));
    }

    // ===================== Equivalencia verificada (D8): Consultoría, varias hojas =====================

    public function test_consultoria_aplica_la_equivalencia_vlr_y_no_afecta_su_segunda_hoja(): void
    {
        $definicion = $this->definicion('consultoría', 'Consultoría', '57488e6bcd1417192ceef9cd9e94df03.xlsx', 'extension');

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            // CODIGO_CONSULTORIA es único en la hoja (CodigosUnicosPorPlantilla): un código distinto por fila.
            'CONSULTORIA' => [
                ['CODIGO_CONSULTORIA' => 'C1'],                                                               // 2 sin fuente: sin falsos errores
                ['CODIGO_CONSULTORIA' => 'C2', 'ID_FUENTE_INTERNACIONAL' => '5', 'ID_PAIS_FINANCIADOR' => '170'], // 3 falta valor
                null,                                                                                          // 4 vacía
                ['CODIGO_CONSULTORIA' => 'C3', 'ID_FUENTE_INTERNACIONAL' => '5', 'ID_PAIS_FINANCIADOR' => '170', 'VLR_FINANCIACION_INTERNACIONAL' => '1'], // 5
                ['CODIGO_CONSULTORIA' => 'C4', 'ID_FUENTE_INTERNACIONAL' => 'X'],                             // 6 inválida
            ],
            'CONSULTORIA_REC_HUMANO' => [[]],
        ]));

        self::assertSame([
            'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY|CONSULTORIA|3|VLR_FINANCIACION_INTERNACIONAL',
            'FORMAT_INVALID_VALUE|CONSULTORIA|6|ID_FUENTE_INTERNACIONAL',
        ], $this->errores($resultado));
    }

    // ===================== Regla 01 en plantillas reales =====================

    public function test_exclusion_historica_no_compara_con_el_periodo_pero_conserva_las_demas_reglas(): void
    {
        $definicion = $this->definicion('derechos pecuniarios hasta 2017', 'Derechos pecuniarios hasta 2017', '5020167517b7b77be402c67d5da1d194.xlsx', 'derechos-pecuniarios');
        $columnas = $this->columnasHoja($definicion, 'DERECHOS_PECUNIARIOS');

        self::assertArrayNotHasKey('periodo_ref', $columnas['AÑO']);

        // Sprint 4, regla 04: el espacio en '2015 ' ya no es error (antes,
        // FORMAT_UNNECESSARY_SPACES). Las demás reglas siguen: longitud máxima.
        $conLongitud = array_values(array_filter($columnas, static fn ($c) => isset($c['max_length']) && $c['name'] !== 'AÑO'))[0];
        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'DERECHOS_PECUNIARIOS' => [['AÑO' => '2015'], ['AÑO' => '2015 '], [$conLongitud['name'] => str_repeat('9', $conLongitud['max_length'] + 1)]],
        ]));

        self::assertSame(["FORMAT_MAX_LENGTH|DERECHOS_PECUNIARIOS|4|{$conLongitud['name']}"], $this->errores($resultado));
    }

    public function test_plantilla_financiera_anual_solo_con_anio_valida_el_anio(): void
    {
        $definicion = $this->definicion('balance general y estado de resultado', 'Balance general y estado de resultado', '2de9b2dc98bbb4a69827e1732070da94.xlsx', 'financiero');
        $columnas = $this->columnasHoja($definicion, 'SITUACION_FINANCIERA_Y_ERI');

        self::assertSame('anio', $columnas['AÑO']['periodo_ref']);
        self::assertArrayNotHasKey('SEMESTRE', $columnas);

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'SITUACION_FINANCIERA_Y_ERI' => [['AÑO' => '2026'], ['AÑO' => '2025'], ['AÑO' => '']],
        ]));

        self::assertSame([
            'COMPLETENESS_REQUIRED_EMPTY|SITUACION_FINANCIERA_Y_ERI|4|AÑO',
            'PERIODO_ANIO_NO_CORRESPONDE|SITUACION_FINANCIERA_Y_ERI|3|AÑO',
        ], $this->errores($resultado));
    }

    public function test_plantilla_complementaria_sin_slug_valida_el_periodo(): void
    {
        $definicion = $this->definicion(null, 'Flujo efectivo', '55fe99572f6a5ced39beb174a558a078.xlsx', 'financiero');

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [
            'FLUJO_EFECTIVO' => [['AÑO' => '2026'], ['AÑO' => '2,026']],
        ]));

        // "2,026" incumple dos reglas distintas: la longitud ORIGINAL del campo (numérico (4)) y la
        // representación entera de la regla de periodo. Son causas diferentes; no hay comparación.
        self::assertSame([
            'FORMAT_MAX_LENGTH|FLUJO_EFECTIVO|3|AÑO',
            'PERIODO_ANIO_NO_ENTERO|FLUJO_EFECTIVO|3|AÑO',
        ], $this->errores($resultado));
    }

    /**
     * Curadas `relacion` (periodo_ref propio) e `inscritos` (periodo_ref
     * añadido por el enriquecedor): con el motor real, un mismo valor nunca
     * produce dos errores por una única causa en AÑO/SEMESTRE.
     */
    public function test_curadas_relacion_e_inscritos_sin_errores_duplicados_de_periodo(): void
    {
        $controlador = new PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke($controlador, ['periodo_anio' => 2026, 'periodo_semestre' => 1]);

        foreach (['relacion' => 'INSCRITO', 'inscritos' => 'ACTUALIZAR_DOCUMENTO_INSCRITO'] as $slug => $hoja) {
            $definicion = DefinicionesPorPlantilla::resolverParaPrevalidar($slug, $slug, null, 'estudiantil')['definicion'];
            $datos = [$hoja => [
                0 => ['AÑO' => '2026.00', 'SEMESTRE' => '1'],
                1 => ['AÑO' => '2025', 'SEMESTRE' => '2'],
                2 => ['AÑO' => '2026', 'SEMESTRE' => '3'],
                3 => ['AÑO' => '2026', 'SEMESTRE' => '01'],
                4 => ['AÑO' => '2026', 'SEMESTRE' => '1'],
            ]];

            $errores = array_values(array_filter(
                $this->errores($motor->validate($datos, $definicion)),
                static fn (string $e) => str_contains($e, '|AÑO') || str_contains($e, '|SEMESTRE')
            ));

            self::assertSame([
                "FORMAT_INVALID_TYPE|{$hoja}|2|AÑO",
                "FORMAT_INVALID_TYPE|{$hoja}|5|SEMESTRE",
                "PERIODO_ANIO_NO_CORRESPONDE|{$hoja}|3|AÑO",
                "PERIODO_SEMESTRE_INVALIDO|{$hoja}|4|SEMESTRE",
                "PERIODO_SEMESTRE_NO_CORRESPONDE|{$hoja}|3|SEMESTRE",
            ], $errores, $slug);
        }
    }

    public function test_campos_opcionales_de_periodo_vacios_no_generan_error(): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2619];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        self::assertFalse($this->columnasHoja($definicion, $hoja)['AÑO']['required']);

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => [['AÑO' => '', 'SEMESTRE' => '']]]));

        self::assertSame([], $this->errores($resultado));
    }

    public function test_motor_sin_contexto_de_periodo_no_omite_la_regla_en_silencio(): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2619];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => [[], []]]), []);

        self::assertSame([
            "PERIODO_CONTEXTO_NO_DISPONIBLE|{$hoja}|-|AÑO",
            "PERIODO_CONTEXTO_NO_DISPONIBLE|{$hoja}|-|SEMESTRE",
        ], $this->errores($resultado));
    }

    // ===================== Contexto real de la carga (BD aislada) =====================

    private function conectar(): \PDO
    {
        if (!in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere pdo_mysql.');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        if ($this->pdo->query('SELECT DATABASE()')->fetchColumn() !== 'snies_mvc_test') {
            self::markTestSkipped('Esta prueba solo se ejecuta contra la base aislada snies_mvc_test.');
        }

        return $this->pdo;
    }

    private function idUnico(\PDO $pdo, string $sql, array $parametros = []): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            self::markTestSkipped("Faltan datos base en la BD aislada: {$sql}");
        }

        return (int) $id;
    }

    public function test_carga_historica_con_periodo_inactivo_se_valida_contra_su_propio_periodo_y_modulo(): void
    {
        $pdo = $this->conectar();

        $versionId = $this->idUnico($pdo, 'SELECT id FROM plantilla_versiones WHERE plantilla_id = 2620 ORDER BY id LIMIT 1');
        $periodoId = $this->idUnico($pdo, 'SELECT id FROM periodos WHERE activo = 0 AND anio = 2026 AND semestre = 2');
        $userId = $this->idUnico($pdo, 'SELECT id FROM users WHERE email = :e', ['e' => 'admin@snies.local']);
        $institucionId = $this->idUnico($pdo, 'SELECT id FROM instituciones ORDER BY id LIMIT 1');
        $dependenciaId = $this->idUnico($pdo, 'SELECT id FROM dependencias ORDER BY id LIMIT 1');
        $estadoId = $this->idUnico($pdo, "SELECT id FROM estados WHERE nombre = 'Pendiente'");

        $pdo->prepare(
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES (:v, :p, :u, :i, :d, :e, :n, :a, :m, 1, :h)'
        )->execute([
            'v' => $versionId, 'p' => $periodoId, 'u' => $userId, 'i' => $institucionId, 'd' => $dependenciaId,
            'e' => $estadoId, 'n' => 'phpunit_sprint3b.xlsx', 'a' => 'phpunit_sprint3b_inexistente.xlsx',
            'm' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'h' => str_repeat('0', 64),
        ]);
        $cargaId = (int) $pdo->lastInsertId();
        $this->cargasCreadas[] = $cargaId;

        $carga = (new CargaService())->encontrarConDetalle($cargaId);

        self::assertNotNull($carga, 'El JOIN con modulos no debe excluir la carga.');
        self::assertSame('internacionalizacion', $carga['modulo_slug']);
        self::assertSame('movilidad de estudiantes del exterior hacia Colombia', $carga['plantilla_slug']);
        self::assertSame([2026, 2], [(int) $carga['periodo_anio'], (int) $carga['periodo_semestre']]);

        [, $nombre, $archivo, $hoja] = self::MOVILIDADES[2620];
        $definicion = $this->definicion($carga['plantilla_slug'], $nombre, $archivo, $carga['modulo_slug']);

        $resultado = $this->prevalidar($definicion, $this->escribirCarga($definicion, [$hoja => [
            ['SEMESTRE' => '1'],
            ['SEMESTRE' => '2', 'MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => ''],
        ]]), $carga);

        self::assertSame(["PERIODO_SEMESTRE_NO_CORRESPONDE|{$hoja}|2|SEMESTRE"], $this->errores($resultado));
    }

    // ===================== Sprint 3D: coordenadas físicas y resaltado real =====================

    /** Detalles con la misma forma que `PrevalidationResultService::guardarDetalles()`/`detalles()`. */
    private function comoDetalles(PrevalidationResult $resultado): array
    {
        return array_map(static fn ($e) => [
            'tipo' => 'error', 'codigo' => $e->code, 'categoria' => $e->category, 'hoja' => $e->sheet,
            'fila' => $e->row, 'celda' => $e->cell, 'columna' => $e->column, 'campo' => $e->column,
            'mensaje' => $e->message, 'valor_actual' => $e->value === null ? null : (string) $e->value,
        ], $resultado->errors());
    }

    /** Letra real del encabezado leyendo la fila 1 del archivo físico (evidencia independiente del mapa). */
    private function letraReal(string $ruta, string $hoja, string $encabezado): string
    {
        foreach (IOFactory::load($ruta)->getSheetByName($hoja)->getRowIterator(1, 1) as $fila) {
            foreach ($fila->getCellIterator() as $celda) {
                if ($celda->getValue() === $encabezado) {
                    return $celda->getColumn();
                }
            }
        }

        self::fail("Encabezado {$encabezado} no encontrado en {$hoja}.");
    }

    private function estaResaltada(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $hoja, string $celda): bool
    {
        $relleno = $hoja->getStyle($celda)->getFill();

        return $relleno->getFillType() === Fill::FILL_SOLID && $relleno->getStartColor()->getRGB() === 'FFC7CE';
    }

    /** Celda inmediatamente a la izquierda (la que señalaba el cálculo desplazado anterior); null en la columna A. */
    private function celdaIzquierda(string $celda): ?string
    {
        preg_match('/^([A-Z]+)(\d+)$/', $celda, $m);
        $indice = 0;

        foreach (str_split($m[1]) as $letra) {
            $indice = $indice * 26 + (ord($letra) - 64);
        }

        return $indice <= 1 ? null : MapaColumnas::letraColumna($indice - 2) . $m[2];
    }

    public function test_errores_de_las_tres_reglas_resaltan_la_celda_fisica_real_con_encabezados_vacios(): void
    {
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2621];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        $filas = [
            ['AÑO' => '2025'],                                                                   // 2
            ['SEMESTRE' => '3'],                                                                 // 3
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => ''],                          // 4
            ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => 'CONV001'],                   // 5
            ['ID_FUENTE_INTERNACIONAL' => '3', 'VALOR_FINANCIACION_INTERNAC' => '1'],            // 6
            ['ID_FUENTE_INTERNACIONAL' => '3', 'ID_PAIS_FINANCIADOR' => '170'],                  // 7
            ['AÑO' => '2026.00'],                                                                // 8
            ['SEMESTRE' => '2'],                                                                 // 9
            ['MOVILIDAD_POR_CONVENIO' => 'X'],                                                   // 10
        ];
        // Columnas físicas sin encabezado antes de SEMESTRE, CODIGO_CONVENIO e ID_PAIS_FINANCIADOR.
        $ruta = $this->escribirCarga($definicion, [$hoja => $filas], false, ['SEMESTRE', 'CODIGO_CONVENIO', 'ID_PAIS_FINANCIADOR']);
        $resultado = $this->prevalidar($definicion, $ruta);

        $obtenidos = array_map(static fn ($e) => [$e->code, $e->column, $e->cell], $resultado->errors());
        $esperados = [
            ['PERIODO_ANIO_NO_CORRESPONDE', 'AÑO', 'A2'],
            ['PERIODO_SEMESTRE_INVALIDO', 'SEMESTRE', 'C3'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'CODIGO_CONVENIO', 'L4'],
            ['CONSISTENCY_CONDITIONAL_MUST_BE_EMPTY', 'CODIGO_CONVENIO', 'L5'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'ID_PAIS_FINANCIADOR', 'Q6'],
            ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'VALOR_FINANCIACION_INTERNAC', 'R7'],
            ['PERIODO_ANIO_NO_ENTERO', 'AÑO', 'A8'],
            ['PERIODO_SEMESTRE_NO_CORRESPONDE', 'SEMESTRE', 'C9'],
            ['FORMAT_INVALID_VALUE', 'MOVILIDAD_POR_CONVENIO', 'J10'],
        ];
        $orden = static function (array $a, array $b): int {
            return [(int) substr($a[2], strspn($a[2], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')), $a[0]] <=> [(int) substr($b[2], strspn($b[2], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')), $b[0]];
        };
        usort($obtenidos, $orden);
        usort($esperados, $orden);
        self::assertSame($esperados, $obtenidos);

        // Evidencia independiente: la letra coincide con la del encabezado real del archivo.
        foreach ($resultado->errors() as $error) {
            self::assertSame($this->letraReal($ruta, $hoja, $error->column) . $error->row, $error->cell, $error->code);
        }

        // Flujo de anotación existente, sin cambios, sobre una copia en el directorio temporal.
        $destino = sys_get_temp_dir() . '/snies_phpunit_sprint3d_anotado_' . uniqid('', true) . '.xlsx';
        $this->archivos[] = $destino;
        (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($resultado), $destino);

        $original = IOFactory::load($ruta)->getSheetByName($hoja);
        $anotado = IOFactory::load($destino);
        $hojaAnotada = $anotado->getSheetByName($hoja);

        foreach ($resultado->errors() as $error) {
            self::assertTrue($this->estaResaltada($hojaAnotada, $error->cell), "Debe resaltarse {$error->cell}");
            $izquierda = $this->celdaIzquierda($error->cell);

            if ($izquierda !== null) {
                self::assertFalse($this->estaResaltada($hojaAnotada, $izquierda), "La celda contigua {$izquierda} no debe resaltarse.");
            }
            self::assertSame($error->message, $hojaAnotada->getComment($error->cell)->getText()->getPlainText());
        }

        // Contenido original intacto en todas las celdas de la hoja.
        self::assertSame($original->toArray(null, false, false, true), $hojaAnotada->toArray(null, false, false, true));

        // Hoja "Errores": cada error con su código y celda.
        $filasErrores = array_slice($anotado->getSheetByName('Errores')->toArray(null, false, false, false), 1);
        $pares = array_map(static fn ($f) => $f[1] . '|' . $f[5], $filasErrores);
        foreach ($resultado->errors() as $error) {
            self::assertContains($error->code . '|' . $error->cell, $pares);
        }
    }

    /** Ruta "relativa a base_path()" de un archivo del directorio temporal (FileStorageService usa base_path()). */
    private function rutaDesdeBase(string $absoluta): string
    {
        $profundidad = count(explode('/', trim(base_path(), '/')));
        $relativa = str_repeat('../', $profundidad) . ltrim((string) realpath($absoluta), '/');
        self::assertTrue(is_file(base_path($relativa)));

        return $relativa;
    }

    /**
     * Recorrido HTTP real de `PrevalidacionController::ejecutar()` en un
     * subproceso (BD aislada heredada): confirma que el controlador pasa el
     * módulo (las reglas 02/03 solo se aplican con él), construye el mapa
     * de columnas y persiste las coordenadas reales, y que el anotador
     * resalta esas celdas. Archivo de carga y script del subproceso en el
     * directorio temporal del sistema: no se escribe en `storage/`.
     */
    public function test_ejecutar_real_aplica_la_obligatoriedad_condicional_con_coordenadas_persistidas(): void
    {
        $pdo = $this->conectar();
        [$slug, $nombre, $archivo, $hoja] = self::MOVILIDADES[2621];
        $definicion = $this->definicion($slug, $nombre, $archivo, 'internacionalizacion');

        $marca = 'phpunit_sprint3d_' . bin2hex(random_bytes(4));
        $this->marcasMensaje[] = $marca;

        // Versión temporal (inactiva) de la plantilla real 2621 apuntando, solo para LECTURA, al Excel oficial local.
        $pdo->prepare(
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (2621, :v, :n, :a, 0)"
        )->execute(['v' => 'p3d-' . substr($marca, -8), 'n' => $marca . '.xlsx', 'a' => 'storage/templates/' . $archivo]);
        $versionId = (int) $pdo->lastInsertId();
        $this->versionesCreadas[] = $versionId;

        $ruta = $this->escribirCarga($definicion, [$hoja => [
            ['MOVILIDAD_POR_CONVENIO' => 'S', 'CODIGO_CONVENIO' => ''],                           // 2 -> error condicional
            ['MOVILIDAD_POR_CONVENIO' => 'N', 'CODIGO_CONVENIO' => ''],                           // 3 -> correcto
            ['ID_FUENTE_INTERNACIONAL' => '5', 'VALOR_FINANCIACION_INTERNAC' => '10'],            // 4 -> error condicional
            [],                                                                                    // 5 -> correcto (sin fuente)
        ]], false, ['CODIGO_CONVENIO', 'ID_PAIS_FINANCIADOR']);

        $periodoId = $this->idUnico($pdo, 'SELECT id FROM periodos WHERE anio = 2026 AND semestre = 1');
        $userId = $this->idUnico($pdo, 'SELECT id FROM users WHERE email = :e', ['e' => 'admin@snies.local']);
        $pdo->prepare(
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES (:v, :p, :u, :i, :d, :e, :n, :a, :m, :t, :h)'
        )->execute([
            'v' => $versionId, 'p' => $periodoId, 'u' => $userId,
            'i' => $this->idUnico($pdo, 'SELECT id FROM instituciones ORDER BY id LIMIT 1'),
            'd' => $this->idUnico($pdo, 'SELECT id FROM dependencias ORDER BY id LIMIT 1'),
            'e' => $this->idUnico($pdo, "SELECT id FROM estados WHERE nombre = 'Pendiente'"),
            'n' => $marca . '.xlsx', 'a' => $this->rutaDesdeBase($ruta),
            'm' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            't' => (int) filesize($ruta), 'h' => hash_file('sha256', $ruta),
        ]);
        $cargaId = (int) $pdo->lastInsertId();
        $this->cargasCreadas[] = $cargaId;

        $token = 'subprocess-' . bin2hex(random_bytes(4));
        $script = sys_get_temp_dir() . '/' . $marca . '_subproceso.php';
        $this->archivos[] = $script;
        file_put_contents($script, '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . 'if (getenv("DB_DATABASE") !== "snies_mvc_test") { fwrite(STDERR, "BD no aislada"); exit(3); }' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];' . "\n"
            . '(new \Controlador\PrevalidacionController())->ejecutar(' . var_export((string) $cargaId, true) . ');' . "\n");

        try {
            $this->sembrarMaestroDesdeArchivo($ruta);
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $salida, $codigo);
        } finally {
            $this->limpiarMaestroDePrueba();
        }
        self::assertSame(0, $codigo, 'El subproceso debió terminar sin errores: ' . implode("\n", $salida));

        $stmt = $pdo->prepare('SELECT id, estado, total_errores FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $stmt->execute(['id' => $cargaId]);
        $prevalidacion = $stmt->fetch(\PDO::FETCH_ASSOC);

        self::assertNotFalse($prevalidacion, 'Debió crearse la prevalidación real.');
        self::assertSame('COMPLETADA', $prevalidacion['estado']);

        $detalles = (new PrevalidationResultService())->detalles((int) $prevalidacion['id']);
        $errores = array_values(array_filter($detalles, static fn ($d) => $d['tipo'] === 'error'));
        // Columnas físicas: J y O sin encabezado -> CODIGO_CONVENIO en K, ID_PAIS_FINANCIADOR en P.
        self::assertSame(
            [
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', $hoja, 2, 'K2', 'CODIGO_CONVENIO'],
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', $hoja, 4, 'P4', 'ID_PAIS_FINANCIADOR'],
            ],
            array_map(static fn ($d) => [$d['codigo'], $d['hoja'], (int) $d['fila'], $d['celda'], $d['columna']], $errores),
            'Con el módulo transmitido no aparecen los falsos errores originales (fila 3 con N, filas sin fuente).'
        );
        self::assertSame(2, (int) $prevalidacion['total_errores']);
        // Sprint 6.1: la hoja está en el piloto de periodo abierto (manual 9.1): una advertencia general, sin coordenadas.
        self::assertSame(
            [['advertencia', 'ADV_PERIODO_ABIERTO_HECAA', $hoja, null, null]],
            array_values(array_map(static fn ($d) => [$d['tipo'], $d['codigo'], $d['hoja'], $d['fila'], $d['celda']], array_filter($detalles, static fn ($d) => $d['tipo'] !== 'error')))
        );

        $estado = $pdo->prepare('SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = :id');
        $estado->execute(['id' => $cargaId]);
        self::assertSame('Con errores', $estado->fetchColumn());

        // Resaltado real a partir de los detalles PERSISTIDOS.
        $destino = sys_get_temp_dir() . '/' . $marca . '_anotado.xlsx';
        $this->archivos[] = $destino;
        (new ExcelAnnotator())->anotar($ruta, $detalles, $destino);
        $hojaAnotada = IOFactory::load($destino)->getSheetByName($hoja);

        self::assertTrue($this->estaResaltada($hojaAnotada, 'K2'));
        self::assertTrue($this->estaResaltada($hojaAnotada, 'P4'));
        self::assertFalse($this->estaResaltada($hojaAnotada, 'J2'), 'Columna sin encabezado contigua: no se resalta.');
        self::assertFalse($this->estaResaltada($hojaAnotada, 'O4'));
        self::assertSame('NO_ES_DATO', $hojaAnotada->getCell('J2')->getValue(), 'Contenido original conservado.');
    }

    public function test_el_catalogo_aislado_confirma_modulo_y_slug_de_las_plantillas_usadas(): void
    {
        $pdo = $this->conectar();
        $stmt = $pdo->prepare('SELECT p.slug, m.slug FROM plantillas p JOIN modulos m ON m.id = p.modulo_id WHERE p.id = :id');

        foreach (self::MOVILIDADES as $id => [$slug]) {
            $stmt->execute(['id' => $id]);
            self::assertSame([$slug, 'internacionalizacion'], $stmt->fetch(\PDO::FETCH_NUM), "Plantilla {$id}");
        }

        foreach ([2638 => ['consultoría', 'extension'], 2636 => ['actividad de bienestar', 'bienestar'],
            2617 => ['convenios int', 'internacionalizacion'], 2629 => ['proyectos de investigación', 'investigacion'],
            2634 => ['derechos pecuniarios hasta 2017', 'derechos-pecuniarios'],
            2631 => ['balance general y estado de resultado', 'financiero'], 900631 => [null, 'financiero']] as $id => $esperado) {
            $stmt->execute(['id' => $id]);
            self::assertSame($esperado, $stmt->fetch(\PDO::FETCH_NUM), "Plantilla {$id}");
        }
    }
}
