<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\AdvertenciasDocumentales;
use Servicio\Prevalidacion\ObligatoriedadDocumental;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\AdvertenciaDocumentalValidator;

/**
 * Sprint 6.5 (6B-5) — advertencias de contexto externo de las columnas B.
 * Oráculos literales (reglas, hojas, columnas y conteos escritos aquí).
 */
class AdvertenciasContextoExternoTest extends TestCase
{
    use LibroOficialTrait;

    /** Reglas => [plantilla => [hoja, columnas]] esperadas. */
    private const ESPERADAS = [
        'ADV_DATO_EN_PARTICIPANTE' => [
            1333 => ['GRADUADO', ['EMAIL_PERSONAL', 'TELEFONO_CONTACTO']],
            1337 => ['MATRICULADO', ['FECHA_NACIMIENTO', 'ID_MUNICIPIO_NACIMIENTO', 'ID_PAIS_NACIMIENTO']],
            2196 => ['AUTORIDAD', ['DIRECCION', 'EMAIL']],
            2199 => ['DOCENTE_UNIVERSIDAD_PUBLICA', ['EMAIL_INSTITUCIONAL', 'FECHA_NACIMIENTO', 'ID_MUNICIPIO_NACIMIENTO', 'ID_PAIS_NACIMIENTO']],
        ],
        'ADV_PROGRAMA_PREGRADO' => [
            1330 => ['ESTUDIANTE_PRIMER_CURSO', ['COD_PRUEBA_SABER_11', 'FECHA_PRUEBA_SABER_11']],
            1333 => ['GRADUADO', ['FECHA_SNP_SABER_PRO', 'SNP_SABER_PRO']],
            900627 => ['GRADUADO_MASIVO', ['FECHA_SNP_SABER_PRO']],
            900628 => ['PRIMER_CURSO_MASIVO', ['COD_PRUEBA_SABER_11', 'FECHA_PRUEBA_SABER_11']],
        ],
        'ADV_ROL_DEL_PARTICIPANTE' => [
            1022 => ['PARTICIPANTE', ['DIRECCION_INSTITUCIONAL', 'EMAIL_INSTITUCIONAL', 'EMAIL_PERSONAL', 'ID_PAIS', 'TELEFONO_CONTACTO']],
        ],
        'ADV_IES_PUBLICA_GENERACION_E' => [
            1327 => ['ADMITIDO', ['EMAIL_PERSONAL', 'FECHA_NACIMIENTO', 'TELEFONO_CONTACTO']],
        ],
        'ADV_IES_PUBLICA_DESDE_2019' => [
            1337 => ['MATRICULADO', ['EMAIL_PERSONAL', 'TELEFONO_CONTACTO', 'VALOR_NETO_MATRICULA']],
        ],
        'ADV_PAIS_NACIMIENTO_COLOMBIA' => [
            1022 => ['PARTICIPANTE', ['ID_MUNICIPIO']],
        ],
    ];

    /**
     * Sin advertencia: 3 trasladadas al 6.6 (D-6.5-5) y 4 con atribución cruzada del manual.
     * Sprint 6.6: 6 recuperan la obligatoriedad absoluta (D-6.6-1) e ID_PAIS_INSTITUCION_ESTUDIO
     * es condición local de clase A (D-6.6-2); ninguna recibe advertencia.
     */
    private const SIN_ADVERTENCIA = [
        [2199, 'DOCENTE_UNIVERSIDAD_PUBLICA', 'ID_PAIS_INSTITUCION_ESTUDIO'],
        [1333, 'GRADUADO', 'ID_MUNICIPIO'],
        [2620, 'MOV_ESTUD_HACIA_COLOMBIA', 'ID_PAIS_EXTRANJERO'],
        [1022, 'PARTICIPANTE', 'FECHA_NACIMIENTO'],
        [1327, 'ADMITIDO', 'ID_MUNICIPIO'],
        [1337, 'MATRICULADO', 'ID_MUNICIPIO'],
        [2196, 'AUTORIDAD', 'FECHA_INGRESO'],
    ];

    /** @var array<int, array<string, mixed>>|null */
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

