<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\PrevalidationResultService;
use Servicio\Prevalidacion\ValidationError;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (no una prueba unitaria pura).
 * Requiere pdo_mysql y el servidor MariaDB corriendo. Bajo el PHP del
 * sistema (sin pdo_mysql) se omite automáticamente; para ejecutarla de
 * verdad:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=PrevalidationResultServiceTest
 *
 * Crea una carga temporal propia (reutilizando catálogos ya sembrados en
 * fases anteriores) y la elimina al terminar — no deja residuos en los
 * datos reales de desarrollo.
 */
class PrevalidationResultServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    private ?int $cargaId = null;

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

        $this->cargaId = $this->crearCargaTemporal();
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null || $this->cargaId === null) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT id FROM prevalidaciones WHERE carga_id = :carga_id');
        $stmt->execute(['carga_id' => $this->cargaId]);

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $prevalidacionId) {
            $this->pdo->prepare('DELETE FROM prevalidaciones WHERE id = :id')->execute(['id' => $prevalidacionId]);
        }

        $this->pdo->prepare('DELETE FROM cargas WHERE id = :id')->execute(['id' => $this->cargaId]);
    }

    public function test_completar_guarda_resumen_y_detalles(): void
    {
        $service = new PrevalidationResultService();
        $userId = $this->idUsuarioAdmin();

        $prevalidacionId = $service->iniciar($this->cargaId, $userId);
        self::assertGreaterThan(0, $prevalidacionId);

        $enProceso = $service->encontrar($prevalidacionId);
        self::assertSame('EN_PROCESO', $enProceso['estado']);

        $resultado = new PrevalidationResult();
        $resultado->addError(new ValidationError(
            code: 'FORMAT_INVALID_TYPE',
            category: 'formato',
            severity: 'error',
            sheet: 'REGISTROS',
            row: 2,
            column: 'AÑO',
            value: 'ABC',
            message: 'El campo AÑO no tiene el tipo de dato esperado: integer.'
        ));

        $service->completar($prevalidacionId, $resultado, microtime(true) - 0.05);

        $guardado = $service->encontrar($prevalidacionId);
        self::assertSame('COMPLETADA', $guardado['estado']);
        self::assertSame(1, (int) $guardado['total_errores']);
        self::assertSame(0, (int) $guardado['total_advertencias']);
        self::assertNotNull($guardado['duracion_ms']);
        // INC-003: 1.1.0 incorpora la validación transversal en las plantillas oficiales.
        // INC-004: 1.2.0 (dominio CINE, números nativos y fechas estrictas).
        // INC-007: 1.2.1 (financiación nacional condicional y nombre de INFO).
        // INC-009: 1.2.2 (fechas con día y mes de uno o dos dígitos).
        // INC-PROD-001: 1.2.3 (fecha corta de Excel en 12 columnas y orden de fechas de convenios).
        // INC-PROD-002: 1.2.4 (incorporación de participantes nuevos desde la plantilla Participante).
        self::assertSame('1.2.4', $guardado['version_motor']);

        $detalles = $service->detalles($prevalidacionId);
        self::assertCount(1, $detalles);
        self::assertSame('FORMAT_INVALID_TYPE', $detalles[0]['codigo']);
        self::assertSame('error', $detalles[0]['tipo']);
        self::assertSame('formato', $detalles[0]['categoria']);
        self::assertSame('AÑO', $detalles[0]['campo']);
    }

    public function test_registrar_error_tecnico_no_crea_detalles(): void
    {
        $service = new PrevalidationResultService();
        $userId = $this->idUsuarioAdmin();

        $prevalidacionId = $service->iniciar($this->cargaId, $userId);
        $service->registrarErrorTecnico($prevalidacionId, 'Archivo corrupto de prueba.');

        $guardado = $service->encontrar($prevalidacionId);
        self::assertSame('ERROR_TECNICO', $guardado['estado']);
        self::assertSame('Archivo corrupto de prueba.', $guardado['mensaje_error']);
        self::assertNotNull($guardado['fecha_fin']);

        self::assertSame([], $service->detalles($prevalidacionId));
    }

    public function test_historial_incluye_multiples_ejecuciones_sin_sobrescribir(): void
    {
        $service = new PrevalidationResultService();
        $userId = $this->idUsuarioAdmin();

        $id1 = $service->iniciar($this->cargaId, $userId);
        $service->completar($id1, new PrevalidationResult(), microtime(true));

        $id2 = $service->iniciar($this->cargaId, $userId);
        $service->completar($id2, new PrevalidationResult(), microtime(true));

        self::assertNotSame($id1, $id2);

        $historial = $service->historialPorCarga($this->cargaId);
        self::assertCount(2, $historial);

        $masReciente = $service->masRecientePorCarga($this->cargaId);
        self::assertSame($id2, (int) $masReciente['id']);
    }

    private function idUsuarioAdmin(): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = :email');
        $stmt->execute(['email' => 'admin@snies.local']);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado (Fase 3).');
        }

        return (int) $id;
    }

    private function crearCargaTemporal(): int
    {
        $userId = $this->idUsuarioAdmin();

        $plantillaVersionId = $this->columnaUnica('SELECT id FROM plantilla_versiones LIMIT 1');
        $periodoId = $this->columnaUnica('SELECT id FROM periodos LIMIT 1');
        $institucionId = $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($plantillaVersionId === null || $periodoId === null || $institucionId === null
            || $dependenciaId === null || $estadoId === null) {
            self::markTestSkipped(
                'Requiere datos base ya sembrados (plantilla_versiones/periodos/instituciones/dependencias/estados).'
            );
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)'
        );
        $stmt->execute([
            'plantilla_version_id' => $plantillaVersionId,
            'periodo_id' => $periodoId,
            'user_id' => $userId,
            'institucion_id' => $institucionId,
            'dependencia_id' => $dependenciaId,
            'estado_id' => $estadoId,
            'nombre' => 'carga_temporal_test_phpunit.xlsx',
            'archivo_path' => 'storage/uploads/carga_temporal_test_phpunit.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'tamano_bytes' => 1,
            'hash' => str_repeat('0', 64),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function columnaUnica(string $sql): ?int
    {
        $valor = $this->pdo->query($sql)->fetchColumn();

        return $valor === false ? null : (int) $valor;
    }
}
