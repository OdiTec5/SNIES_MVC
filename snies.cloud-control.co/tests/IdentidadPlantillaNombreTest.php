<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Env;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;

/**
 * INC-007-C: el nombre de la plantilla en la hoja INFO se compara sin
 * distinguir mayúsculas/minúsculas ni espacios exteriores, conservando tildes
 * y todo carácter significativo. El código se sigue comparando exactamente y
 * las demás protecciones de estructura no cambian. Caso real: 2618 (código
 * 100) «…hacia Colombia» frente a «…hacia colombia».
 */
class IdentidadPlantillaNombreTest extends TestCase
{
    use LibroOficialTrait;

    private const IDENTIDAD = 'STRUCTURE_TEMPLATE_IDENTITY_MISMATCH|INFO|-|-';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    public function test_comparacion_de_nombres(): void
    {
        $nombre = 'Movilidad de docentes del exterior hacia Colombia';

        foreach ([$nombre, 'Movilidad de docentes del exterior hacia colombia', mb_strtoupper($nombre), mb_strtolower($nombre), "  \n{$nombre}\t \n", 'Movilidad  de docentes del exterior hacia Colombia'] as $variante) {
            self::assertTrue(EstructuraOficialDefinicion::mismoNombre($nombre, $variante), json_encode($variante, JSON_UNESCAPED_UNICODE));
        }

        foreach ([
            'Movilidad de docentes hacia el exterior',             // otra plantilla
            'Movilidad de docentes del exterior hacia Colómbia',   // tilde añadida: significativa
            'Movilidad de docentes hacia Colombia',                // palabras eliminadas
            'Movilidad de docentes del exterior hacia Colombia.',  // signo añadido
            'Movilidad de docentes del exterior hacia Colombia 2', // texto añadido
        ] as $distinto) {
            self::assertFalse(EstructuraOficialDefinicion::mismoNombre($nombre, $distinto), $distinto);
        }

        self::assertTrue(EstructuraOficialDefinicion::mismoNombre('CARACTERIZACIÓN', 'caracterización'), 'Plegado Unicode de vocales tildadas.');
        self::assertFalse(EstructuraOficialDefinicion::mismoNombre('caracterizacion', 'caracterización'), 'La tilde no se ignora.');
        self::assertFalse(EstructuraOficialDefinicion::mismoNombre('Año', 'Ano'), 'La eñe no se ignora.');
        self::assertTrue(EstructuraOficialDefinicion::mismoNombre(null, null));
        self::assertFalse(EstructuraOficialDefinicion::mismoNombre($nombre, null));
    }

    /** Matriz obligatoria con la plantilla oficial 2618 (código 100), recorrido completo de prevalidación. */
    public function test_matriz_de_identidad_en_prevalidacion(): void
    {
        $definicion = $this->definicionOficial(self::catalogo()[2618]);
        $id = $definicion['identidad'];
        self::assertSame(['Movilidad de docentes del exterior hacia Colombia', '100'], [$id['nombre'], $id['codigo']]);

        $matriz = [
            'código igual, nombre idéntico' => [$id['nombre'], '100', false],
            'código igual, colombia en minúscula' => [str_replace('Colombia', 'colombia', $id['nombre']), '100', false],
            'código igual, todo en mayúsculas' => [mb_strtoupper($id['nombre']), '100', false],
            'código igual, todo en minúsculas' => [mb_strtolower($id['nombre']), '100', false],
            'código igual, espacios exteriores' => ["  \n" . $id['nombre'] . " \n ", '100', false],
            'código igual, nombre sustancialmente distinto' => ['Movilidad de docentes hacia el exterior', '100', true],
            'código igual, tilde añadida' => [str_replace('Colombia', 'Colómbia', $id['nombre']), '100', true],
            'código distinto, nombre idéntico' => [$id['nombre'], '97', true],
            'código distinto, nombre distinto' => ['Movilidad de docentes hacia el exterior', '97', true],
            'código ausente, nombre idéntico' => [$id['nombre'], '', true],
        ];

        foreach ($matriz as $caso => [$nombre, $codigo, $error]) {
            $libro = $this->libroValido($definicion);
            $libro['INFO']['crudo'] = $this->infoDe(['nombre' => $nombre, 'codigo' => $codigo]);
            $claves = $this->clavesDe($libro, $definicion);

            self::assertSame($error, in_array(self::IDENTIDAD, $claves, true), $caso);
            if (!$error) {
                self::assertSame([], $claves, "{$caso}: plantilla oficial sin ningún error.");
            }
        }
    }

    /** Regresiones de estructura: las demás protecciones siguen activas. */
    public function test_protecciones_de_estructura(): void
    {
        $definicion = $this->definicionOficial(self::catalogo()[2618]);
        $hoja = 'MOV_DOCENTE_HACIA_COLOMBIA';

        $sinInfo = $this->libroValido($definicion);
        unset($sinInfo['INFO']);
        self::assertContains('STRUCTURE_MISSING_SHEET|INFO|-|-', $this->clavesDe($sinInfo, $definicion));

        $manipulada = $this->libroValido($definicion);
        $manipulada['INFO']['crudo'] = [['Otra cosa'], ['Nombre de la Plantilla', ''], ['Código de la Plantilla', '']];
        self::assertContains(self::IDENTIDAD, $this->clavesDe($manipulada, $definicion));

        $extra = $this->libroValido($definicion);
        $extra['EXTRA'] = ['h' => ['X'], 'f' => [['X' => '1']]];
        self::assertContains('STRUCTURE_UNEXPECTED_SHEET|EXTRA|-|-', $this->clavesDe($extra, $definicion));

        $encabezado = $this->libroValido($definicion);
        $original = $encabezado[$hoja]['h'][3];
        $encabezado[$hoja]['h'][3] = 'OTRO_ENCABEZADO';
        $claves = $this->clavesDe($encabezado, $definicion);
        self::assertContains("STRUCTURE_MISSING_COLUMN|{$hoja}|-|{$original}", $claves);
        self::assertContains("STRUCTURE_UNEXPECTED_COLUMN|{$hoja}|-|OTRO_ENCABEZADO", $claves);

        $sinColumna = $this->libroValido($definicion);
        $eliminada = array_pop($sinColumna[$hoja]['h']);
        self::assertContains("STRUCTURE_MISSING_COLUMN|{$hoja}|-|{$eliminada}", $this->clavesDe($sinColumna, $definicion));
    }

    /** Alcance transversal: en las 57 plantillas activas, el nombre del catálogo y el de la INFO oficial no difieren solo en mayúsculas; la resolución no cambia. */
    public function test_alcance_en_el_catalogo(): void
    {
        $soloMayusculas = [];
        $catalogo = self::catalogo();
        self::assertGreaterThan(0, count($catalogo));

        foreach ($catalogo as $id => $plantilla) {
            if ($plantilla['archivo'] === null) {
                continue;
            }

            $oficial = EstructuraOficialDefinicion::identidad((new \Servicio\Prevalidacion\Excel\ExcelReader())->read(base_path($plantilla['archivo'])))['nombre'] ?? null;
            $catalogoNombre = trim((string) preg_replace('/\s+/u', ' ', (string) $plantilla['nombre']));

            if ($oficial !== null && $oficial !== $catalogoNombre && EstructuraOficialDefinicion::mismoNombre($oficial, $catalogoNombre)) {
                $soloMayusculas[] = $id;
            }

            // Toda plantilla con Excel oficial sigue resolviéndose igual que antes.
            $this->definicionOficial($plantilla);
        }

        self::assertSame([], $soloMayusculas, 'Ninguna plantilla cambia de resolución por la normalización.');
    }
}
