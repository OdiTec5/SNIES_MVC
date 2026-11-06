<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\ProgresoReinicioService;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fase 5 (mecanismo de corte cambiado de fecha/hora
 * a ID de carga en el sprint corrector "Revisión final..." — ver el
 * docblock de `ProgresoReinicioService` para la justificación completa).
 *
 * Prueba de integración real contra `configuraciones` (mismo patrón que
 * `HorarioService`): limpia ambas claves en setUp()/tearDown() para no
 * dejar un reinicio real activo tras ejecutar la suite.
 */
class ProgresoReinicioServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    private const CLAVE_FECHA = 'dashboard.progreso.punto_corte';

    private const CLAVE_CARGA_ID = 'dashboard.progreso.punto_corte_carga_id';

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

        $this->limpiarClaves();
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        // Nunca dejar un reinicio real activo como efecto colateral de la suite.
        $this->limpiarClaves();
        $this->pdo->prepare("DELETE FROM actividad_log WHERE accion = 'dashboard_progreso_reiniciado'")->execute();
    }

    public function test_sin_reiniciar_nunca_hay_punto_de_corte(): void
    {
        $servicio = new ProgresoReinicioService();
        self::assertNull($servicio->obtenerPuntoCorte());
        self::assertNull($servicio->obtenerCargaIdCorte());
    }

    public function test_reiniciar_crea_las_dos_claves_en_configuraciones(): void
    {
        (new ProgresoReinicioService())->reiniciar(1);

        $filaFecha = $this->pdo->prepare('SELECT valor, editable FROM configuraciones WHERE clave = :clave');
        $filaFecha->execute(['clave' => self::CLAVE_FECHA]);
        $resultadoFecha = $filaFecha->fetch(PDO::FETCH_ASSOC);

        $filaId = $this->pdo->prepare('SELECT valor, editable FROM configuraciones WHERE clave = :clave');
        $filaId->execute(['clave' => self::CLAVE_CARGA_ID]);
        $resultadoId = $filaId->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($resultadoFecha);
        self::assertNotFalse($resultadoId);
        self::assertSame(0, (int) $resultadoFecha['editable'], 'No debe quedar editable desde el formulario genérico de Configuración.');
        self::assertSame(0, (int) $resultadoId['editable']);

        $servicio = new ProgresoReinicioService();
        self::assertNotNull($servicio->obtenerPuntoCorte());
        self::assertNotNull($servicio->obtenerCargaIdCorte());
    }

    /**
     * Auditoría "Revisión final...": `cargaIdCorte` debe ser el MAX(id)
     * real de `cargas` en el momento del reinicio, calculado dentro de la
     * misma transacción (no una fecha aproximada) — ver docblock de
     * `reiniciar()`.
     */
    public function test_carga_id_corte_es_el_maximo_id_real_de_cargas_en_ese_momento(): void
    {
        $maxIdReal = (int) $this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM cargas')->fetchColumn();

        (new ProgresoReinicioService())->reiniciar(1);

        self::assertSame($maxIdReal, (new ProgresoReinicioService())->obtenerCargaIdCorte());
    }

    public function test_reiniciar_dos_veces_actualiza_las_mismas_filas_en_vez_de_duplicarlas(): void
    {
        $servicio = new ProgresoReinicioService();
        $servicio->reiniciar(1);
        $primeraFecha = $servicio->obtenerPuntoCorte();

        usleep(1_100_000); // garantiza un segundo distinto (precisión de DATETIME) en la fecha informativa
        $servicio->reiniciar(1);
        $segundaFecha = $servicio->obtenerPuntoCorte();

        $totalFecha = $this->pdo->prepare('SELECT COUNT(*) FROM configuraciones WHERE clave = :clave');
        $totalFecha->execute(['clave' => self::CLAVE_FECHA]);
        $totalCargaId = $this->pdo->prepare('SELECT COUNT(*) FROM configuraciones WHERE clave = :clave');
        $totalCargaId->execute(['clave' => self::CLAVE_CARGA_ID]);

        self::assertSame(1, (int) $totalFecha->fetchColumn(), 'Reiniciar de nuevo debe actualizar la fila existente, nunca crear una segunda.');
        self::assertSame(1, (int) $totalCargaId->fetchColumn());
        self::assertGreaterThan($primeraFecha, $segundaFecha);
    }

    public function test_reiniciar_registra_quien_lo_ejecuto(): void
    {
        $userId = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($userId === 0) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        (new ProgresoReinicioService())->reiniciar($userId);

        $fila = $this->pdo->prepare(
            "SELECT user_id, accion FROM actividad_log WHERE accion = 'dashboard_progreso_reiniciado' ORDER BY id DESC LIMIT 1"
        );
        $fila->execute();
        $resultado = $fila->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($resultado);
        self::assertSame($userId, (int) $resultado['user_id']);
    }

    /** Un valor corrupto en BD nunca debe romper el dashboard: se trata igual que "sin punto de corte". */
    public function test_fecha_corrupta_en_base_de_datos_se_trata_como_sin_punto_de_corte(): void
    {
        $this->pdo->prepare(
            "INSERT INTO configuraciones (clave, valor, tipo, editable) VALUES (:clave, 'no-es-una-fecha', 'string', 0)"
        )->execute(['clave' => self::CLAVE_FECHA]);

        self::assertNull((new ProgresoReinicioService())->obtenerPuntoCorte());
    }

    /** Un cargaIdCorte no numérico en BD nunca debe romper el dashboard: se trata igual que "sin punto de corte". */
    public function test_carga_id_corte_no_numerico_en_base_de_datos_se_trata_como_sin_punto_de_corte(): void
    {
        $this->pdo->prepare(
            "INSERT INTO configuraciones (clave, valor, tipo, editable) VALUES (:clave, 'no-es-un-id', 'string', 0)"
        )->execute(['clave' => self::CLAVE_CARGA_ID]);

        self::assertNull((new ProgresoReinicioService())->obtenerCargaIdCorte());
    }

    private function limpiarClaves(): void
    {
        $this->pdo->prepare('DELETE FROM configuraciones WHERE clave IN (:f, :c)')
            ->execute(['f' => self::CLAVE_FECHA, 'c' => self::CLAVE_CARGA_ID]);
    }
}
