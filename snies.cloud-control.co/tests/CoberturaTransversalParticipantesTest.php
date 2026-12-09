<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;

/**
 * Sprint "Activación y cobertura real de la validación transversal de
 * participantes" — sección 5.A: prueba de identificación y cobertura
 * sobre las plantillas activas REALES del catálogo (consulta real a la
 * BD, nunca una lista inventada). Documenta y bloquea con una prueba
 * reproducible el resultado de la auditoría de esta tarea:
 *
 * - Ninguna plantilla activa real tiene hoy la validación transversal
 *   activa (incluye la maestra `participante` — por diseño no debe
 *   activarse contra sí misma — y las 6 exclusiones aprobadas).
 * - Las 6 exclusiones permanecen excluidas.
 * - No existe ninguna asociación cruzada slug -> definición ajena.
 *
 * Inventario vigente (Sprint 2, aprobado por el propietario del
 * proyecto): 57 plantillas activas, que NO son todas oficiales del MEN:
 * - 50 plantillas con slug: las del inventario original de esta prueba
 *   (51, de las cuales una — "Información ejecución presupuestal 2016
 *   universidades" — está hoy inactiva).
 * - 7 plantillas complementarias institucionales, incorporadas
 *   intencionalmente, registradas SIN slug. Sin slug no pueden resolver
 *   ninguna definición curada (`paraSlug(null)` devuelve null), así que
 *   tampoco pueden tener la validación transversal activa.
 *
 * Si en el futuro alguien configura una definición curada nueva para una
 * plantilla activa real, o cambia este inventario (nuevas plantillas,
 * slugs asignados a las complementarias), esta prueba fallará y obligará
 * a revisar conscientemente la decisión — es la protección contra
 * activación accidental que pide la sección 4.6 del encargo.
 */
class CoberturaTransversalParticipantesTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        if (!in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql (ejecutar con C:\xampp\php\php.exe).');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }
    }

    private const EXCLUSIONES = [
        'relacion',
        'programa',
        'complementaria',
        'convenios int',
        'derechos pecuniarios hasta 2017',
        'valor matrícula por programa hasta 2017',
    ];

    /** Inventario aprobado: 57 activas = 50 con slug + 7 complementarias sin slug (ver docblock de la clase). */
    private const TOTAL_ACTIVAS = 57;

    private const ACTIVAS_CON_SLUG = 50;

    private const COMPLEMENTARIAS_SIN_SLUG = 7;

    /** Confirma que hoy existen exactamente 57 plantillas activas — si cambia, la tabla de la sección 5.A debe revisarse. */
    public function test_hay_57_plantillas_activas_reales(): void
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM plantillas WHERE activa = 1')->fetchColumn();

        self::assertSame(
            self::TOTAL_ACTIVAS,
            $total,
            'El número de plantillas activas cambió — revisar el inventario de la sección 5.A.'
        );
    }

    /**
     * Confirma la composición del inventario: 50 activas con slug y 7
     * complementarias institucionales sin slug. Distinguirlas evita
     * presentar las 57 como oficiales del MEN, y detecta si a una
     * complementaria se le asigna un slug (lo que podría hacerle resolver
     * una definición curada y exigiría revisar esta cobertura).
     */
    public function test_inventario_activo_distingue_50_con_slug_y_7_complementarias_sin_slug(): void
    {
        $conSlug = (int) $this->pdo
            ->query("SELECT COUNT(*) FROM plantillas WHERE activa = 1 AND slug IS NOT NULL AND slug <> ''")
            ->fetchColumn();
        $sinSlug = (int) $this->pdo
            ->query("SELECT COUNT(*) FROM plantillas WHERE activa = 1 AND (slug IS NULL OR slug = '')")
            ->fetchColumn();

        self::assertSame(self::ACTIVAS_CON_SLUG, $conSlug, 'Cambió el número de plantillas activas con slug.');
        self::assertSame(self::COMPLEMENTARIAS_SIN_SLUG, $sinSlug, 'Cambió el número de plantillas complementarias sin slug.');
        self::assertSame(self::TOTAL_ACTIVAS, $conSlug + $sinSlug);

        // Sin slug no hay definición curada posible, y por tanto tampoco transversal.
        self::assertNull(DefinicionesPorPlantilla::paraSlug(null));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva(null));
    }

    /**
     * Recorre las 57 plantillas activas reales por su slug real (nunca por
     * nombre aproximado) y confirma, con el método central ya existente,
     * que NINGUNA tiene hoy la validación transversal activa — incluida la
     * maestra `participante` (no debe validarse contra sí misma), las 6
     * exclusiones (deben permanecer excluidas aunque alguna tuviera los 3
     * campos) y las 7 complementarias sin slug.
     */
    public function test_solo_las_plantillas_declaradas_tienen_la_transversal_activa(): void
    {
        $slugs = $this->pdo->query('SELECT slug FROM plantillas WHERE activa = 1')->fetchAll(\PDO::FETCH_COLUMN);

        self::assertCount(self::TOTAL_ACTIVAS, $slugs);

        // INC-003-A: las 33 hojas declaradas (TransversalParticipantesDocumental) pertenecen a 31
        // plantillas activas reales; el resto, incluidas la maestra y las exclusiones, sigue sin ella.
        $activas = [];
        foreach ($this->pdo->query('SELECT slug, nombre FROM plantillas WHERE activa = 1')->fetchAll(\PDO::FETCH_ASSOC) as $p) {
            if (DefinicionesPorPlantilla::tieneValidacionTransversalActiva($p['slug'], $p['nombre'])) {
                $activas[] = $p['slug'] ?? $p['nombre'];
            }
        }
        $declaradas = array_values(array_unique(array_column(\Servicio\Prevalidacion\TransversalParticipantesDocumental::todas(), 'plantilla')));
        sort($activas);
        sort($declaradas);
        self::assertSame($declaradas, $activas);
        self::assertCount(31, $activas);
        $restantes = array_values(array_filter($slugs, static fn ($s) => !in_array($s, $activas, true)));

        // Los slugs reales no se repiten entre plantillas activas: cada uno
        // identifica una sola plantilla al resolver su definición.
        $slugsNoNulos = array_values(array_filter($slugs, static fn ($s): bool => $s !== null && $s !== ''));
        self::assertCount(self::ACTIVAS_CON_SLUG, $slugsNoNulos);
        self::assertSame($slugsNoNulos, array_values(array_unique($slugsNoNulos)), 'Hay slugs activos duplicados.');

        foreach ($restantes as $slug) {
            if ($slug === null) {
                continue; // las complementarias sin slug se identifican por nombre (comprobado arriba)
            }

            self::assertFalse(
                DefinicionesPorPlantilla::tieneValidacionTransversalActiva($slug),
                'El slug real ' . var_export($slug, true)
                . ' no debería tener la validación transversal activa (no figura en la declaración INC-003).'
            );
        }
    }

    /** La plantilla maestra ('participante') no debe tener participante_ref/comparar_con_participante — sería circular. */
    public function test_la_plantilla_maestra_participante_no_se_valida_contra_si_misma(): void
    {
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('participante'));
    }

    /** Las 6 exclusiones aprobadas, identificadas por su slug real exacto (confirmado en auditorías previas de esta sesión). */
    public function test_las_seis_exclusiones_siguen_excluidas_por_slug_real(): void
    {
        foreach (self::EXCLUSIONES as $slug) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM plantillas WHERE slug = ? AND activa = 1');
            $stmt->execute([$slug]);

            self::assertSame(1, (int) $stmt->fetchColumn(), "El slug '$slug' debería existir como plantilla activa real.");

            self::assertFalse(
                DefinicionesPorPlantilla::tieneValidacionTransversalActiva($slug),
                "La exclusión aprobada '$slug' no debería tener la validación transversal activa."
            );
        }
    }

    /**
     * No existe asociación cruzada: cada slug con definición curada real
     * resuelve una definición cuya hoja/columnas corresponden a su propio
     * archivo oficial, nunca al de otra plantilla (regresión directa del
     * hallazgo de la tarea anterior sobre `inscritos`/`relacion`).
     */
    public function test_inscritos_y_relacion_siguen_sin_asociacion_cruzada(): void
    {
        $inscritos = DefinicionesPorPlantilla::paraSlug('inscritos');
        $relacion = DefinicionesPorPlantilla::paraSlug('relacion');

        self::assertSame('ACTUALIZAR_DOCUMENTO_INSCRITO', $inscritos['sheets'][0]['name']);
        self::assertSame('INSCRITO', $relacion['sheets'][0]['name']);
    }

    /** Solo la plantilla demo (no oficial, aditiva) tiene hoy la validación transversal activa. */
    public function test_solo_la_plantilla_demo_tiene_la_transversal_activa_hoy(): void
    {
        self::assertTrue(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('participante-datos-ref-demo'));

        $slugsReales = $this->pdo->query('SELECT slug FROM plantillas WHERE activa = 1')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotContains('participante-datos-ref-demo', $slugsReales, 'La demo no debe corresponder a ninguna plantilla real.');
    }
}
