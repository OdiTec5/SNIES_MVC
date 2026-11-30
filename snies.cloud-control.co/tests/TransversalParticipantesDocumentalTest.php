<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Session;
use Nucleo\View;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\TransversalParticipantesDocumental;
use Servicio\Prevalidacion\TransversalParticipantesSaneador;

/**
 * INC-003-A: declaración por hoja de la validación transversal, matriz
 * efectiva sobre las 57 plantillas activas reales (definición de producción
 * `resolverParaPrevalidar()` + archivo oficial), exclusiones, indicador de
 * los listados y aviso del resultado (casos A1, A2 y A12).
 */
class TransversalParticipantesDocumentalTest extends TestCase
{
    use LibroOficialTrait;

    /** Matriz efectiva aprobada (D1/D3): hoja => modo; las demás hojas con NUM_DOCUMENTO quedan excluidas. */
    private const MODO_SI_EXISTE = ['MOV_DOCENTE_HACIA_COLOMBIA', 'MOV_ESTUD_HACIA_COLOMBIA', 'MOV_ADMITIVO_HACIA_COLOMBIA'];

    private const EXCLUIDAS_CON_DOCUMENTO = [
        'GRUPO_INVESTIGAD_EXTERNOS_IES', 'INSCRITO', 'INSCRITO_PROGRAMA', 'INTEGRANTES_ORGANO_GOBIERNO', 'PARTICIPANTE', 'PROY_INVESTIGAD_EXTERNOS_IES',
    ];

    private static ?array $matriz = null;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    /** A1: cada hoja declarada existe en su archivo oficial, pertenece a la plantilla declarada y tiene NUM_DOCUMENTO. */
    public function test_cada_hoja_declarada_existe_en_su_plantilla_oficial_con_num_documento(): void
    {
        $matriz = $this->matriz();

        foreach (TransversalParticipantesDocumental::todas() as $hoja => $declaracion) {
            self::assertArrayHasKey($hoja, $matriz, "{$hoja} no existe en ninguna plantilla oficial activa.");
            self::assertSame($declaracion['plantilla'], $matriz[$hoja]['clave'], "{$hoja}: plantilla declarada.");
            self::assertSame($declaracion['modo'], $matriz[$hoja]['modo'], "{$hoja}: modo efectivo.");
        }
    }

    /** Matriz efectiva de las 39 hojas con NUM_DOCUMENTO: 30 obligatorio, 3 si_existe, 6 excluidas. */
    public function test_matriz_efectiva_y_cantidades_por_modo(): void
    {
        $modos = array_count_values(array_column($this->matriz(), 'modo'));
        ksort($modos);

        self::assertSame(['excluida' => 6, 'obligatorio' => 30, 'si_existe' => 3], $modos);
        self::assertCount(31, array_unique(array_column(array_filter($this->matriz(), static fn ($f) => $f['modo'] !== 'excluida'), 'id')), '31 plantillas con validación transversal.');

        $matriz = $this->matriz();
        $porModo = static fn (string $modo) => array_keys(array_filter($matriz, static fn ($f) => $f['modo'] === $modo));
        $excluidas = $porModo('excluida');
        $siExiste = $porModo('si_existe');
        sort($excluidas);
        sort($siExiste);
        $esperadas = self::MODO_SI_EXISTE;
        sort($esperadas);

        self::assertSame(self::EXCLUIDAS_CON_DOCUMENTO, $excluidas);
        self::assertSame($esperadas, $siExiste);
    }

