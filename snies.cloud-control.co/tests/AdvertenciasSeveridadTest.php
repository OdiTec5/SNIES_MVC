<?php

declare(strict_types=1);

namespace Tests;

use Controlador\PrevalidacionController;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\AdvertenciasDocumentales;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;
use Servicio\Prevalidacion\Validators\AdvertenciaDocumentalValidator;

/**
 * Sprint 6.1: severidades independientes y advertencia piloto
 * ADV_PERIODO_ABIERTO_HECAA (apertura oficial del periodo, solo verificable
 * en HECAA-SNIES). Excel oficiales y catálogo en solo lectura.
 */
class AdvertenciasSeveridadTest extends TestCase
{
    use LibroOficialTrait;

    private const ID = 'ADV_PERIODO_ABIERTO_HECAA';

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    private static function error(string $codigo = 'X'): ValidationError
    {
        return new ValidationError(code: $codigo, category: 'c', severity: 'error', message: 'e');
    }

    private static function aviso(string $codigo = 'W'): ValidationError
    {
        return new ValidationError(code: $codigo, category: 'c', severity: 'advertencia', message: 'w');
    }

    public function test_contadores_independientes_y_validez(): void
    {
        $casos = [
            'sin incidencias' => [0, 0, true],
            'una advertencia' => [0, 1, true],
            'varias advertencias' => [0, 7, true],
            'errores' => [2, 0, false],
            'mixto' => [3, 4, false],
        ];

        foreach ($casos as $nombre => [$e, $w, $valido]) {
            $r = new PrevalidationResult();
            for ($i = 0; $i < $e; $i++) { $r->addError(self::error()); }
            for ($i = 0; $i < $w; $i++) { $r->addWarning(self::aviso()); }

            self::assertSame([$e, $w, $valido], [$r->totalErrors(), $r->totalWarnings(), $r->isValid()], $nombre);
            self::assertSame($valido ? 'valid' : 'invalid', $r->toArray()['status'], $nombre);
        }
    }

    private static function hoja(string $nombre, bool $periodo = true): array
    {
        return ['name' => $nombre, 'columns' => [
            ['name' => 'AÑO'] + ($periodo ? ['periodo_ref' => 'anio'] : []),
            ['name' => 'SEMESTRE'] + ($periodo ? ['periodo_ref' => 'semestre'] : []),
            ['name' => 'CODIGO_PROYECTO'],
        ]];
    }

    private static function advertencias(array $definicion): array
    {
        $out = [];

        foreach ($definicion['sheets'] as $h) {
            foreach ($h[AdvertenciasDocumentales::CLAVE_HOJA] ?? [] as $a) {
                $out[] = $h['name'] . ':' . $a['id'];
            }
        }

        return $out;
    }

    public function test_el_catalogo_solo_aplica_a_hojas_verificadas_y_es_idempotente(): void
    {
        $def = ['sheets' => [self::hoja('PROYECTOS_INVESTIGACION'), self::hoja('PROY_INVEST_PRODUCTO'), self::hoja('OTRA')]];
        $una = AdvertenciasDocumentales::aplicar($def, 'investigacion', 'proyectos de investigación');

        // PROY_INVEST_PRODUCTO: su sección no documenta "periodo abierto"; OTRA no es oficial.
        self::assertSame(['PROYECTOS_INVESTIGACION:' . self::ID], self::advertencias($una));
        self::assertSame($una, AdvertenciasDocumentales::aplicar($una, 'investigacion', 'proyectos de investigación'), 'Idempotente.');

        $fuente = $una['sheets'][0][AdvertenciasDocumentales::CLAVE_HOJA][0];
        self::assertSame('Manual de Validaciones por Plantilla V.8.12 (dic. 2025), sección 12.6.1, p. 201', $fuente['fuente']);
        self::assertSame('El estado oficial de apertura del periodo de reporte deberá verificarse en HECAA-SNIES.', $fuente['mensaje']);

        self::assertSame([], self::advertencias(AdvertenciasDocumentales::aplicar(['sheets' => [self::hoja('PROYECTOS_INVESTIGACION', false)]], 'investigacion', 'proyectos de investigación')), 'Sin periodo_ref la regla local no está activa.');
        self::assertSame([], self::advertencias(AdvertenciasDocumentales::aplicar($def, 'extension', 'proyectos de investigación')), 'Otro módulo.');
        self::assertSame([], self::advertencias(AdvertenciasDocumentales::aplicar($def, 'investigacion', null)), 'Complementaria sin slug.');
        self::assertSame([], self::advertencias(AdvertenciasDocumentales::aplicar(['sheets' => [self::hoja('MATRICULADO')]], 'estudiantil', 'matriculados')), 'Correspondencia parcial: excluida.');
    }

