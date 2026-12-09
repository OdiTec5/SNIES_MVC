<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\DashboardMetricsService;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\PrevalidationResultService;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint 6.1: persistencia y recuperación de advertencias con las columnas
 * existentes (total_advertencias, prevalidacion_detalles.tipo) y efecto nulo
 * de las advertencias sobre el Dashboard. Solo snies_mvc_test; la carga
 * temporal se elimina en tearDown.
 */
class AdvertenciasPersistenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    private ?int $cargaId = null;

    private ?int $periodoId = null;

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere pdo_mysql.');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        if ($this->pdo->query('SELECT DATABASE()')->fetchColumn() !== 'snies_mvc_test') {
            self::markTestSkipped('Solo se ejecuta contra snies_mvc_test.');
        }

        $this->cargaId = $this->crearCarga();
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null || $this->cargaId === null) {
            return;
        }

        $ids = $this->pdo->prepare('SELECT id FROM prevalidaciones WHERE carga_id = ?');
        $ids->execute([$this->cargaId]);

        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->pdo->prepare('DELETE FROM prevalidacion_detalles WHERE prevalidacion_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM prevalidaciones WHERE id = ?')->execute([$id]);
        }

        $this->pdo->prepare('DELETE FROM cargas WHERE id = ?')->execute([$this->cargaId]);
    }

    private function resultado(int $errores, int $advertencias): PrevalidationResult
    {
        $r = new PrevalidationResult();

        for ($i = 1; $i <= $errores; $i++) {
            $r->addError(new ValidationError(code: 'FORMAT_MAX_LENGTH', category: 'formato', severity: 'error', sheet: 'H', row: $i + 1, column: 'C', value: 'x', message: "e{$i}", cell: 'A' . ($i + 1)));
        }

        for ($i = 1; $i <= $advertencias; $i++) {
            $r->addWarning(new ValidationError(code: 'ADV_PERIODO_ABIERTO_HECAA', category: 'contexto_externo', severity: 'advertencia', sheet: "H{$i}", column: 'AÑO, SEMESTRE', message: "w{$i}"));
        }

        return $r;
    }

    private function guardar(PrevalidationResult $r): int
    {
        $servicio = new PrevalidationResultService();
        $id = $servicio->iniciar($this->cargaId, $this->usuario());
        $servicio->completar($id, $r, microtime(true));

        return $id;
    }

    public function test_cero_errores_y_varias_advertencias_se_guardan_y_recuperan(): void
    {
        $servicio = new PrevalidationResultService();
        $id = $this->guardar($this->resultado(0, 3));
        $fila = $servicio->encontrar($id);
        $detalles = $servicio->detalles($id);

        self::assertSame(['COMPLETADA', 0, 3], [$fila['estado'], (int) $fila['total_errores'], (int) $fila['total_advertencias']]);
        self::assertSame(['advertencia', 'advertencia', 'advertencia'], array_column($detalles, 'tipo'));
        self::assertSame([null, null], [$detalles[0]['fila'], $detalles[0]['celda']], 'Sin coordenadas inventadas.');
        self::assertSame('contexto_externo', $detalles[0]['categoria']);
        self::assertSame('AÑO, SEMESTRE', $detalles[0]['campo']);

        $historial = $servicio->historialPorCarga($this->cargaId);
        self::assertSame([0, 3], [(int) $historial[0]['total_errores'], (int) $historial[0]['total_advertencias']]);
    }

    public function test_mixto_contadores_independientes(): void
    {
        $servicio = new PrevalidationResultService();
        $id = $this->guardar($this->resultado(2, 1));
        $fila = $servicio->encontrar($id);
        $tipos = array_count_values(array_column($servicio->detalles($id), 'tipo'));

        self::assertSame([2, 1], [(int) $fila['total_errores'], (int) $fila['total_advertencias']]);
        self::assertSame(['error' => 2, 'advertencia' => 1], $tipos);
    }

    public function test_dashboard_no_se_degrada_por_advertencias(): void
    {
        $dashboard = new DashboardMetricsService();
        $clasificar = new \ReflectionMethod($dashboard, 'clasificar');

        self::assertSame('completada', $clasificar->invoke($dashboard, 'COMPLETADA', 0), 'Cero errores (con o sin advertencias): cumple.');
        self::assertSame('con_error', $clasificar->invoke($dashboard, 'COMPLETADA', 1));

        $this->guardar($this->resultado(0, 2));
        $categorias = array_column($dashboard->erroresPorCategoria(null, null, [$this->periodoId]), 'categoria');
        self::assertNotContains('contexto_externo', $categorias, 'Las advertencias no cuentan como errores por categoría.');
    }

    private function usuario(): int
    {
        return (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    }

    private function crearCarga(): int
    {
        $uno = fn (string $sql) => ($v = $this->pdo->query($sql)->fetchColumn()) === false ? null : (int) $v;
        $version = $uno('SELECT id FROM plantilla_versiones LIMIT 1');
        $this->periodoId = $uno('SELECT id FROM periodos LIMIT 1');
        $institucion = $uno('SELECT id FROM instituciones LIMIT 1');
        $estado = $uno("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if (in_array(null, [$version, $this->periodoId, $institucion, $estado], true) || $this->usuario() === 0) {
            self::markTestSkipped('Requiere datos base sembrados en snies_mvc_test.');
        }

        $this->pdo->prepare(
            'INSERT INTO cargas (plantilla_version_id, periodo_id, user_id, institucion_id, estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
        )->execute([$version, $this->periodoId, $this->usuario(), $institucion, $estado, 'advertencias_phpunit.xlsx', 'storage/uploads/advertencias_phpunit.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);

        return (int) $this->pdo->lastInsertId();
    }
}