    /** @return array<string, list<string>> id de regla => columnas, en una hoja */
    private function advertenciasDe(int $plantilla, string $hoja): array
    {
        $h = array_column($this->definiciones()[$plantilla]['sheets'], null, 'name')[$hoja];
        $out = [];
        foreach ($h[AdvertenciasDocumentales::CLAVE_HOJA] ?? [] as $a) {
            $columnas = $a['columnas'];
            sort($columnas);
            $out[$a['id']] = $columnas;
        }

        return $out;
    }

    // ===================== Catálogo y definiciones =====================

    public function test_seis_reglas_y_treinta_columnas_en_las_57_definiciones(): void
    {
        $reglas = 0;
        $columnas = 0;

        foreach (self::ESPERADAS as $id => $porPlantilla) {
            foreach ($porPlantilla as $plantilla => [$hoja, $esperadas]) {
                self::assertSame($esperadas, $this->advertenciasDe($plantilla, $hoja)[$id] ?? null, "{$plantilla} {$hoja} {$id}");
                $reglas++;
                $columnas += count($esperadas);
            }
        }

        self::assertSame(12, $reglas, 'Advertencias de hoja.');
        self::assertSame(30, $columnas, 'Columnas cubiertas.');

        // Ninguna otra hoja recibe advertencias de contexto externo.
        $total = 0;
        foreach ($this->definiciones() as $definicion) {
            foreach ($definicion['sheets'] as $hoja) {
                foreach ($hoja[AdvertenciasDocumentales::CLAVE_HOJA] ?? [] as $a) {
                    $total += ($a['contar'] ?? null) === AdvertenciasDocumentales::CONTAR_VACIAS ? 1 : 0;
                }
            }
        }
        self::assertSame(12, $total);
    }

    public function test_columnas_sin_advertencia_y_clase_c_sin_cambios(): void
    {
        foreach (self::SIN_ADVERTENCIA as [$plantilla, $hoja, $campo]) {
            $columna = array_column(array_column($this->definiciones()[$plantilla]['sheets'], null, 'name')[$hoja]['columns'], null, 'name')[$campo];
            self::assertArrayNotHasKey('advertencia_documental', $columna, "{$plantilla} {$campo}");
            self::assertNull(ObligatoriedadDocumental::para($hoja, $campo)['advertencia'] ?? null);
        }

        foreach ([2619 => 'MOV_DOCENTE_HACIA_EL_EXTERIOR', 2621 => 'MOV_ESTUD_HACIA_EL_EXTERIOR', 2623 => 'MOV_ADMITIVO_HACIA_EL_EXTERIOR'] as $plantilla => $hoja) {
            $columna = array_column(array_column($this->definiciones()[$plantilla]['sheets'], null, 'name')[$hoja]['columns'], null, 'name')['VALOR_FINANCIACION_NACIONAL'];
            self::assertSame('C', $columna['condicional_documental']);
            self::assertArrayNotHasKey('advertencia_documental', $columna, 'Q-01: sin advertencia en este sprint.');
            self::assertSame([], array_filter($this->advertenciasDe($plantilla, $hoja), static fn ($c) => in_array('VALOR_FINANCIACION_NACIONAL', $c, true)));
        }
    }

    public function test_participante_d_6_5_1(): void
    {
        $columnas = array_column(array_column($this->definiciones()[1022]['sheets'], null, 'name')['PARTICIPANTE']['columns'], null, 'name');

        foreach (['DIRECCION_INSTITUCIONAL', 'EMAIL_INSTITUCIONAL'] as $campo) {
            self::assertFalse($columnas[$campo]['required'], $campo);
            self::assertSame('B', $columnas[$campo]['condicional_documental']);
            self::assertSame('ADV_ROL_DEL_PARTICIPANTE', $columnas[$campo]['advertencia_documental']);
            self::assertSame(200, $columnas[$campo]['max_length']);
            self::assertSame('2.1 PARTICIPANTE, p. 19', ObligatoriedadDocumental::para('PARTICIPANTE', $campo)['fuente']);
        }
    }

    // ===================== Validador: conteo de registros con columnas vacías =====================

