<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion as E;

/** INC-001 — papeles de hoja, identidad y validez del archivo oficial. Sin BD. */
class EstructuraOficialDefinicionTest extends TestCase
{
    private function info(?string $nombre = 'Cursos', mixed $codigo = '106', string $control = 'Información de Control. No editar, mover o eliminar esta hoja.'): array
    {
        return ['headers' => [$control, null], 'rows' => [
            ['Nombre de la Plantilla', $nombre], ['Descripción de la Plantilla', 'x'], ['Código de la Plantilla', $codigo],
        ]];
    }

    private function datos(array $encabezados = ['AÑO', 'CODIGO']): array
    {
        return ['headers' => $encabezados, 'rows' => []];
    }

    public function test_papel_de_cada_hoja(): void
    {
        self::assertSame(E::ROL_INFORMACION, E::rolDeHoja('INFO'));

        foreach (['CURSO', 'info', 'INFO ', 'Errores', 'Hoja1'] as $nombre) {
            self::assertSame(E::ROL_DATOS, E::rolDeHoja($nombre), $nombre);
        }
    }

    public function test_identidad_se_lee_de_info_y_unifica_solo_espacios(): void
    {
        self::assertNull(E::identidad(['CURSO' => $this->datos()]));
        self::assertSame(
            ['control' => true, 'nombre' => 'Estudiantes de primer curso', 'codigo' => '62'],
            E::identidad(['INFO' => $this->info('Estudiantes  de primer curso ', 62)])
        );
        self::assertFalse(E::identidadCompleta(E::identidad(['INFO' => $this->info(null)])));
        self::assertFalse(E::identidadCompleta(E::identidad(['INFO' => $this->info('Cursos', '')])));
        self::assertFalse(E::identidadCompleta(null));
    }

    /** Código exacto; nombre sin distinguir mayúsculas/minúsculas (INC-007-C), pero sin aproximaciones. */
    public function test_misma_identidad_es_exacta(): void
    {
        $a = ['nombre' => 'Cursos', 'codigo' => '106'];
        self::assertTrue(E::mismaIdentidad($a, $a + ['control' => true]));
        self::assertFalse(E::mismaIdentidad($a, ['nombre' => 'Cursos', 'codigo' => '107']));
        self::assertTrue(E::mismaIdentidad($a, ['nombre' => 'cursos', 'codigo' => '106']));
        self::assertFalse(E::mismaIdentidad($a, ['nombre' => 'Curso', 'codigo' => '106']));
        self::assertFalse(E::mismaIdentidad($a, ['nombre' => null, 'codigo' => null]));
    }

    public static function oficiales(): array
    {
        $t = new self('x');

        return [
            'válido' => [['CURSO' => $t->datos(), 'INFO' => $t->info()], 'Cursos', 'cursos', null],
            'espacios del catálogo' => [['CURSO' => $t->datos(), 'INFO' => $t->info()], ' Cursos ', 'cursos', null],
            'sin hojas de datos' => [['INFO' => $t->info()], 'Cursos', 'cursos', E::MOTIVO_ESTRUCTURA],
            'sin hojas' => [[], 'Cursos', 'cursos', E::MOTIVO_ESTRUCTURA],
            'una hoja de datos sin encabezados' => [['CURSO' => $t->datos(), 'OTRA' => $t->datos([null, '']), 'INFO' => $t->info()], 'Cursos', 'cursos', E::MOTIVO_ESTRUCTURA],
            'sin INFO' => [['CURSO' => $t->datos()], 'Cursos', 'cursos', E::MOTIVO_INFO],
            'INFO sin código' => [['CURSO' => $t->datos(), 'INFO' => $t->info('Cursos', null)], 'Cursos', 'cursos', E::MOTIVO_INFO],
            'INFO sin instrucción' => [['CURSO' => $t->datos(), 'INFO' => $t->info('Cursos', '106', 'otra cosa')], 'Cursos', 'cursos', E::MOTIVO_INFO],
            'otra plantilla' => [['CURSO' => $t->datos(), 'INFO' => $t->info('Consultoría', '102')], 'Cursos', 'cursos', E::MOTIVO_IDENTIDAD],
            'nombre parecido no basta' => [['CURSO' => $t->datos(), 'INFO' => $t->info('Curso')], 'Cursos', 'cursos', E::MOTIVO_IDENTIDAD],
            'complementaria sin slug: no se bloquea por nombre' => [['M' => $t->datos(), 'INFO' => $t->info('Matriculados masivo', '272')], 'Matriculados Masivos', null, null],
            'complementaria sin slug: INFO sigue siendo obligatoria' => [['M' => $t->datos()], 'Matriculados Masivos', null, E::MOTIVO_INFO],
        ];
    }