    public function test_alcance_real_en_las_57_plantillas(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        $hojas = [];

        foreach (self::catalogo() as $id => $p) {
            if ($p['archivo'] === null) {
                continue;
            }

            foreach (self::advertencias($this->definicionOficial($p)) as $a) {
                // Sprint 6.5: solo la advertencia piloto (las de contexto externo se prueban aparte).
                if (str_ends_with($a, ':' . self::ID)) {
                    $hojas[] = "{$id}:{$a}";
                }
            }
        }

        self::assertCount(56, $hojas, 'Hojas con la advertencia piloto.');
        self::assertCount(26, array_unique(array_map(static fn ($h) => explode(':', $h)[0], $hojas)), 'Plantillas.');

        foreach (['1337:MATRICULADO', '1330:ESTUDIANTE_PRIMER_CURSO', '2622:MOV_ADMITIVO_HACIA_COLOMBIA', '2633:GASTOS_UNIVERSIDADES_V2', '900626:MATRICULADO_MASIVO', '2629:PROY_INVEST_PRODUCTO'] as $excluida) {
            self::assertNotContains($excluida . ':' . self::ID, $hojas, $excluida);
        }
    }

    private function emitir(array $definicion, array $datos): PrevalidationResult
    {
        $r = new PrevalidationResult();
        (new AdvertenciaDocumentalValidator())->validate($datos, $definicion, $r);

        return $r;
    }

    public function test_agrupacion_una_advertencia_por_hoja_y_regla(): void
    {
        $def = AdvertenciasDocumentales::aplicar(
            ['sheets' => [self::hoja('PROYECTOS_INVESTIGACION'), self::hoja('PROY_INVEST_CENTRO')]],
            'investigacion',
            'proyectos de investigación'
        );
        $fila = ['AÑO' => '2026', 'SEMESTRE' => '1', 'CODIGO_PROYECTO' => 'P1'];

        $una = $this->emitir($def, ['PROYECTOS_INVESTIGACION' => [$fila], 'PROY_INVEST_CENTRO' => []]);
        self::assertSame(1, $una->totalWarnings());
        self::assertSame(0, $una->totalErrors());
        $w = $una->warnings()[0];
        self::assertSame([self::ID, 'advertencia', 'contexto_externo', 'PROYECTOS_INVESTIGACION', null, null, 'AÑO, SEMESTRE'], [$w->code, $w->severity, $w->category, $w->sheet, $w->row, $w->cell, $w->column]);
        self::assertStringContainsString('Registros de la hoja que dependen de esta comprobación: 1.', $w->message);

        $miles = $this->emitir($def, ['PROYECTOS_INVESTIGACION' => array_fill(0, 5000, $fila)]);
        self::assertSame(1, $miles->totalWarnings(), 'Una sola advertencia para 5.000 filas.');
        self::assertStringContainsString(': 5000.', $miles->warnings()[0]->message);

        $dos = $this->emitir($def, ['PROYECTOS_INVESTIGACION' => [$fila], 'PROY_INVEST_CENTRO' => [$fila, $fila]]);
        self::assertSame(['PROYECTOS_INVESTIGACION', 'PROY_INVEST_CENTRO'], array_map(static fn ($w) => $w->sheet, $dos->warnings()));

        $vacia = $this->emitir($def, ['PROYECTOS_INVESTIGACION' => [['AÑO' => '', 'SEMESTRE' => '  ', 'CODIGO_PROYECTO' => 'P1']]]);
        self::assertSame(0, $vacia->totalWarnings(), 'Sin AÑO/SEMESTRE diligenciado no hay nada pendiente.');
        self::assertSame(0, $this->emitir($def, [])->totalWarnings(), 'Sin datos de la hoja.');
        self::assertSame(0, $this->emitir(['sheets' => [self::hoja('PROYECTOS_INVESTIGACION')]], ['PROYECTOS_INVESTIGACION' => [$fila]])->totalWarnings(), 'Hoja sin advertencias declaradas.');
    }

