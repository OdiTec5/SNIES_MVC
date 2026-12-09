<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\DashboardMetricsService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB de `DashboardMetricsService`
 * — Sprint "Dashboard institucional: calendario, semáforo, progreso y
 * estadísticas". Mismo patrón que `PlantillaCatalogoServiceTest`:
 * fixtures sintéticos propios (institución/dependencia/módulo/plantilla/
 * periodo/usuario/carga/prevalidación), con sufijos aleatorios para no
 * depender de datos reales ni colisionar con ellos, y limpieza completa
 * en tearDown() — nunca deja datos de prueba permanentes.
 */
class DashboardMetricsServiceTest extends TestCase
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
     * Una plantilla cuya carga más reciente tiene una prevalidación
     * COMPLETADA sin errores cuenta como completada; el total de
     * requeridas del módulo es el número de plantillas activas de ese
     * módulo (no inventa un criterio adicional de "obligatoriedad").
     */
    public function test_plantilla_con_ultima_prevalidacion_sin_errores_cuenta_como_completada(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertCount(1, $filas);
        self::assertSame(1, $filas[0]['total_requeridas']);
        self::assertSame(1, $filas[0]['completadas']);
        self::assertSame(0, $filas[0]['pendientes']);
        self::assertSame(0, $filas[0]['con_errores']);
        self::assertSame(100.0, $filas[0]['porcentaje']);
    }

    /**
     * Una plantilla cuya carga más reciente tiene una prevalidación
     * COMPLETADA con errores NO cuenta como completada — cuenta en
     * "con_errores".
     */
    public function test_plantilla_con_ultima_prevalidacion_con_errores_no_cuenta_como_completada(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 2);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(0, $filas[0]['completadas']);
        self::assertSame(1, $filas[0]['con_errores']);
        self::assertSame(0, $filas[0]['pendientes']);
    }

    /**
     * Fase 5, sprint "Tablas de referencia, administración de documentos
     * y reinicio visual del progreso" (corte por ID de carga desde el
     * sprint corrector "Revisión final...", ver docblock de
     * `ProgresoReinicioService`): una carga completada con `id` MENOR O
     * IGUAL al punto de corte debe tratarse como si no existiera para el
     * progreso — ni completada ni con error, "pendiente" (mismo
     * resultado que una plantilla sin ninguna carga). Las cargas y la
     * prevalidación NUNCA se tocan (siguen existiendo tal cual al final
     * de esta prueba, antes de que tearDown() las borre por ser fixtures
     * propios de la prueba, no por el punto de corte).
     */
    public function test_carga_anterior_al_punto_de_corte_no_cuenta_para_el_progreso(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        // Corte EXACTAMENTE en el id de esta carga: "se reinició después
        // de que esta carga se hizo" — equivalente real a lo que
        // ProgresoReinicioService::reiniciar() calcula (MAX(id) en el
        // momento del reinicio).
        $cargaIdCorte = $cargaId;

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']], $cargaIdCorte
        );

        self::assertSame(1, $filas[0]['total_requeridas'], 'La plantilla sigue siendo requerida: nada de esto afecta el catálogo de plantillas.');
        self::assertSame(0, $filas[0]['completadas']);
        self::assertSame(0, $filas[0]['con_errores']);
        self::assertSame(1, $filas[0]['pendientes']);
        self::assertSame(0.0, $filas[0]['porcentaje']);

        // La carga y su prevalidación siguen existiendo intactas en la BD.
        $cargaExiste = $this->pdo->prepare('SELECT COUNT(*) FROM cargas WHERE id = :id');
        $cargaExiste->execute(['id' => $cargaId]);
        self::assertSame(1, (int) $cargaExiste->fetchColumn(), 'El punto de corte nunca borra ni modifica cargas.');
    }

    /** Una carga POSTERIOR al punto de corte (id mayor) cuenta exactamente igual que sin ningún punto de corte. */
    public function test_carga_posterior_al_punto_de_corte_cuenta_normalmente(): void
    {
        $f = $this->fixtureBase();

        // Corte ANTES de crear la carga: cualquier id que exista ya en
        // cargas en este momento.
        $cargaIdCorte = (int) $this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM cargas')->fetchColumn();

        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        self::assertGreaterThan($cargaIdCorte, $cargaId, 'Precondición de la prueba: el id nuevo debe ser mayor al corte.');

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']], $cargaIdCorte
        );

        self::assertSame(1, $filas[0]['completadas']);
        self::assertSame(100.0, $filas[0]['porcentaje']);
    }

    /**
     * Auditoría "Revisión final...", comprobación #3: una carga creada en
     * el MISMO SEGUNDO que el reinicio no debe quedar excluida por
     * accidente. Con el corte por fecha/hora (DATETIME, precisión de
     * segundo) esto era ambiguo por diseño; con el corte por ID no lo es
     * en absoluto, porque nunca depende de ningún reloj: esta prueba fija
     * `created_at` de la carga al MISMO valor exacto (segundo a segundo)
     * que tendría el reinicio, y confirma que igual cuenta como
     * "posterior" porque su `id` es mayor al `cargaIdCorte` calculado
     * ANTES de crearla — exactamente el orden real de los hechos.
     */
    public function test_carga_creada_en_el_mismo_segundo_del_reinicio_no_se_excluye(): void
    {
        $f = $this->fixtureBase();
        $cargaIdCorte = (int) $this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM cargas')->fetchColumn();

        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);

        // Fuerza el mismo created_at (segundo exacto) que tendría el
        // "ahora" del reinicio, para reproducir la colisión de segundo.
        $ahora = $this->ahoraSegunBaseDeDatos()->format('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE cargas SET created_at = :fecha WHERE id = :id')
            ->execute(['fecha' => $ahora, 'id' => $cargaId]);

        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']], $cargaIdCorte
        );

        self::assertSame(1, $filas[0]['completadas'], 'Una carga del mismo segundo del reinicio, pero con id mayor al corte, debe contar.');
    }

    /** `totales()` y `progresoPorDependencia()` deben respetar el mismo punto de corte. */
    public function test_totales_y_progreso_por_dependencia_respetan_el_punto_de_corte(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $cargaIdCorte = $cargaId;
        $metrics = new DashboardMetricsService();

        $totales = $metrics->totales($f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']], $cargaIdCorte);
        self::assertSame(0, $totales['completadas']);
        self::assertSame(0.0, $totales['porcentaje']);

        $porDependencia = $metrics->progresoPorDependencia($f['institucion_id'], [$f['periodo_id']], [$f['modulo_id']], $cargaIdCorte);
        $filaDependencia = current(array_filter($porDependencia, static fn (array $d) => $d['dependencia_id'] === $f['dependencia_id']));
        self::assertNotFalse($filaDependencia);
        self::assertSame(0, $filaDependencia['completadas']);
    }

    /**
     * Una plantilla sin ninguna carga cuenta como "pendiente", nunca
     * como completada ni con error.
     */
    public function test_plantilla_sin_carga_cuenta_como_pendiente(): void
    {
        $f = $this->fixtureBase();
        $this->crearPlantilla($f['modulo_id']);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(1, $filas[0]['total_requeridas']);
        self::assertSame(0, $filas[0]['completadas']);
        self::assertSame(1, $filas[0]['pendientes']);
        self::assertSame(0, $filas[0]['con_errores']);
    }

    /**
     * Requisito explícito del encargo: volver a cargar un archivo que
     * antes había quedado completo, y que la nueva prevalidación tenga
     * errores, hace que la plantilla DEJE de contar como completada —
     * solo se mira la carga más reciente, nunca el historial completo.
     */
    public function test_una_nueva_carga_con_errores_despues_de_un_exito_anterior_le_hace_perder_el_estado_completada(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);

        $cargaVieja = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaVieja, 'COMPLETADA', totalErrores: 0);

        // La nueva carga debe quedar con un created_at posterior real.
        sleep(1);
        $cargaNueva = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaNueva, 'COMPLETADA', totalErrores: 1);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(0, $filas[0]['completadas'], 'La carga más reciente (con errores) debe prevalecer.');
        self::assertSame(1, $filas[0]['con_errores']);
    }

    /**
     * Dos prevalidaciones para la MISMA carga (reintento): solo la más
     * reciente de las dos decide el estado de la plantilla.
     */
    public function test_entre_dos_prevalidaciones_de_la_misma_carga_solo_cuenta_la_mas_reciente(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);

        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 3);
        sleep(1);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(1, $filas[0]['completadas']);
        self::assertSame(0, $filas[0]['con_errores']);
    }

    /**
     * Una carga de OTRA dependencia no debe contarse en el progreso de
     * la dependencia consultada — aislamiento de datos (sección 5 del
     * encargo: "no mostrar datos de otras dependencias").
     */
    public function test_una_carga_de_otra_dependencia_no_se_cuenta(): void
    {
        $f = $this->fixtureBase();
        $otraDependenciaId = $this->crearDependencia($f['institucion_id']);
        $plantillaId = $this->crearPlantilla($f['modulo_id']);

        $cargaId = $this->crearCarga($f, $plantillaId, dependenciaId: $otraDependenciaId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(0, $filas[0]['completadas'], 'La carga pertenece a otra dependencia, no debe contar aquí.');
        self::assertSame(1, $filas[0]['pendientes']);
    }

    /**
     * Una carga de un periodo FUERA del alcance indicado no se cuenta.
     */
    public function test_una_carga_de_un_periodo_fuera_de_alcance_no_se_cuenta(): void
    {
        $f = $this->fixtureBase();
        $otroPeriodoId = $this->crearPeriodo();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);

        $cargaId = $this->crearCarga($f, $plantillaId, periodoId: $otroPeriodoId);
        $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 0);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id']]
        );

        self::assertSame(0, $filas[0]['completadas']);
        self::assertSame(1, $filas[0]['pendientes']);
    }

    /**
     * `totales()` suma correctamente a través de dos módulos distintos
     * en el mismo alcance.
     */
    public function test_totales_suma_a_traves_de_varios_modulos(): void
    {
        $f = $this->fixtureBase();
        $moduloB = $this->crearModulo();

        $plantillaA = $this->crearPlantilla($f['modulo_id']);
        $cargaA = $this->crearCarga($f, $plantillaA);
        $this->crearPrevalidacion($cargaA, 'COMPLETADA', totalErrores: 0);

        $this->crearPlantilla($moduloB); // pendiente, sin carga

        $totales = (new DashboardMetricsService())->totales(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']], [$f['modulo_id'], $moduloB]
        );

        self::assertSame(2, $totales['total_requeridas']);
        self::assertSame(1, $totales['completadas']);
        self::assertSame(1, $totales['pendientes']);
        self::assertSame(50.0, $totales['porcentaje']);
    }

    /**
     * `progresoPorDependencia()` distingue correctamente dos
     * dependencias con avances distintos. INC-006: cada una responde por
     * las plantillas de SU módulo (antes ambas compartían la misma
     * plantilla porque el cálculo cruzaba todas las plantillas con todas
     * las dependencias).
     */
    public function test_progresoPorDependencia_distingue_dependencias_con_avances_distintos(): void
    {
        $f = $this->fixtureBase();
        $otraDependenciaId = $this->crearDependencia($f['institucion_id']);
        $moduloOtra = $this->crearModulo($otraDependenciaId);
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $this->crearPlantilla($moduloOtra);

        $cargaDepA = $this->crearCarga($f, $plantillaId);
        $this->crearPrevalidacion($cargaDepA, 'COMPLETADA', totalErrores: 0);

        // La otra dependencia no tiene ninguna carga: debe quedar pendiente.

        $filas = (new DashboardMetricsService())->progresoPorDependencia(
            $f['institucion_id'], [$f['periodo_id']], [$f['modulo_id'], $moduloOtra]
        );

        $filaA = $this->buscarPorDependencia($filas, $f['dependencia_id']);
        $filaOtra = $this->buscarPorDependencia($filas, $otraDependenciaId);

        self::assertNotNull($filaA);
        self::assertNotNull($filaOtra);
        self::assertSame(1, $filaA['completadas']);
        self::assertSame(0, $filaOtra['completadas']);
        self::assertSame(1, $filaOtra['pendientes']);
    }

    /**
     * `erroresPorCategoria()` agrupa correctamente y SOLO cuenta la
     * prevalidación más reciente de cada carga (no duplica errores de
     * un intento anterior ya corregido).
     */
    public function test_erroresPorCategoria_solo_cuenta_la_prevalidacion_mas_reciente(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $cargaId = $this->crearCarga($f, $plantillaId);

        $prevViejaId = $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 1);
        $this->crearDetalle($prevViejaId, 'error', 'estructura');

        sleep(1);
        $prevNuevaId = $this->crearPrevalidacion($cargaId, 'COMPLETADA', totalErrores: 1);
        $this->crearDetalle($prevNuevaId, 'error', 'formato');

        $categorias = (new DashboardMetricsService())->erroresPorCategoria(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']]
        );

        $porCategoria = [];
        foreach ($categorias as $fila) {
            $porCategoria[$fila['categoria']] = $fila['total'];
        }

        self::assertArrayNotHasKey('estructura', $porCategoria, 'El error de la prevalidación vieja no debe contarse.');
        self::assertSame(1, $porCategoria['formato'] ?? null);
    }

    /**
     * Sin ningún periodo en alcance, el servicio devuelve ceros en vez
     * de interpretar "sin filtro" como "todos los periodos" (evitaría
     * contar fuera de los periodos vigentes por accidente).
     */
    public function test_sin_periodos_en_alcance_devuelve_todo_en_cero(): void
    {
        $f = $this->fixtureBase();
        $this->crearPlantilla($f['modulo_id']);

        $filas = (new DashboardMetricsService())->progresoPorModulo(
            $f['institucion_id'], $f['dependencia_id'], [], [$f['modulo_id']]
        );

        self::assertSame(0, $filas[0]['total_requeridas']);
    }

    /**
     * `cargasPorEstado()` incluye TODOS los estados del catálogo, con 0
     * en los que no tuvieron actividad, y cuenta correctamente las que
     * sí la tuvieron.
     */
    public function test_cargasPorEstado_incluye_todos_los_estados_y_cuenta_correctamente(): void
    {
        $f = $this->fixtureBase();
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $this->crearCarga($f, $plantillaId);

        $filas = (new DashboardMetricsService())->cargasPorEstado(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']]
        );

        $porEstado = [];
        foreach ($filas as $fila) {
            $porEstado[$fila['estado']] = $fila['total'];
        }

        self::assertArrayHasKey('Pendiente', $porEstado);
        self::assertArrayHasKey('Prevalidada', $porEstado);
        self::assertSame(1, $porEstado['Prevalidada'] ?? null, 'La carga creada se dejó en estado "Prevalidada".');
        self::assertSame(0, $porEstado['Con errores'] ?? null);
    }

    public function test_cargasPorEstado_no_cuenta_cargas_de_otra_dependencia(): void
    {
        $f = $this->fixtureBase();
        $otraDependenciaId = $this->crearDependencia($f['institucion_id']);
        $plantillaId = $this->crearPlantilla($f['modulo_id']);
        $this->crearCarga($f, $plantillaId, dependenciaId: $otraDependenciaId);

        $filas = (new DashboardMetricsService())->cargasPorEstado(
            $f['institucion_id'], $f['dependencia_id'], [$f['periodo_id']]
        );

        $total = array_sum(array_column($filas, 'total'));
        self::assertSame(0, $total);
    }

    // ===================== Helpers =====================

    /**
     * @param list<array{dependencia_id:int,...}> $filas
     */
    private function buscarPorDependencia(array $filas, int $dependenciaId): ?array
    {
        foreach ($filas as $fila) {
            if ($fila['dependencia_id'] === $dependenciaId) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * @return array{institucion_id:int,dependencia_id:int,modulo_id:int,periodo_id:int,user_id:int,estado_id:int}
     */
    private function fixtureBase(): array
    {
        $institucionId = $this->crearInstitucion();
        $dependenciaId = $this->crearDependencia($institucionId);
        // INC-006: el módulo del fixture es responsabilidad de su dependencia
        // (`modulos.dependencia_id`), igual que en la configuración real.
        $moduloId = $this->crearModulo($dependenciaId);
        $periodoId = $this->crearPeriodo();
        $userId = $this->crearUsuario($institucionId, $dependenciaId);
        $estadoId = $this->obtenerOCrearEstado('Prevalidada');

        return [
            'institucion_id' => $institucionId,
            'dependencia_id' => $dependenciaId,
            'modulo_id' => $moduloId,
            'periodo_id' => $periodoId,
            'user_id' => $userId,
            'estado_id' => $estadoId,
        ];
    }

    private function crearInstitucion(): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('instituciones',
            "INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)",
            ['codigo' => 'DASH-' . $sufijo, 'nombre' => 'Institucion Dashboard Prueba ' . $sufijo]
        );
    }

    private function crearDependencia(int $institucionId): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)',
            ['institucion_id' => $institucionId, 'nombre' => 'Dependencia Dashboard Prueba ' . $sufijo]
        );
    }

    private function crearModulo(?int $dependenciaId = null): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo, dependencia_id) VALUES (:nombre, :slug, 1, :dependencia_id)',
            ['nombre' => 'Modulo Dashboard Prueba ' . $sufijo, 'slug' => 'modulo-dashboard-prueba-' . $sufijo, 'dependencia_id' => $dependenciaId]
        );
    }

    private function crearPlantilla(int $moduloId): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            [
                'modulo_id' => $moduloId,
                'nombre' => 'Plantilla Dashboard Prueba ' . $sufijo,
                'slug' => 'plantilla-dashboard-prueba-' . $sufijo,
            ]
        );
    }

    private function crearVersion(int $plantillaId): int
    {
        $sufijo = bin2hex(random_bytes(3));

        return $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, activa) VALUES (:plantilla_id, :version, 1)",
            ['plantilla_id' => $plantillaId, 'version' => '1.0-' . $sufijo]
        );
    }

    private function crearPeriodo(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        return $this->crear('periodos',
            'INSERT INTO periodos (nombre, anio, semestre, activo) VALUES (:nombre, 2026, 1, 1)',
            ['nombre' => 'DASH-' . $sufijo]
        );
    }

    private function crearUsuario(int $institucionId, int $dependenciaId): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('users',
            'INSERT INTO users (institucion_id, dependencia_id, nombre, email, password, activo)
             VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, 1)',
            [
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'nombre' => 'Usuario Dashboard Prueba ' . $sufijo,
                'email' => "dashboard-prueba-$sufijo@example.test",
                'password' => password_hash('x', PASSWORD_DEFAULT),
            ]
        );
    }

    /**
     * NOW() real de la base de datos — ver el comentario en las pruebas
     * del punto de corte (Fase 5) para por qué no se usa `new
     * \DateTimeImmutable('now')` de PHP directamente en esta prueba CLI.
     */
    private function ahoraSegunBaseDeDatos(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->pdo->query('SELECT NOW()')->fetchColumn());
    }

    private function obtenerOCrearEstado(string $nombre): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM estados WHERE nombre = :nombre');
        $stmt->execute(['nombre' => $nombre]);
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        return $this->crear('estados', 'INSERT INTO estados (nombre) VALUES (:nombre)', ['nombre' => $nombre]);
    }

    /**
     * @param array{institucion_id:int,dependencia_id:int,periodo_id:int,user_id:int,estado_id:int} $f
     */
    private function crearCarga(array $f, int $plantillaId, ?int $dependenciaId = null, ?int $periodoId = null): int
    {
        $versionId = $this->crearVersion($plantillaId);
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id,
                 nombre_archivo_original, archivo_path)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id, :estado_id,
                 :nombre_archivo_original, :archivo_path)',
            [
                'plantilla_version_id' => $versionId,
                'periodo_id' => $periodoId ?? $f['periodo_id'],
                'user_id' => $f['user_id'],
                'institucion_id' => $f['institucion_id'],
                'dependencia_id' => $dependenciaId ?? $f['dependencia_id'],
                'estado_id' => $f['estado_id'],
                'nombre_archivo_original' => 'dashboard_prueba_' . $sufijo . '.xlsx',
                'archivo_path' => 'storage/uploads/dashboard_prueba_' . $sufijo . '.xlsx',
            ]
        );
    }

    private function crearPrevalidacion(int $cargaId, string $estado, int $totalErrores): int
    {
        $stmt = $this->pdo->prepare('SELECT user_id FROM cargas WHERE id = :id');
        $stmt->execute(['id' => $cargaId]);
        $userId = (int) $stmt->fetchColumn();

        return $this->crear('prevalidaciones',
            'INSERT INTO prevalidaciones (carga_id, user_id, estado, total_errores, fecha_inicio, fecha_fin)
             VALUES (:carga_id, :user_id, :estado, :total_errores, NOW(), NOW())',
            ['carga_id' => $cargaId, 'user_id' => $userId, 'estado' => $estado, 'total_errores' => $totalErrores]
        );
    }

    private function crearDetalle(int $prevalidacionId, string $tipo, string $categoria): int
    {
        return $this->crear('prevalidacion_detalles',
            'INSERT INTO prevalidacion_detalles (prevalidacion_id, tipo, codigo, categoria, mensaje)
             VALUES (:prevalidacion_id, :tipo, :codigo, :categoria, :mensaje)',
            [
                'prevalidacion_id' => $prevalidacionId,
                'tipo' => $tipo,
                'codigo' => 'PRUEBA',
                'categoria' => $categoria,
                'mensaje' => 'Error de prueba',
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
