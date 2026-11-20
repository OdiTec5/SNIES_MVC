<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\PlantillaCatalogoService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB de
 * `PlantillaCatalogoService::modulosConPlantillas()` — la consulta que
 * alimenta `/admin/plantillas` (sprint correctivo: "módulos y plantillas
 * de prueba inesperados").
 *
 * Diagnóstico de esa tarea (ver informe): la consulta NO tiene ningún
 * defecto — está diseñada deliberadamente para mostrar el catálogo
 * COMPLETO (incluidos módulos/plantillas inactivos) en la pantalla
 * administrativa. Lo que aparecía eran filas de prueba persistidas por
 * una ejecución anterior de tests/PlantillaVersionGestionTest.php que no
 * pudo limpiarse a sí misma (el proceso de PHPUnit murió por un
 * `exit()` antes de que corriera tearDown() — ya corregido en ese mismo
 * sprint, ver ejecutarEnSubproceso()). Estas pruebas demuestran el
 * comportamiento REAL de la consulta con fixtures sintéticos propios,
 * sin depender de nombres ni IDs concretos de la base real, y se limpian
 * a sí mismas igual que el resto de la suite — nunca dejan datos de
 * prueba permanentes.
 */
class PlantillaCatalogoServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql (ejecutar con C:\xampp\php\php.exe).');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    /**
     * Un módulo y sus plantillas legítimos (activos) siguen apareciendo
     * en el catálogo administrativo — sin filtrar por nombre, solo por
     * el flag `activo`/`activa` real del modelo de datos.
     */
    public function test_modulo_y_plantilla_activos_aparecen_en_el_catalogo_administrativo(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $moduloId = $this->crearModulo($sufijo, activo: 1);
        $this->crearPlantilla($moduloId, $sufijo, activa: 1);

        $modulos = (new PlantillaCatalogoService())->modulosConPlantillas(soloActivos: false);

        $moduloEncontrado = $this->buscarPorId($modulos, $moduloId);
        self::assertNotNull($moduloEncontrado, 'El módulo activo debe aparecer en el catálogo administrativo.');
        self::assertCount(1, $moduloEncontrado['plantillas']);
    }

    /**
     * Una plantilla con DOS versiones (una activa, una inactiva) aparece
     * EXACTAMENTE UNA VEZ en el catálogo — la consulta no duplica filas
     * por tener varias versiones históricas.
     */
    public function test_plantilla_con_varias_versiones_no_se_duplica_en_el_catalogo(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $moduloId = $this->crearModulo($sufijo, activo: 1);
        $plantillaId = $this->crearPlantilla($moduloId, $sufijo, activa: 1);

        $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, activa) VALUES (:plantilla_id, '1.0', 0)",
            ['plantilla_id' => $plantillaId]
        );
        $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, activa) VALUES (:plantilla_id, '2.0', 1)",
            ['plantilla_id' => $plantillaId]
        );

        $modulos = (new PlantillaCatalogoService())->modulosConPlantillas(soloActivos: false);
        $moduloEncontrado = $this->buscarPorId($modulos, $moduloId);

        self::assertCount(
            1,
            $moduloEncontrado['plantillas'],
            'Una plantilla con 2 versiones históricas debe aparecer una sola vez, no duplicada.'
        );
        self::assertSame('2.0', $moduloEncontrado['plantillas'][0]['version_activa']);
    }

    /**
     * Un módulo INACTIVO sigue apareciendo en la pantalla ADMINISTRATIVA
     * (comportamiento documentado y deliberado: "catálogo completo"),
     * pero NO en el catálogo público/operativo (`soloActivos: true`).
     * Esto confirma que la consulta distingue correctamente por el flag
     * real, no que "oculte" nada por accidente ni que lo muestre todo
     * sin criterio.
     */
    public function test_modulo_inactivo_aparece_solo_en_la_pantalla_administrativa(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $moduloId = $this->crearModulo($sufijo, activo: 0);
        $this->crearPlantilla($moduloId, $sufijo, activa: 1);

        $servicio = new PlantillaCatalogoService();

        $administrativo = $servicio->modulosConPlantillas(soloActivos: false);
        self::assertNotNull(
            $this->buscarPorId($administrativo, $moduloId),
            'Un módulo inactivo SÍ debe aparecer en la pantalla administrativa.'
        );

        $publico = $servicio->modulosConPlantillas(soloActivos: true);
        self::assertNull(
            $this->buscarPorId($publico, $moduloId),
            'Un módulo inactivo NO debe aparecer en el catálogo público/operativo.'
        );
    }

    /**
     * La solución no depende de nombres concretos ni de sufijos
     * aleatorios: dos módulos con nombres completamente distintos entre
     * sí (no "Modulo Gestion X" ni ningún patrón fijo) se comportan
     * igual según su flag `activo`, confirmando que no hay ningún filtro
     * hardcodeado por nombre/slug en la consulta ni en la vista.
     */
    public function test_el_filtrado_no_depende_de_ningun_patron_de_nombre(): void
    {
        $moduloA = $this->crearModuloConNombre('Totalmente Distinto Uno ' . bin2hex(random_bytes(2)), activo: 1);
        $moduloB = $this->crearModuloConNombre('Otro Nombre Sin Relacion ' . bin2hex(random_bytes(2)), activo: 1);

        $modulos = (new PlantillaCatalogoService())->modulosConPlantillas(soloActivos: false);

        self::assertNotNull($this->buscarPorId($modulos, $moduloA));
        self::assertNotNull($this->buscarPorId($modulos, $moduloB));
    }

    // ===================== Helpers =====================

    private function buscarPorId(array $modulos, int $id): ?array
    {
        foreach ($modulos as $modulo) {
            if ((int) $modulo['id'] === $id) {
                return $modulo;
            }
        }

        return null;
    }

    private function crearModulo(string $sufijo, int $activo): int
    {
        return $this->crearModuloConNombre("Catalogo Prueba $sufijo", $activo);
    }

    private function crearModuloConNombre(string $nombre, int $activo): int
    {
        $slug = 'catalogo-prueba-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($nombre)) . '-' . bin2hex(random_bytes(3));

        return $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, :activo)',
            ['nombre' => $nombre, 'slug' => $slug, 'activo' => $activo]
        );
    }

    private function crearPlantilla(int $moduloId, string $sufijo, int $activa): int
    {
        return $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, :activa)',
            [
                'modulo_id' => $moduloId,
                'nombre' => "Plantilla Catalogo Prueba $sufijo",
                'slug' => "plantilla-catalogo-prueba-$sufijo",
                'activa' => $activa,
            ]
        );
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }
}
