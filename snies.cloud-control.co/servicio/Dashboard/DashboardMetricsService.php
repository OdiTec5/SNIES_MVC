<?php

declare(strict_types=1);

namespace Servicio\Dashboard;

use Nucleo\Database;

/**
 * Consultas reales (Sprint "Dashboard institucional") que alimentan el
 * progreso de plantillas, las estadísticas y los gráficos del panel —
 * nunca cálculos en la vista, nunca datos ficticios. Ver auditoría
 * previa del sprint (informe final) para la relación completa de tablas
 * usadas.
 *
 * Definición de "plantilla completada" (igual en todos los métodos):
 * su carga MÁS RECIENTE (de las que caen en el alcance de institución/
 * dependencia/periodos indicado) tiene una prevalidación cuyo estado es
 * COMPLETADA y total_errores = 0. Si la carga más reciente tiene una
 * prevalidación con errores (o no se ha prevalidado todavía), esa
 * plantilla NO cuenta como completada — así que volver a cargar un
 * archivo con errores después de un éxito anterior SÍ le hace perder el
 * estado "completada" (exigencia explícita del encargo). Solo se mira
 * la carga más reciente por plantilla (y por dependencia, cuando se
 * agrupa por dependencia): las cargas históricas anteriores no se
 * cuentan aparte, para no duplicar conteos.
 *
 * "Plantillas requeridas" de un módulo = sus plantillas activas
 * (`plantillas.activa = 1`) — no existe en el esquema ningún otro
 * criterio de "obligatoriedad" por dependencia o usuario (confirmado en
 * la auditoría previa); es el mismo criterio que ya usa
 * `PlantillaCatalogoService::estadisticasGlobales()`.
 */
class DashboardMetricsService
{
    /**
     * Progreso por módulo, acotado opcionalmente a institución,
     * dependencia y lista de módulos autorizados. $periodoIds vacío
     * significa "ningún periodo en alcance" (nunca se interpreta como
     * "todos" — evita contar cargas fuera del periodo vigente por
     * accidente).
     *
     * $cargaIdCorte (Fase 5, sprint "Tablas de referencia..."; cambiado
     * de fecha/hora a ID de carga en el sprint corrector "Revisión
     * final..." — ver el docblock de `ProgresoReinicioService` para la
     * justificación completa: evita la ambigüedad de zona horaria y la
     * colisión de segundo que tenía un corte por fecha/hora): cuando no
     * es `null`, cualquier carga con `id` MENOR O IGUAL a ese valor se
     * ignora por completo al determinar cuál es la carga MÁS RECIENTE de
     * cada plantilla (ver `filasPlantillas()`) — así una plantilla sin
     * cargas posteriores al reinicio aparece como "pendiente" (0
     * completadas), aunque su carga histórica anterior siga intacta en
     * la base de datos y siga siendo consultable en el histórico/
     * reportes. `null` (comportamiento por defecto, sin reiniciar nunca)
     * reproduce exactamente el cálculo anterior a esta fase.
     *
     * @param list<int> $periodoIds
     * @param list<int>|null $moduloIds null = todos los módulos activos
     * @return list<array{modulo_id:int,modulo_nombre:string,modulo_slug:string,total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}>
     */
    public function progresoPorModulo(
        ?int $institucionId,
        ?int $dependenciaId,
        array $periodoIds,
        ?array $moduloIds,
        ?int $cargaIdCorte = null
    ): array {
        $modulos = $this->modulosActivos($moduloIds);

        if ($modulos === [] || $periodoIds === []) {
            return array_map(fn (array $m): array => $this->filaVacia($m), $modulos);
        }

        $idsModulo = array_map(static fn (array $m): int => (int) $m['id'], $modulos);
        $filas = $this->filasPlantillas($institucionId, $dependenciaId, $periodoIds, $idsModulo, $cargaIdCorte);

        $porModulo = [];
        foreach ($filas as $fila) {
            $porModulo[(int) $fila['modulo_id']][] = $fila;
        }

        $resultado = [];
        foreach ($modulos as $modulo) {
            $resultado[] = $this->agregar($modulo, $porModulo[(int) $modulo['id']] ?? []);
        }

        return $resultado;
    }

