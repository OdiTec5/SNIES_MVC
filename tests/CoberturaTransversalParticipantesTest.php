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
 * sobre las 51 plantillas oficiales REALES (consulta real a la BD, nunca
 * una lista inventada). Documenta y bloquea con una prueba reproducible el
 * resultado de la auditoría de esta tarea:
 *
 * - Ninguna de las 51 plantillas reales tiene hoy la validación
 *   transversal activa (incluye la maestra `participante` — por diseño
 *   no debe activarse contra sí misma — y las 6 exclusiones aprobadas).
 * - Las 6 exclusiones permanecen excluidas.
 * - No existe ninguna asociación cruzada slug -> definición ajena.
 *
 * Si en el futuro alguien configura una definición curada nueva para una
 * de las 51 plantillas reales, esta prueba fallará y obligará a revisar
 * conscientemente la decisión — es la protección contra activación
 * accidental que pide la sección 4.6 del encargo.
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

    /** Confirma que hoy existen exactamente 51 plantillas activas — si cambia, la tabla de la sección 5.A debe revisarse. */
    public function test_hay_51_plantillas_activas_reales(): void
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM plantillas WHERE activa = 1')->fetchColumn();

        self::assertSame(51, $total, 'El número de plantillas activas cambió — revisar el inventario de la sección 5.A.');
    }

    /**
     * Recorre las 51 plantillas reales por su slug real (nunca por nombre
     * aproximado) y confirma, con el método central ya existente, que
     * NINGUNA tiene hoy la validación transversal activa — incluida la
     * maestra `participante` (no debe validarse contra sí misma) y las 6
     * exclusiones (deben permanecer excluidas aunque alguna tuviera los 3
     * campos).
     */
    public function test_ninguna_de_las_51_plantillas_reales_tiene_la_transversal_activa(): void
    {
        $slugs = $this->pdo->query('SELECT slug FROM plantillas WHERE activa = 1')->fetchAll(\PDO::FETCH_COLUMN);

        self::assertCount(51, $slugs);

        foreach ($slugs as $slug) {
            self::assertFalse(
                DefinicionesPorPlantilla::tieneValidacionTransversalActiva($slug),
                "El slug real '$slug' no debería tener la validación transversal activa hoy (ver informe de esta tarea)."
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
