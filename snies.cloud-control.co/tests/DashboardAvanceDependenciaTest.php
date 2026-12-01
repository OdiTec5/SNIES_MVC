<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\DashboardMetricsService;

/**
 * INC-006-A: «Avance por dependencia» del dashboard administrativo.
 *
 * Cada dependencia responde solo por las plantillas activas de los módulos
 * de los que es responsable (`modulos.dependencia_id`), y su estado sale de
 * la carga más reciente hecha por ESA dependencia (prevalidación más
 * reciente de esa carga). Integración real contra MariaDB con datos
 * sintéticos propios (sufijos aleatorios) que se eliminan en tearDown().
 */
class DashboardAvanceDependenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{0:string,1:int}> */
    private array $creados = [];

    private int $institucion = 0;
    private int $periodo = 0;
    private int $usuario = 0;
    private int $estadoCarga = 0;

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        $this->institucion = $this->crearInstitucion();
        $this->periodo = $this->crearPeriodo();
        $this->usuario = $this->crear('users',
            'INSERT INTO users (institucion_id, nombre, email, password, activo) VALUES (?, ?, ?, ?, 1)',
            [$this->institucion, 'Usuario INC-006', 'inc006-' . bin2hex(random_bytes(4)) . '@example.test', 'x']
        );
        $estado = $this->pdo->query("SELECT id FROM estados WHERE nombre = 'Prevalidada'")->fetchColumn();
        $this->estadoCarga = $estado !== false ? (int) $estado : $this->crear('estados', 'INSERT INTO estados (nombre) VALUES (?)', ['Prevalidada']);
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as [$tabla, $id]) {
            $this->pdo->prepare("DELETE FROM {$tabla} WHERE id = ?")->execute([$id]);
        }
    }

    // 1, 2, 3, 4 · Inventario por dependencia

    public function test_cada_dependencia_cuenta_solo_las_plantillas_de_sus_modulos(): void
    {
        $unModulo = $this->crearDependencia();
        $variosModulos = $this->crearDependencia();
        $sinModulos = $this->crearDependencia();
        $m1 = $this->crearModulo($unModulo);
        $m2 = $this->crearModulo($variosModulos);
        $m3 = $this->crearModulo($variosModulos);
        $this->crearPlantillas($m1, 2);
        $this->crearPlantillas($m2, 3);
        $this->crearPlantillas($m3, 1);

        $filas = $this->avance([$m1, $m2, $m3]);

        $this->assertFila($filas[$unModulo], 2, 0, 2, 0, 0.0);
        $this->assertFila($filas[$variosModulos], 4, 0, 4, 0, 0.0);
        $this->assertFila($filas[$sinModulos], 0, 0, 0, 0, 0.0);
        self::assertSame(6, array_sum(array_column($filas, 'total_requeridas')), 'Cada plantilla se cuenta una sola vez en toda la tabla.');
    }

    // 5, 6, 7, 8, 17 · Estado efectivo de cada plantilla

    public function test_estado_efectivo_por_plantilla(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [$sinCarga, $ok, $errores, $advertencias, $tecnico, $enProceso, $sinPrevalidar] = $this->crearPlantillas($mod, 7);

        $this->prevalidar($this->carga($ok, $dep), 'COMPLETADA', 0);
        $this->prevalidar($this->carga($errores, $dep), 'COMPLETADA', 4);
        $this->prevalidar($this->carga($advertencias, $dep), 'COMPLETADA', 0, advertencias: 3);
        $this->prevalidar($this->carga($tecnico, $dep), 'ERROR_TECNICO', 0);
        $this->prevalidar($this->carga($enProceso, $dep), 'EN_PROCESO', 0);
        $this->carga($sinPrevalidar, $dep);

        // completadas: ok + advertencias (no bloqueantes); con errores: errores + error técnico;
        // pendientes: sin carga + en proceso + cargada sin prevalidar.
        $this->assertFila($this->avance([$mod])[$dep], 7, 2, 3, 2, 28.6);
    }

    // 9, 10 · Varias cargas y corrección

    public function test_varias_cargas_cuentan_una_vez_y_manda_la_mas_reciente(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [$corregida, $empeorada, $reprevalidada] = $this->crearPlantillas($mod, 3);

        $this->prevalidar($this->carga($corregida, $dep), 'COMPLETADA', 5);
        $this->prevalidar($this->carga($corregida, $dep), 'COMPLETADA', 0);

        $this->prevalidar($this->carga($empeorada, $dep), 'COMPLETADA', 0);
        $this->prevalidar($this->carga($empeorada, $dep), 'COMPLETADA', 2);

        $c = $this->carga($reprevalidada, $dep);
        $this->prevalidar($c, 'COMPLETADA', 1);
        $this->prevalidar($c, 'COMPLETADA', 0);

        $this->assertFila($this->avance([$mod])[$dep], 3, 2, 0, 1, 66.7);
    }

    // 11 · Plantilla inactiva

    public function test_plantilla_inactiva_no_se_cuenta(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [, $inactiva] = $this->crearPlantillas($mod, 2);
        $this->pdo->prepare('UPDATE plantillas SET activa = 0 WHERE id = ?')->execute([$inactiva]);
        $this->prevalidar($this->carga($inactiva, $dep), 'COMPLETADA', 0);

        $this->assertFila($this->avance([$mod])[$dep], 1, 0, 1, 0, 0.0);
    }

    // 12 · Módulos transversales y compartidos

    public function test_modulo_transversal_fuera_de_alcance_y_modulo_sin_responsable_no_se_atribuyen(): void
    {
        $a = $this->crearDependencia();
        $b = $this->crearDependencia();
        $propio = $this->crearModulo($a);
        $transversal = $this->crearModulo($a);   // como «participante»: el controlador lo excluye del cumplimiento
        $sinResponsable = $this->crearModulo(null);
        $this->crearPlantillas($propio, 2);
        [$t1] = $this->crearPlantillas($transversal, 3);
        [$s1] = $this->crearPlantillas($sinResponsable, 2);
        $this->prevalidar($this->carga($t1, $b), 'COMPLETADA', 0);
        $this->prevalidar($this->carga($s1, $b), 'COMPLETADA', 0);

        // Alcance de cumplimiento sin el módulo transversal (mismo criterio que DashboardController).
        $filas = $this->avance([$propio, $sinResponsable]);

        $this->assertFila($filas[$a], 2, 0, 2, 0, 0.0);
        $this->assertFila($filas[$b], 0, 0, 0, 0, 0.0);
    }

    // 13 · Separación entre dependencias

    public function test_la_carga_de_una_dependencia_no_cuenta_para_otra(): void
    {
        $a = $this->crearDependencia();
        $b = $this->crearDependencia();
        $modA = $this->crearModulo($a);
        $modB = $this->crearModulo($b);
        [$deA] = $this->crearPlantillas($modA, 1);
        [$deB] = $this->crearPlantillas($modB, 1);

        $this->prevalidar($this->carga($deA, $b), 'COMPLETADA', 0);   // B carga una plantilla de A
        $this->prevalidar($this->carga($deB, $a), 'COMPLETADA', 3);   // A carga una de B, con errores

        $filas = $this->avance([$modA, $modB]);
        $this->assertFila($filas[$a], 1, 0, 1, 0, 0.0);
        $this->assertFila($filas[$b], 1, 0, 1, 0, 0.0);
    }

    // 14 · Separación entre instituciones

    public function test_otra_institucion_no_aporta_cargas_ni_dependencias(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [$pl] = $this->crearPlantillas($mod, 1);
        $otraInstitucion = $this->crearInstitucion();
        $depOtra = $this->crearDependencia($otraInstitucion);
        $this->prevalidar($this->carga($pl, $dep, institucion: $otraInstitucion), 'COMPLETADA', 0);

        $filas = $this->avance([$mod]);

        $this->assertFila($filas[$dep], 1, 0, 1, 0, 0.0);
        self::assertArrayNotHasKey($depOtra, $filas);
    }

    // 15 · Periodo

    public function test_solo_cuentan_las_cargas_del_periodo_en_alcance(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [$pl] = $this->crearPlantillas($mod, 1);
        $otroPeriodo = $this->crearPeriodo();
        $this->prevalidar($this->carga($pl, $dep, periodo: $otroPeriodo), 'COMPLETADA', 0);

        $this->assertFila($this->avance([$mod])[$dep], 1, 0, 1, 0, 0.0);
        $this->assertFila($this->avance([$mod], periodos: [$this->periodo, $otroPeriodo])[$dep], 1, 1, 0, 0, 100.0);
    }

    // 16 · Reinicio de indicadores

    public function test_el_reinicio_por_id_de_carga_se_respeta(): void
    {
        $dep = $this->crearDependencia();
        $mod = $this->crearModulo($dep);
        [$antes, $despues] = $this->crearPlantillas($mod, 2);
        $vieja = $this->carga($antes, $dep);
        $this->prevalidar($vieja, 'COMPLETADA', 0);
        $corte = $vieja;
        $this->prevalidar($this->carga($despues, $dep), 'COMPLETADA', 0);

        $this->assertFila($this->avance([$mod])[$dep], 2, 2, 0, 0, 100.0);
        $this->assertFila($this->avance([$mod], corte: $corte)[$dep], 2, 1, 1, 0, 50.0);
    }

    // 18 · Coherencia matemática

    public function test_coherencia_de_totales_y_porcentajes(): void
    {
        $deps = [$this->crearDependencia(), $this->crearDependencia(), $this->crearDependencia()];
        $mods = [];
        foreach ($deps as $i => $dep) {
            $mods[] = $mod = $this->crearModulo($dep);
            foreach ($this->crearPlantillas($mod, 3 + $i) as $j => $pl) {
                if ($j % 3 === 0) {
                    $this->prevalidar($this->carga($pl, $dep), 'COMPLETADA', 0);
                } elseif ($j % 3 === 1) {
                    $this->prevalidar($this->carga($pl, $dep), 'COMPLETADA', 1);
                }
            }
        }

        foreach ($this->avance($mods) as $fila) {
            self::assertSame($fila['total_requeridas'], $fila['completadas'] + $fila['pendientes'] + $fila['con_errores']);
            self::assertGreaterThanOrEqual(0, $fila['pendientes']);
            $esperado = $fila['total_requeridas'] > 0 ? round($fila['completadas'] / $fila['total_requeridas'] * 100, 1) : 0.0;
            self::assertSame($esperado, $fila['porcentaje']);
        }
    }

    // Configuración real: el total de cada dependencia sale de la relación módulo → dependencia, no de un universo global.

    public function test_configuracion_instalada_usa_la_relacion_modulo_dependencia(): void
    {
        $inst = $this->pdo->query("SELECT d.institucion_id FROM modulos m JOIN dependencias d ON d.id = m.dependencia_id WHERE m.activo = 1 AND m.slug <> 'participante' LIMIT 1")->fetchColumn();
        if ($inst === false) {
            self::markTestSkipped('La base no tiene módulos con dependencia responsable.');
        }
        $part = $this->pdo->query("SELECT id FROM modulos WHERE slug = 'participante'")->fetchColumn();
        $mods = array_values(array_diff(array_map('intval', $this->pdo->query('SELECT id FROM modulos WHERE activo = 1')->fetchAll(PDO::FETCH_COLUMN)), [(int) $part]));
        $esperado = $this->pdo->prepare(
            'SELECT d.id, COUNT(pl.id) FROM dependencias d
             LEFT JOIN modulos m ON m.dependencia_id = d.id AND m.activo = 1 AND m.id IN (' . implode(',', $mods) . ')
             LEFT JOIN plantillas pl ON pl.modulo_id = m.id AND pl.activa = 1
             WHERE d.institucion_id = ? AND d.activo = 1 GROUP BY d.id'
        );
        $esperado->execute([(int) $inst]);

        $filas = (new DashboardMetricsService())->progresoPorDependencia((int) $inst, [$this->periodo], $mods);
        $reales = array_column($filas, 'total_requeridas', 'dependencia_id');

        self::assertEquals(array_map('intval', $esperado->fetchAll(PDO::FETCH_KEY_PAIR)), $reales);
        if (count(array_filter($reales)) > 1) {
            self::assertLessThan(array_sum($reales), max($reales), 'Ninguna dependencia debe recibir el universo completo cuando hay varias responsables.');
        }
    }

    // ---------- Utilidades ----------

    /** @return array<int, array<string,mixed>> por dependencia_id */
    private function avance(array $modulos, ?array $periodos = null, ?int $corte = null): array
    {
        $filas = (new DashboardMetricsService())->progresoPorDependencia($this->institucion, $periodos ?? [$this->periodo], $modulos, $corte);

        return array_column($filas, null, 'dependencia_id');
    }

    private function assertFila(array $fila, int $total, int $completadas, int $pendientes, int $conErrores, float $porcentaje): void
    {
        self::assertSame(
            ['total' => $total, 'completadas' => $completadas, 'pendientes' => $pendientes, 'con_errores' => $conErrores, 'porcentaje' => $porcentaje],
            ['total' => $fila['total_requeridas'], 'completadas' => $fila['completadas'], 'pendientes' => $fila['pendientes'], 'con_errores' => $fila['con_errores'], 'porcentaje' => $fila['porcentaje']],
            (string) $fila['dependencia_nombre']
        );
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = [$tabla, $id];

        return $id;
    }

    private function crearInstitucion(): int
    {
        $s = bin2hex(random_bytes(4));

        return $this->crear('instituciones', 'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (?, ?, 1)', ['I6-' . $s, 'Institución INC-006 ' . $s]);
    }

    private function crearDependencia(?int $institucion = null): int
    {
        return $this->crear('dependencias', 'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (?, ?, 1)',
            [$institucion ?? $this->institucion, 'Dependencia INC-006 ' . bin2hex(random_bytes(4))]);
    }

    private function crearModulo(?int $dependencia): int
    {
        $s = bin2hex(random_bytes(4));

        return $this->crear('modulos', 'INSERT INTO modulos (nombre, slug, activo, dependencia_id) VALUES (?, ?, 1, ?)', ['Módulo INC-006 ' . $s, 'inc006-' . $s, $dependencia]);
    }

    /** @return list<int> */
    private function crearPlantillas(int $modulo, int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $s = bin2hex(random_bytes(4));
            $ids[] = $this->crear('plantillas', 'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (?, ?, ?, 1)', [$modulo, 'Plantilla INC-006 ' . $s, 'inc006-' . $s]);
        }

        return $ids;
    }

    private function crearPeriodo(): int
    {
        return $this->crear('periodos', 'INSERT INTO periodos (nombre, anio, semestre, activo) VALUES (?, 2026, 1, 1)', ['I6-' . bin2hex(random_bytes(3))]);
    }

    private function carga(int $plantilla, int $dependencia, ?int $periodo = null, ?int $institucion = null): int
    {
        $version = $this->crear('plantilla_versiones', 'INSERT INTO plantilla_versiones (plantilla_id, version, activa) VALUES (?, ?, 1)', [$plantilla, 'i6-' . bin2hex(random_bytes(3))]);

        return $this->crear('cargas',
            'INSERT INTO cargas (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id, nombre_archivo_original, archivo_path)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$version, $periodo ?? $this->periodo, $this->usuario, $institucion ?? $this->institucion, $dependencia, $this->estadoCarga, 'inc006.xlsx', 'storage/uploads/inc006.xlsx']
        );
    }

    private function prevalidar(int $carga, string $estado, int $errores, int $advertencias = 0): int
    {
        return $this->crear('prevalidaciones',
            'INSERT INTO prevalidaciones (carga_id, user_id, estado, total_errores, total_advertencias, fecha_inicio, fecha_fin, version_motor)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW(), ?)',
            [$carga, $this->usuario, $estado, $errores, $advertencias, '1.2.0']
        );
    }
}