    /**
     * Totales consolidados (suma de todos los módulos en alcance) — para
     * las tarjetas de resumen y el gráfico "completadas vs. pendientes".
     *
     * @param list<int> $periodoIds
     * @param list<int>|null $moduloIds
     * @return array{total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}
     */
    public function totales(
        ?int $institucionId,
        ?int $dependenciaId,
        array $periodoIds,
        ?array $moduloIds,
        ?int $cargaIdCorte = null
    ): array {
        $porModulo = $this->progresoPorModulo($institucionId, $dependenciaId, $periodoIds, $moduloIds, $cargaIdCorte);

        $total = 0;
        $completadas = 0;
        $pendientes = 0;
        $conErrores = 0;

        foreach ($porModulo as $fila) {
            $total += $fila['total_requeridas'];
            $completadas += $fila['completadas'];
            $pendientes += $fila['pendientes'];
            $conErrores += $fila['con_errores'];
        }

        return [
            'total_requeridas' => $total,
            'completadas' => $completadas,
            'pendientes' => $pendientes,
            'con_errores' => $conErrores,
            'porcentaje' => $total > 0 ? round(($completadas / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * Avance por dependencia (vista consolidada del administrador): para
     * cada dependencia activa de la institución, su progreso sumado a
     * través de los módulos en alcance — permite identificar qué
     * dependencias tienen retrasos.
     *
     * INC-006: el total de cada dependencia son las plantillas activas de
     * los módulos en alcance cuya dependencia responsable
     * (`modulos.dependencia_id`) es ella; una dependencia sin módulos
     * asignados queda en 0 (0 %). El estado de cada plantilla sale de la
     * carga más reciente hecha por ESA dependencia (las de otra dependencia
     * no cuentan) y de la prevalidación más reciente de esa carga.
     *
     * @param list<int> $periodoIds
     * @param list<int>|null $moduloIds
     * @return list<array{dependencia_id:int,dependencia_nombre:string,total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}>
     */
    public function progresoPorDependencia(
        int $institucionId,
        array $periodoIds,
        ?array $moduloIds,
        ?int $cargaIdCorte = null
    ): array {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT id, nombre FROM dependencias WHERE institucion_id = :institucion_id AND activo = 1 ORDER BY nombre ASC'
        );
        $stmt->execute(['institucion_id' => $institucionId]);
        $dependencias = $stmt->fetchAll();

        if ($dependencias === [] || $periodoIds === []) {
            return array_map(static fn (array $d): array => [
                'dependencia_id' => (int) $d['id'],
                'dependencia_nombre' => (string) $d['nombre'],
                'total_requeridas' => 0,
                'completadas' => 0,
                'pendientes' => 0,
                'con_errores' => 0,
                'porcentaje' => 0.0,
            ], $dependencias);
        }

        $modulos = $this->modulosActivos($moduloIds);
        $idsModulo = array_map(static fn (array $m): int => (int) $m['id'], $modulos);

        if ($idsModulo === []) {
            return array_map(static fn (array $d): array => [
                'dependencia_id' => (int) $d['id'],
                'dependencia_nombre' => (string) $d['nombre'],
                'total_requeridas' => 0,
                'completadas' => 0,
                'pendientes' => 0,
                'con_errores' => 0,
                'porcentaje' => 0.0,
            ], $dependencias);
        }

        $marcadoresModulo = implode(',', array_fill(0, count($idsModulo), '?'));
        $marcadoresPeriodo = implode(',', array_fill(0, count($periodoIds), '?'));

        // Portable (MySQL 5.5+/MariaDB, sin funciones de ventana): "la carga
        // más reciente" y "la prevalidación más reciente" se resuelven con
        // subconsultas correlacionadas + LIMIT 1 en lugar de ROW_NUMBER().
        $condCargaSql = 'c.institucion_id = ? AND c.periodo_id IN (' . $marcadoresPeriodo . ')'
            . ($cargaIdCorte !== null ? ' AND c.id > ?' : '');
        $condCarga2Sql = preg_replace('/\bc\./', 'c2.', $condCargaSql);

        // INC-006: cada dependencia responde SOLO por las plantillas de los
        // módulos de los que es responsable (`modulos.dependencia_id`; una
        // dependencia puede tener varios módulos y cada plantilla pertenece
        // a un único módulo, así que no hay duplicados). Antes era un
        // CROSS JOIN con todas las plantillas activas: todas las
        // dependencias compartían el mismo total global. El acceso
        // (`usuario_modulo`) es autorización, no responsabilidad de reporte.
        $sql = "SELECT d.id AS dependencia_id, pl.id AS plantilla_id,
                       up.estado AS prevalidacion_estado, up.total_errores
                FROM dependencias d
                INNER JOIN modulos m ON m.dependencia_id = d.id
                INNER JOIN plantillas pl ON pl.modulo_id = m.id
                LEFT JOIN (
                    SELECT c.dependencia_id, pv.plantilla_id, c.id AS carga_id
                    FROM cargas c
                    INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
                    WHERE {$condCargaSql}
                      AND c.id = (
                          SELECT c2.id
                          FROM cargas c2
                          INNER JOIN plantilla_versiones pv2 ON pv2.id = c2.plantilla_version_id
                          WHERE c2.dependencia_id <=> c.dependencia_id
                            AND pv2.plantilla_id = pv.plantilla_id
                            AND {$condCarga2Sql}
                          ORDER BY c2.created_at DESC, c2.id DESC
                          LIMIT 1
                      )
                ) uc ON uc.dependencia_id = d.id AND uc.plantilla_id = pl.id
                LEFT JOIN (
                    SELECT p.carga_id, p.estado, p.total_errores
                    FROM prevalidaciones p
                    WHERE p.id = (
                        SELECT p2.id FROM prevalidaciones p2
                        WHERE p2.carga_id = p.carga_id
                        ORDER BY p2.created_at DESC, p2.id DESC
                        LIMIT 1
                    )
                ) up ON up.carga_id = uc.carga_id
                WHERE d.institucion_id = ? AND d.activo = 1 AND pl.activa = 1 AND pl.modulo_id IN ({$marcadoresModulo})";

        $paramsCarga = array_merge([$institucionId], $periodoIds, $cargaIdCorte !== null ? [$cargaIdCorte] : []);
        $parametros = array_merge(
            $paramsCarga,
            $paramsCarga,
            [$institucionId],
            $idsModulo
        );

        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);
        $filas = $stmt->fetchAll();

        $porDependencia = [];
        foreach ($filas as $fila) {
            $porDependencia[(int) $fila['dependencia_id']][] = $fila;
        }

        $resultado = [];
        foreach ($dependencias as $dependencia) {
            $depId = (int) $dependencia['id'];
            $filasDep = $porDependencia[$depId] ?? [];

            $total = count($filasDep);
            $completadas = 0;
            $conErrores = 0;

            foreach ($filasDep as $fila) {
                $estadoFila = $this->clasificar($fila['prevalidacion_estado'], $fila['total_errores']);
                if ($estadoFila === 'completada') {
                    $completadas++;
                } elseif ($estadoFila === 'con_error') {
                    $conErrores++;
                }
            }

            $resultado[] = [
                'dependencia_id' => $depId,
                'dependencia_nombre' => (string) $dependencia['nombre'],
                'total_requeridas' => $total,
                'completadas' => $completadas,
                'pendientes' => $total - $completadas - $conErrores,
                'con_errores' => $conErrores,
                'porcentaje' => $total > 0 ? round(($completadas / $total) * 100, 1) : 0.0,
            ];
        }

        return $resultado;
    }

    /**
     * Errores encontrados por categoría de validación — SOLO de la
     * prevalidación más reciente de cada carga en alcance (mismo
     * criterio de "no duplicar" que el resto del servicio): una carga
     * corregida y vuelta a prevalidar ya no aporta los errores de su
     * intento anterior.
     *
     * @param list<int> $periodoIds
     * @return list<array{categoria:string,total:int}>
     */
    public function erroresPorCategoria(?int $institucionId, ?int $dependenciaId, array $periodoIds): array
    {
        if ($periodoIds === []) {
            return [];
        }

        $pdo = Database::getConnection();
        $marcadoresPeriodo = implode(',', array_fill(0, count($periodoIds), '?'));
        $condiciones = ['c.periodo_id IN (' . $marcadoresPeriodo . ')'];
        $parametros = $periodoIds;

        if ($institucionId !== null) {
            $condiciones[] = 'c.institucion_id = ?';
            $parametros[] = $institucionId;
        }

        if ($dependenciaId !== null) {
            $condiciones[] = 'c.dependencia_id = ?';
            $parametros[] = $dependenciaId;
        }

        $sql = 'SELECT pd.categoria, COUNT(*) AS total
                FROM cargas c
                INNER JOIN prevalidaciones up ON up.carga_id = c.id
                    AND up.id = (
                        SELECT p2.id FROM prevalidaciones p2
                        WHERE p2.carga_id = c.id
                        ORDER BY p2.created_at DESC, p2.id DESC
                        LIMIT 1
                    )
                INNER JOIN prevalidacion_detalles pd ON pd.prevalidacion_id = up.id AND pd.tipo = \'error\'
                WHERE ' . implode(' AND ', $condiciones) . '
                GROUP BY pd.categoria
                ORDER BY total DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);

        return array_map(
            static fn (array $f): array => ['categoria' => (string) $f['categoria'], 'total' => (int) $f['total']],
            $stmt->fetchAll()
        );
    }

    /**
     * Cargas realizadas en el alcance indicado, agrupadas por su estado
     * actual (Pendiente/En proceso/Prevalidada/Con errores) — para el
     * gráfico "Cargas realizadas durante el periodo". Incluye los
     * estados sin ninguna carga (total 0), para que el gráfico siempre
     * muestre el catálogo completo de estados, no solo los que tuvieron
     * actividad.
     *
     * @param list<int> $periodoIds
     * @return list<array{estado:string,color:?string,total:int}>
     */
    public function cargasPorEstado(?int $institucionId, ?int $dependenciaId, array $periodoIds): array
    {
        $pdo = Database::getConnection();

        $estados = $pdo->query('SELECT id, nombre, color FROM estados ORDER BY id ASC')->fetchAll();

        if ($periodoIds === []) {
            return array_map(
                static fn (array $e): array => ['estado' => (string) $e['nombre'], 'color' => $e['color'], 'total' => 0],
                $estados
            );
        }

        $condiciones = ['periodo_id IN (' . implode(',', array_fill(0, count($periodoIds), '?')) . ')'];
        $parametros = $periodoIds;

        if ($institucionId !== null) {
            $condiciones[] = 'institucion_id = ?';
            $parametros[] = $institucionId;
        }

        if ($dependenciaId !== null) {
            $condiciones[] = 'dependencia_id = ?';
            $parametros[] = $dependenciaId;
        }

        $stmt = $pdo->prepare(
            'SELECT estado_id, COUNT(*) AS total FROM cargas WHERE ' . implode(' AND ', $condiciones) . ' GROUP BY estado_id'
        );
        $stmt->execute($parametros);

        $totalesPorEstado = [];
        foreach ($stmt->fetchAll() as $fila) {
            $totalesPorEstado[(int) $fila['estado_id']] = (int) $fila['total'];
        }

        return array_map(
            static fn (array $e): array => [
                'estado' => (string) $e['nombre'],
                'color' => $e['color'],
                'total' => $totalesPorEstado[(int) $e['id']] ?? 0,
            ],
            $estados
        );
    }

    /**
     * Evolución mensual de cargas y prevalidaciones (actividad real, sin
     * deduplicar por plantilla: aquí interesa el volumen de trabajo, no
     * el estado actual) para los últimos `$meses` meses, incluido el
     * actual.
     *
     * @return list<array{mes:string,cargas:int,prevalidaciones:int}>
     */
    public function evolucionCargas(?int $institucionId, ?int $dependenciaId, \DateTimeImmutable $hoy, int $meses = 6): array
    {
        $pdo = Database::getConnection();

        $condicionesCargas = [];
        $parametrosCargas = [];
        if ($institucionId !== null) {
            $condicionesCargas[] = 'institucion_id = ?';
            $parametrosCargas[] = $institucionId;
        }
        if ($dependenciaId !== null) {
            $condicionesCargas[] = 'dependencia_id = ?';
            $parametrosCargas[] = $dependenciaId;
        }
        $whereCargas = $condicionesCargas === [] ? '' : ' WHERE ' . implode(' AND ', $condicionesCargas);

        $cargasPorMes = $this->contarPorMes($pdo, 'cargas', $whereCargas, $parametrosCargas);

        $condicionesPrev = [];
        $parametrosPrev = [];
        $join = '';
        if ($institucionId !== null || $dependenciaId !== null) {
            $join = ' INNER JOIN cargas c ON c.id = prevalidaciones.carga_id';
            if ($institucionId !== null) {
                $condicionesPrev[] = 'c.institucion_id = ?';
                $parametrosPrev[] = $institucionId;
            }
            if ($dependenciaId !== null) {
                $condicionesPrev[] = 'c.dependencia_id = ?';
                $parametrosPrev[] = $dependenciaId;
            }
        }
        $wherePrev = $condicionesPrev === [] ? '' : ' WHERE ' . implode(' AND ', $condicionesPrev);

        $prevalidacionesPorMes = $this->contarPorMes($pdo, 'prevalidaciones', $wherePrev, $parametrosPrev, $join);

        $resultado = [];
        for ($i = $meses - 1; $i >= 0; $i--) {
            $mes = $hoy->modify("first day of -{$i} month")->format('Y-m');
            $resultado[] = [
                'mes' => $mes,
                'cargas' => $cargasPorMes[$mes] ?? 0,
                'prevalidaciones' => $prevalidacionesPorMes[$mes] ?? 0,
            ];
        }

        return $resultado;
    }

    /**
     * @return array<string,int> clave 'Y-m' => total
     */
    private function contarPorMes(\PDO $pdo, string $tabla, string $where, array $parametros, string $join = ''): array
    {
        $alias = $tabla === 'cargas' ? '' : $tabla . '.';
        $sql = "SELECT DATE_FORMAT({$alias}created_at, '%Y-%m') AS mes, COUNT(*) AS total
                FROM {$tabla}{$join}{$where}
                GROUP BY mes";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);

        $resultado = [];
        foreach ($stmt->fetchAll() as $fila) {
            $resultado[(string) $fila['mes']] = (int) $fila['total'];
        }

        return $resultado;
    }

    /**
     * Filas a nivel de plantilla (estado de su carga más reciente en
     * alcance), para `progresoPorModulo()`/`totales()`. Una sola
     * consulta (con ventanas, nunca una consulta por plantilla dentro de
     * un ciclo).
     *
     * @param list<int> $periodoIds
     * @param list<int> $moduloIds
     * @return list<array{plantilla_id:int,modulo_id:int,prevalidacion_estado:?string,total_errores:?int}>
     */
    private function filasPlantillas(
        ?int $institucionId,
        ?int $dependenciaId,
        array $periodoIds,
        array $moduloIds,
        ?int $cargaIdCorte = null
    ): array {
        $pdo = Database::getConnection();

        $condicionesCarga = ['c.periodo_id IN (' . implode(',', array_fill(0, count($periodoIds), '?')) . ')'];
        $parametrosCarga = $periodoIds;

        if ($institucionId !== null) {
            $condicionesCarga[] = 'c.institucion_id = ?';
            $parametrosCarga[] = $institucionId;
        }

        if ($dependenciaId !== null) {
            $condicionesCarga[] = 'c.dependencia_id = ?';
            $parametrosCarga[] = $dependenciaId;
        }

        // Fase 5, sprint "Tablas de referencia..." (corte por ID de carga
        // desde el sprint corrector "Revisión final...", ver docblock de
        // ProgresoReinicioService): ignora cualquier carga con id <= al
        // punto de corte al determinar cuál es la MÁS RECIENTE de cada
        // plantilla — ver docblock de `progresoPorModulo()`. `null` (por
        // defecto) no agrega ninguna condición y reproduce el cálculo
        // histórico exacto.
        if ($cargaIdCorte !== null) {
            $condicionesCarga[] = 'c.id > ?';
            $parametrosCarga[] = $cargaIdCorte;
        }

        $marcadoresModulo = implode(',', array_fill(0, count($moduloIds), '?'));

        // Portable (sin funciones de ventana): ver nota en progresoPorDependencia().
        $condCargaSql = implode(' AND ', $condicionesCarga);
        $condCarga2Sql = preg_replace('/\bc\./', 'c2.', $condCargaSql);

        $sql = 'SELECT pl.id AS plantilla_id, pl.modulo_id,
                       up.estado AS prevalidacion_estado, up.total_errores
                FROM plantillas pl
                LEFT JOIN (
                    SELECT c.id AS carga_id, pv.plantilla_id
                    FROM cargas c
                    INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
                    WHERE ' . $condCargaSql . '
                      AND c.id = (
                          SELECT c2.id
                          FROM cargas c2
                          INNER JOIN plantilla_versiones pv2 ON pv2.id = c2.plantilla_version_id
                          WHERE pv2.plantilla_id = pv.plantilla_id
                            AND ' . $condCarga2Sql . '
                          ORDER BY c2.created_at DESC, c2.id DESC
                          LIMIT 1
                      )
                ) uc ON uc.plantilla_id = pl.id
                LEFT JOIN (
                    SELECT p.carga_id, p.estado, p.total_errores
                    FROM prevalidaciones p
                    WHERE p.id = (
                        SELECT p2.id FROM prevalidaciones p2
                        WHERE p2.carga_id = p.carga_id
                        ORDER BY p2.created_at DESC, p2.id DESC
                        LIMIT 1
                    )
                ) up ON up.carga_id = uc.carga_id
                WHERE pl.activa = 1 AND pl.modulo_id IN (' . $marcadoresModulo . ')';

        $parametros = array_merge($parametrosCarga, $parametrosCarga, $moduloIds);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);

        return $stmt->fetchAll();
    }