    #[DataProvider('oficiales')]
    public function test_validez_del_archivo_oficial(array $hojas, string $nombre, ?string $slug, ?string $motivo): void
    {
        self::assertSame($motivo, E::motivoOficialInvalido($hojas, $nombre, $slug));
    }

    public function test_marcar_exige_todo_sin_cambiar_la_obligatoriedad_y_es_idempotente(): void
    {
        $def = ['name' => 'X', 'sheets' => [
            ['name' => 'CURSO', 'required' => false, 'columns' => [['name' => 'A', 'required' => true], ['name' => 'B', 'required' => false]]],
            ['name' => 'INFO', 'required' => false, 'columns' => [['name' => 'Información de Control', 'required' => false]]],
        ]];
        $id = ['nombre' => 'Cursos', 'codigo' => '106', 'control' => true];
        $m = E::marcar($def, $id);

        self::assertSame([true, true], array_column($m['sheets'][0]['columns'], 'must_exist'));
        self::assertSame([true, false], array_column($m['sheets'][0]['columns'], 'required'));
        self::assertSame(['datos', true], [$m['sheets'][0]['role'], $m['sheets'][0]['must_exist']]);
        self::assertSame(['informacion', true, []], [$m['sheets'][1]['role'], $m['sheets'][1]['must_exist'], $m['sheets'][1]['columns']]);
        self::assertSame(['nombre' => 'Cursos', 'codigo' => '106'], $m['identidad']);
        self::assertSame($m, E::marcar($m, $id));
    }

    public function test_marcar_agrega_info_a_una_curada_que_no_la_declara(): void
    {
        $m = E::marcar(['sheets' => [['name' => 'INSCRITO', 'columns' => [['name' => 'A']]]]]);

        self::assertSame(['INSCRITO', 'INFO'], array_column($m['sheets'], 'name'));
        self::assertArrayNotHasKey('identidad', $m);
    }

    public function test_coincide_con_oficial_compara_hojas_y_encabezados_sin_importar_el_orden(): void
    {
        $def = ['sheets' => [['name' => 'CURSO', 'columns' => [['name' => 'CODIGO'], ['name' => 'AÑO']]], ['name' => 'INFO', 'columns' => []]]];

        self::assertTrue(E::coincideConOficial($def, ['CURSO' => $this->datos(), 'INFO' => $this->info()]));
        self::assertFalse(E::coincideConOficial($def, ['CURSO' => $this->datos(['AÑO']), 'INFO' => $this->info()]));
        self::assertFalse(E::coincideConOficial($def, ['CURSO' => $this->datos(), 'OTRA' => $this->datos()]));
    }

    public function test_las_definiciones_demo_no_reciben_estructura_oficial(): void
    {
        foreach (['participantes-ref-demo', 'participante-incorporacion-demo', 'participante-datos-ref-demo', 'participante-casos-parciales-ref-demo', 'participante-maestro-sin-id-ref-demo'] as $slug) {
            $def = DefinicionesPorPlantilla::resolverParaPrevalidar($slug, 'Demo', 'no/existe.xlsx')['definicion'];
            self::assertNotNull($def, $slug);
            self::assertArrayNotHasKey('role', $def['sheets'][0], $slug);
        }
    }

    public function test_resolver_distingue_sin_archivo_de_archivo_invalido(): void
    {
        self::assertSame(['definicion' => null, 'origen' => 'ninguna', 'motivo' => null], DefinicionesPorPlantilla::resolverParaPrevalidar('sin-nada', 'X', null));

        foreach (['x', 'inscritos', null] as $slug) {
            self::assertSame(
                ['definicion' => null, 'origen' => 'invalida', 'motivo' => E::MOTIVO_ARCHIVO],
                DefinicionesPorPlantilla::resolverParaPrevalidar($slug, 'X', 'storage/templates/no_existe_inc001.xlsx')
            );
        }
    }
}