    /** Modo 2: NUM_DOCUMENTO marcado `si_existe` y nombre/apellido comparables; modo 1 sin marca. */
    public function test_columnas_efectivas_por_modo(): void
    {
        $columnas = $this->columnas(2620, 'MOV_ESTUD_HACIA_COLOMBIA');
        self::assertSame('num_documento', $columnas['NUM_DOCUMENTO']['participante_ref']);
        self::assertSame('si_existe', $columnas['NUM_DOCUMENTO']['participante_modo']);
        self::assertSame('primer_nombre', $columnas['PRIMER_NOMBRE']['comparar_con_participante']);
        self::assertSame('primer_apellido', $columnas['PRIMER_APELLIDO']['comparar_con_participante']);

        $docente = $this->columnas(2199, 'DOCENTE_UNIVERSIDAD_PUBLICA');
        self::assertSame('num_documento', $docente['NUM_DOCUMENTO']['participante_ref']);
        self::assertArrayNotHasKey('participante_modo', $docente['NUM_DOCUMENTO']);
        self::assertArrayNotHasKey('participante_ref', $docente['ID_TIPO_DOCUMENTO'], 'Solo el documento referencia al maestro.');
    }

    /** A2: la maestra, los cambios de documento, las exclusiones por slug y los externos nunca reciben las claves. */
    public function test_exclusiones_conservadas(): void
    {
        foreach ([1022 => 'PARTICIPANTE', 1 => 'ACTUALIZAR_DOCUMENTO_INSCRITO', 1020 => 'ACTUALIZAR_DOCUM_PARTICIPANTE', 1334 => 'INSCRITO_PROGRAMA', 1335 => 'INSCRITO',
            2626 => 'GRUPO_INVESTIGAD_EXTERNOS_IES', 2629 => 'PROY_INVESTIGAD_EXTERNOS_IES', 2200 => 'INTEGRANTES_ORGANO_GOBIERNO'] as $id => $hoja) {
            foreach ($this->columnas($id, $hoja) as $columna) {
                self::assertArrayNotHasKey('participante_ref', $columna, "{$id} {$hoja}");
                self::assertArrayNotHasKey('comparar_con_participante', $columna, "{$id} {$hoja}");
            }
        }

        self::assertTrue(TransversalParticipantesSaneador::estaExcluida('relacion'), 'La exclusión aprobada de relacion se conserva.');
        self::assertTrue(TransversalParticipantesSaneador::estaExcluida('programa'));
    }