    private function validar(array $filas, array $extraRegla = []): PrevalidationResult
    {
        $definicion = ['sheets' => [[
            'name' => 'H',
            'columns' => [['name' => 'A'], ['name' => 'B'], ['name' => 'C']],
            AdvertenciasDocumentales::CLAVE_HOJA => [array_merge([
                'id' => 'ADV_X', 'categoria' => 'contexto_externo', 'contar' => AdvertenciasDocumentales::CONTAR_VACIAS,
                'columnas' => ['A', 'B'], 'mensaje' => 'Mensaje.', 'fuente' => 'Manual, p. 1',
            ], $extraRegla)],
        ]]];
        $resultado = new PrevalidationResult();
        (new AdvertenciaDocumentalValidator())->validate(['H' => $filas], $definicion, $resultado);

        return $resultado;
    }

    public function test_cuenta_registros_unicos_con_alguna_columna_vacia(): void
    {
        $resultado = $this->validar([
            ['A' => '', 'B' => null, 'C' => 'x'],     // ambas vacías: cuenta 1
            ['A' => '0', 'B' => 'x', 'C' => 'x'],     // 0 no es vacío: no cuenta
            ['A' => 'x', 'B' => "\u{00A0} ", 'C' => ''], // B solo espacios: cuenta
            ['A' => 'x', 'B' => 'x', 'C' => ''],      // C no es de la regla: no cuenta
        ]);

        self::assertCount(1, $resultado->warnings(), 'Una advertencia por hoja y regla.');
        self::assertSame(1, $resultado->totalWarnings(), 'El contador cuenta advertencias, no registros.');
        self::assertTrue($resultado->isValid());
        $w = $resultado->warnings()[0];
        self::assertSame('ADV_X', $w->code);
        self::assertSame('advertencia', $w->severity);
        self::assertNull($w->row);
        self::assertNull($w->cell);
        self::assertSame('A, B', $w->column);
        self::assertSame('Mensaje. Registros con alguna de estas columnas sin diligenciar: 2. Fuente: Manual, p. 1.', $w->message);
    }

    public function test_sin_registros_o_sin_vacias_no_hay_advertencia(): void
    {
        self::assertSame([], $this->validar([])->warnings());
        self::assertSame([], $this->validar([['A' => '1', 'B' => '0', 'C' => '']])->warnings());
        self::assertSame([], $this->validar([['C' => '']])->warnings(), 'Columnas ausentes de la fila: no se cuentan.');
    }

    public function test_modo_del_sprint_6_1_sin_cambios(): void
    {
        $resultado = $this->validar([['A' => '', 'B' => '', 'C' => 'x'], ['A' => 'x', 'B' => '', 'C' => 'x']], ['contar' => null]);

        self::assertCount(1, $resultado->warnings());
        self::assertStringContainsString('Registros de la hoja que dependen de esta comprobación: 1.', $resultado->warnings()[0]->message);
    }

    public function test_muchos_registros_una_sola_advertencia(): void
    {
        $filas = array_fill(0, 20000, ['A' => '', 'B' => 'x', 'C' => 'x']);
        $inicio = microtime(true);
        $resultado = $this->validar($filas);

        self::assertCount(1, $resultado->warnings());
        self::assertStringContainsString('sin diligenciar: 20000.', $resultado->warnings()[0]->message);
        self::assertLessThan(2.0, microtime(true) - $inicio, 'Un solo recorrido por hoja y regla.');
    }

    // ===================== Motor completo sobre plantillas reales =====================