    /** Recorrido completo del motor (mismo que el controlador) devolviendo el resultado. */
    private function prevalidar(array $libro, array $def): PrevalidationResult
    {
        $ruta = $this->escribir($libro);
        $crudo = (new ExcelReader())->read($ruta);
        $controlador = new PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke(
            $controlador,
            ['periodo_anio' => 2026, 'periodo_semestre' => 1],
            MapaColumnas::desdeHojasCrudas($crudo),
            EstructuraOficialDefinicion::identidad($crudo)
        );

        return $this->validarConMaestroDePrueba($motor, (new ExcelToDataAdapter())->adapt($crudo, $def), $def);
    }

    public function test_advertencias_no_impiden_detectar_errores_locales(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        $def = $this->definicionOficial(self::catalogo()[2629]);
        $valido = $this->libroValido($def);
        $limpio = $this->prevalidar($valido, $def);

        self::assertSame(0, $limpio->totalErrors(), 'El libro base es válido.');
        self::assertTrue($limpio->isValid(), 'Cero errores con advertencias: válido (Prevalidada).');
        self::assertGreaterThanOrEqual(1, $limpio->totalWarnings());
        self::assertSame([self::ID], array_values(array_unique(array_map(static fn ($w) => $w->code, $limpio->warnings()))));

        $hoja = 'PROYECTOS_INVESTIGACION';
        $columnas = array_column($this->hojasDeDatos($def)[$hoja]['columns'], null, 'name');
        $obligatoria = array_key_first(array_filter($columnas, static fn ($c) => ($c['required'] ?? false) && !isset($c['periodo_ref']) && !($c['unique_within_sheet'] ?? false) && !isset($c['required_when'])));
        $conLongitud = array_key_first(array_filter($columnas, static fn ($c, $n) => isset($c['max_length']) && $n !== $obligatoria && !isset($c['periodo_ref']) && !($c['unique_within_sheet'] ?? false) && !isset($c['allowed_values']), ARRAY_FILTER_USE_BOTH));
        $ajena = array_key_first(array_filter($columnas, static fn ($c, $n) => !in_array($n, ['AÑO', 'SEMESTRE', 'CODIGO_PROYECTO', $obligatoria, $conLongitud], true), ARRAY_FILTER_USE_BOTH));

        $libro = $valido;
        $f1 = $this->filaValida($this->hojasDeDatos($def)[$hoja], 1);
        $f2 = $f1;
        $f1[$obligatoria] = '';
        $f1[$conLongitud] = str_repeat('9', $columnas[$conLongitud]['max_length'] + 1);
        $f2['AÑO'] = '2020'; // periodo distinto al de la carga
        $libro[$hoja]['f'] = [$f1, $f2]; // mismo CODIGO_PROYECTO: duplicado
        $sinColumna = $valido;
        $sinColumna[$hoja]['h'] = array_values(array_diff($sinColumna[$hoja]['h'], [$ajena]));

        $r = $this->prevalidar($libro, $def);
        $codigos = array_map(static fn ($e) => $e->code, $r->errors());
        self::assertFalse($r->isValid(), 'Con errores: Con errores, aunque haya advertencias.');
        self::assertGreaterThanOrEqual(1, $r->totalWarnings(), 'La advertencia sigue presente.');

        foreach (['COMPLETENESS_REQUIRED_EMPTY', 'FORMAT_MAX_LENGTH', 'PERIODO_ANIO_NO_CORRESPONDE', 'DUPLICATE_UNIQUE_CODE'] as $esperado) {
            self::assertContains($esperado, $codigos, $esperado);
        }

        $estructura = $this->prevalidar($sinColumna, $def);
        self::assertContains('STRUCTURE_MISSING_COLUMN', array_map(static fn ($e) => $e->code, $estructura->errors()));
        self::assertSame(0, count(array_filter($r->errors(), static fn ($e) => $e->severity !== 'error')), 'Ningún error se degradó.');
        self::assertSame(0, count(array_filter($r->warnings(), static fn ($w) => $w->severity !== 'advertencia')));
    }
}