    /** Indicador de los listados (sin E/S), también para las plantillas sin slug (por nombre). */
    public function test_indicador_de_los_listados(): void
    {
        self::assertTrue(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('matriculados'));
        self::assertTrue(DefinicionesPorPlantilla::tieneValidacionTransversalActiva(null, 'Matriculados Masivos'));
        self::assertTrue(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('movilidad de estudiantes del exterior hacia Colombia'));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('participante'));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('relacion'));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('integrantes máximo órgano de gobierno'));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva(null, null));
        self::assertTrue(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('participante-datos-ref-demo'), 'Las demos curadas no cambian.');
    }

    /** `resumen()` describe exactamente lo que el motor ejecuta con la definición saneada. */
    public function test_resumen_de_comprobaciones(): void
    {
        $resumen = array_column(TransversalParticipantesDocumental::resumen($this->definicionDe(2626)), null, 'hoja');

        self::assertSame(['GRUPO_INVESTIGAD_INTERNOS_IES'], array_keys($resumen), 'La hoja de externos no aparece.');
        self::assertSame(['hoja' => 'GRUPO_INVESTIGAD_INTERNOS_IES', 'documento' => 'NUM_DOCUMENTO', 'modo' => 'obligatorio', 'compara' => []], $resumen['GRUPO_INVESTIGAD_INTERNOS_IES']);

        $movilidad = TransversalParticipantesDocumental::resumen($this->definicionDe(2622))[0];
        self::assertSame(['MOV_ADMITIVO_HACIA_COLOMBIA', 'si_existe', ['PRIMER_NOMBRE', 'PRIMER_APELLIDO']], [$movilidad['hoja'], $movilidad['modo'], $movilidad['compara']]);
        self::assertSame([], TransversalParticipantesDocumental::resumen($this->definicionDe(1022)));
    }

    /** A12: el aviso del resultado refleja las comprobaciones ejecutadas, las pendientes de reejecutar o su ausencia. */
    public function test_aviso_del_resultado(): void
    {
        $ejecutadas = [
            ['hoja' => 'MATRICULADO', 'documento' => 'NUM_DOCUMENTO', 'modo' => 'obligatorio', 'compara' => []],
            ['hoja' => 'MOV_ESTUD_HACIA_COLOMBIA', 'documento' => 'NUM_DOCUMENTO', 'modo' => 'si_existe', 'compara' => ['PRIMER_NOMBRE', 'PRIMER_APELLIDO']],
        ];
        $html = $this->renderizar(['tieneValidacionTransversalActiva' => true, 'comprobacionesTransversales' => $ejecutadas]);

        self::assertStringContainsString('ejecutó la validación transversal contra el maestro de Participantes', $html);
        self::assertStringContainsString('MATRICULADO</strong>: NUM_DOCUMENTO debe existir en el maestro.', $html);
        self::assertStringContainsString('si NUM_DOCUMENTO está registrado en el maestro, se comparan PRIMER_NOMBRE y PRIMER_APELLIDO con ese mismo registro (no se exige que el documento exista).', $html);
        self::assertStringNotContainsString('no contó con validación transversal', $html);

        $antiguo = $this->renderizar(['tieneValidacionTransversalActiva' => true, 'transversalSinReejecutar' => true]);
        self::assertStringContainsString('versión anterior del motor y no incluye la validación transversal', $antiguo);
        self::assertStringNotContainsString('ejecutó la validación transversal', $antiguo);

        self::assertStringContainsString('no contó con validación transversal de participantes', $this->renderizar(['tieneValidacionTransversalActiva' => false]));
    }

    // ===================== Apoyo =====================

    /** @return array<string, array{id: int, clave: string, modo: string}> hoja con NUM_DOCUMENTO => plantilla y modo efectivo */
    private function matriz(): array
    {
        if (self::$matriz !== null) {
            return self::$matriz;
        }

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        self::$matriz = [];

        foreach (self::catalogo() as $id => $plantilla) {
            $definicion = $this->definicionOficial($plantilla);
            $modos = array_column(TransversalParticipantesDocumental::resumen($definicion), 'modo', 'hoja');

            foreach ($definicion['sheets'] as $hoja) {
                if (in_array('NUM_DOCUMENTO', array_column($hoja['columns'], 'name'), true)) {
                    self::$matriz[$hoja['name']] = ['id' => $id, 'clave' => $plantilla['slug'] ?? $plantilla['nombre'], 'modo' => $modos[$hoja['name']] ?? 'excluida'];
                }
            }
        }

        return self::$matriz;
    }

    private function definicionDe(int $id): array
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        return $this->definicionOficial(self::catalogo()[$id]);
    }

    /** @return array<string, array<string, mixed>> */
    private function columnas(int $id, string $hoja): array
    {
        return array_column(array_column($this->definicionDe($id)['sheets'], null, 'name')[$hoja]['columns'], null, 'name');
    }

    private function renderizar(array $datos): string
    {
        // Sesión vacía (sin usuario), igual que EstadoVisualValidacionTransversalTest.
        Session::start();
        $_SESSION = [];
        ob_start();

        try {
            View::render('prevalidacion.resultado', $datos + [
                'carga' => ['id' => 999999, 'nombre_archivo_original' => 'prueba.xlsx', 'plantilla_nombre' => 'Prueba', 'version' => '1.0', 'periodo_nombre' => '2026-1'],
                'prevalidacion' => ['id' => 1, 'estado' => 'COMPLETADA', 'total_errores' => 0, 'total_advertencias' => 0, 'created_at' => '2026-11-30 00:00:00', 'version_motor' => '1.1.0', 'duracion_ms' => 1],
                'detalles' => [],
                'origenDefinicion' => 'auto',
            ]);
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        return (string) preg_replace('/\s+/', ' ', $html);
    }
}