    /** @return array{0: list<string>, 1: list<array{0: string, 1: string, 2: string}>} errores y [código, hoja, mensaje] de advertencias */
    private function prevalidar(int $plantilla, array $cambios): array
    {
        $definicion = $this->definiciones()[$plantilla];
        $libro = $this->libroValido($definicion);
        foreach ($cambios as $hoja => $filas) {
            $libro[$hoja]['f'] = array_map(fn (array $f) => $f + $libro[$hoja]['f'][0], $filas);
        }
        $ruta = $this->escribir($libro);
        $crudo = (new \Servicio\Prevalidacion\Excel\ExcelReader())->read($ruta);
        $controlador = new \Controlador\PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke(
            $controlador,
            ['periodo_anio' => 2026, 'periodo_semestre' => 1],
            \Servicio\Prevalidacion\Excel\MapaColumnas::desdeHojasCrudas($crudo),
            \Servicio\Prevalidacion\EstructuraOficialDefinicion::identidad($crudo)
        );
        $r = $this->validarConMaestroDePrueba($motor, (new \Servicio\Prevalidacion\Excel\ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion);

        return [$this->claves($r->errors()), array_map(static fn ($w) => [$w->code, $w->sheet, $w->message], $r->warnings())];
    }

    private static function codigos(array $advertencias): array
    {
        $c = array_map(static fn ($w) => "{$w[0]}|{$w[1]}", $advertencias);
        sort($c);

        return $c;
    }

    public function test_libros_validos_sin_advertencias_de_contexto(): void
    {
        foreach (array_keys($this->definiciones()) as $id) {
            [$errores, $advertencias] = $this->prevalidar($id, []);
            self::assertSame([], $errores, "{$id}");
            self::assertSame([], array_filter($advertencias, static fn ($w) => $w[0] !== 'ADV_PERIODO_ABIERTO_HECAA'), "{$id}: todo diligenciado");
        }
    }

    public function test_participante_varias_reglas_en_una_hoja_sin_errores(): void
    {
        [$errores, $advertencias] = $this->prevalidar(1022, ['PARTICIPANTE' => [
            ['EMAIL_PERSONAL' => '', 'DIRECCION_INSTITUCIONAL' => '', 'EMAIL_INSTITUCIONAL' => ''], // varias vacías: 1 registro
            ['ID_MUNICIPIO' => ''],
            [],
        ]]);

        self::assertSame([], $errores, 'Sin falsos positivos de Participante (D-6.5-1).');
        self::assertSame(['ADV_PAIS_NACIMIENTO_COLOMBIA|PARTICIPANTE', 'ADV_ROL_DEL_PARTICIPANTE|PARTICIPANTE'], self::codigos($advertencias));
        $rol = array_values(array_filter($advertencias, static fn ($w) => $w[0] === 'ADV_ROL_DEL_PARTICIPANTE'))[0][2];
        self::assertStringContainsString('sin diligenciar: 1.', $rol);
        self::assertStringContainsString('2.1 PARTICIPANTE, p. 19', $rol);
    }

    public function test_matriculados_dos_reglas_mas_periodo_y_errores_independientes(): void
    {
        [$errores, $advertencias] = $this->prevalidar(1337, ['MATRICULADO' => [
            ['EMAIL_PERSONAL' => '', 'FECHA_NACIMIENTO' => ''],
            ['TELEFONO_CONTACTO' => '', 'ID_PAIS_NACIMIENTO' => ''],
            ['ID_MUNICIPIO' => 'X'],
        ]]);

        self::assertSame(['FORMAT_INVALID_TYPE|MATRICULADO|4|ID_MUNICIPIO'], $errores, 'El tipo del 6.4 se conserva.');
        self::assertSame(
            ['ADV_DATO_EN_PARTICIPANTE|MATRICULADO', 'ADV_IES_PUBLICA_DESDE_2019|MATRICULADO'],
            array_values(array_filter(self::codigos($advertencias), static fn ($c) => !str_starts_with($c, 'ADV_PERIODO')))
        );
        foreach ($advertencias as $w) {
            if ($w[0] !== 'ADV_PERIODO_ABIERTO_HECAA') {
                self::assertStringContainsString('sin diligenciar: 2.', $w[2], $w[0]);
            }
        }
    }

    public function test_plantilla_sin_slug_recibe_su_advertencia(): void
    {
        [$errores, $advertencias] = $this->prevalidar(900628, ['PRIMER_CURSO_MASIVO' => [['COD_PRUEBA_SABER_11' => '']]]);

        self::assertSame([], $errores);
        self::assertSame(['ADV_PROGRAMA_PREGRADO|PRIMER_CURSO_MASIVO'], self::codigos($advertencias));
    }

    public function test_columnas_trasladadas_al_6_6_no_advierten(): void
    {
        [, $advertencias] = $this->prevalidar(2620, ['MOV_ESTUD_HACIA_COLOMBIA' => [['ID_PAIS_EXTRANJERO' => '']]]);
        self::assertSame([], array_filter($advertencias, static fn ($w) => $w[0] !== 'ADV_PERIODO_ABIERTO_HECAA'));

        [, $advertencias] = $this->prevalidar(2196, ['AUTORIDAD' => [['FECHA_INGRESO' => '']]]);
        self::assertSame([], array_filter($advertencias, static fn ($w) => $w[0] !== 'ADV_PERIODO_ABIERTO_HECAA'));
    }
}