    /**
     * @param list<int>|null $moduloIds
     * @return list<array{id:int,nombre:string,slug:string}>
     */
    private function modulosActivos(?array $moduloIds): array
    {
        $pdo = Database::getConnection();

        if ($moduloIds === null) {
            return $pdo->query('SELECT id, nombre, slug FROM modulos WHERE activo = 1 ORDER BY orden ASC, nombre ASC')
                ->fetchAll();
        }

        if ($moduloIds === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($moduloIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, nombre, slug FROM modulos WHERE activo = 1 AND id IN ({$marcadores}) ORDER BY orden ASC, nombre ASC"
        );
        $stmt->execute($moduloIds);

        return $stmt->fetchAll();
    }

    /**
     * @param array{id:int,nombre:string,slug:string} $modulo
     */
    private function filaVacia(array $modulo): array
    {
        return [
            'modulo_id' => (int) $modulo['id'],
            'modulo_nombre' => (string) $modulo['nombre'],
            'modulo_slug' => (string) $modulo['slug'],
            'total_requeridas' => 0,
            'completadas' => 0,
            'pendientes' => 0,
            'con_errores' => 0,
            'porcentaje' => 0.0,
        ];
    }

    /**
     * @param array{id:int,nombre:string,slug:string} $modulo
     * @param list<array{plantilla_id:int,modulo_id:int,prevalidacion_estado:?string,total_errores:?int}> $filas
     */
    private function agregar(array $modulo, array $filas): array
    {
        $total = count($filas);
        $completadas = 0;
        $conErrores = 0;

        foreach ($filas as $fila) {
            $estado = $this->clasificar($fila['prevalidacion_estado'], $fila['total_errores']);

            if ($estado === 'completada') {
                $completadas++;
            } elseif ($estado === 'con_error') {
                $conErrores++;
            }
        }

        return [
            'modulo_id' => (int) $modulo['id'],
            'modulo_nombre' => (string) $modulo['nombre'],
            'modulo_slug' => (string) $modulo['slug'],
            'total_requeridas' => $total,
            'completadas' => $completadas,
            'pendientes' => $total - $completadas - $conErrores,
            'con_errores' => $conErrores,
            'porcentaje' => $total > 0 ? round(($completadas / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * Clasifica el estado de UNA plantilla a partir de la prevalidación
     * más reciente de su carga más reciente en alcance.
     *
     * - null (sin carga, o carga sin ninguna prevalidación terminada
     *   todavía: EN_PROCESO) => 'pendiente'.
     * - COMPLETADA con total_errores = 0 => 'completada'.
     * - COMPLETADA con total_errores > 0, o ERROR_TECNICO => 'con_error'.
     */
    private function clasificar(?string $prevalidacionEstado, ?int $totalErrores): string
    {
        if ($prevalidacionEstado === null || $prevalidacionEstado === 'EN_PROCESO') {
            return 'pendiente';
        }

        if ($prevalidacionEstado === 'COMPLETADA' && (int) $totalErrores === 0) {
            return 'completada';
        }

        return 'con_error';
    }
}
