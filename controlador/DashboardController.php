<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\CargaService;
use Servicio\Dashboard\CalendarioInstitucionalService;
use Servicio\Dashboard\DashboardMetricsService;
use Servicio\Dashboard\ProgresoReinicioService;
use Servicio\Dashboard\SemaforoCumplimientoService;
use Servicio\DocumentoAyudaService;
use Servicio\PlantillaCatalogoService;

/**
 * Sprint "Dashboard institucional: calendario, semáforo, progreso y
 * estadísticas": el panel deja de ser solo un catálogo de conteos
 * globales (ver `metricasSistema()` heredado, que se conserva) y se
 * convierte en un tablero de seguimiento del proceso de reporte SNIES,
 * con dos perfiles de datos sobre la MISMA plantilla (`dashboard.index`,
 * decide con `$esAdmin` qué fila mostrar):
 *
 * - Administrador: consolidado institucional (todos los módulos, todas
 *   las dependencias activas de su institución).
 * - Usuario de dependencia: solo sus módulos autorizados
 *   (`AuthorizationService::modulosAutorizados()`, el mismo criterio
 *   que ya usa `MiModuloController`) y su propia dependencia — nunca
 *   datos de otras dependencias.
 *
 * Todos los cálculos (progreso, semáforo, errores, evolución) viven en
 * servicios (`Servicio\Dashboard\*`); este controlador solo orquesta y
 * la vista solo presenta — ningún cálculo estadístico en la vista.
 */
class DashboardController extends Controller
{
    /** Nombres de mes en español, en minúscula — reutilizados por `formatearFecha()` y (capitalizados) por `mesesCalendario()`. */
    private const NOMBRES_MES = [
        1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio',
        7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
    ];

    /** Ajuste 5 (sprint correctivo "Ajustes funcionales..."): tipo documental => ruta de descarga pública. */
    private const RUTAS_NORMATIVIDAD = [
        DocumentoAyudaService::TIPO_RESOLUCION_1 => 'normatividad/resolucion-1/descargar',
        DocumentoAyudaService::TIPO_RESOLUCION_2 => 'normatividad/resolucion-2/descargar',
        DocumentoAyudaService::TIPO_RESOLUCION_3 => 'normatividad/resolucion-3/descargar',
    ];

    public function index(): void
    {
        require_permission('dashboard.ver');

        $authService = new AuthService();
        $user = $authService->user();
        $authz = new AuthorizationService();
        $roles = $authz->rolesFor((int) $user['id']);
        $esAdmin = $authz->hasRole((int) $user['id'], 'admin');

        $usuarioCompleto = $this->usuarioCompleto((int) $user['id']);
        $institucionId = $usuarioCompleto['institucion_id'] !== null ? (int) $usuarioCompleto['institucion_id'] : null;
        $dependenciaId = $usuarioCompleto['dependencia_id'] !== null ? (int) $usuarioCompleto['dependencia_id'] : null;

        // El administrador consolida TODA su institución (sin acotar a
        // una dependencia ni a un subconjunto de módulos); el usuario de
        // dependencia solo ve lo suyo — mismo criterio exacto que ya usa
        // `MiModuloController::index()` para "Mis módulos".
        $moduloIds = $esAdmin ? null : $authz->modulosAutorizados((int) $user['id']);
        $dependenciaAlcance = $esAdmin ? null : $dependenciaId;

        // Sin institución (o, siendo usuario de dependencia, sin
        // dependencia) asignada no hay ningún alcance válido para
        // calcular nada — se muestra el panel con los 3 mensajes
        // institucionales y el calendario, pero sin inventar progreso ni
        // semáforo (mismo principio que `cargas.sin_institucion`).
        $sinAlcance = $institucionId === null || (!$esAdmin && $dependenciaAlcance === null);

        $periodoIds = array_map('intval', array_column((new CargaService())->periodosActivos(), 'id'));

        $metrics = new DashboardMetricsService();
        $calendarioService = new CalendarioInstitucionalService();
        $semaforoService = new SemaforoCumplimientoService();
        $progresoReinicioService = new ProgresoReinicioService();
        // Fecha/hora: solo informativa, para mostrarle al administrador
        // "cuándo se reinició". El filtro REAL de progreso usa el ID de
        // carga (cargaIdCorte) — ver docblock de ProgresoReinicioService
        // para por qué ya no se usa la fecha/hora para filtrar.
        $puntoCorteFecha = $progresoReinicioService->obtenerPuntoCorte();
        $cargaIdCorte = $progresoReinicioService->obtenerCargaIdCorte();
        $hoy = new \DateTimeImmutable('today');

        $progresoPorModulo = [];
        $totales = ['total_requeridas' => 0, 'completadas' => 0, 'pendientes' => 0, 'con_errores' => 0, 'porcentaje' => 0.0];
        $progresoPorDependencia = [];
        $erroresPorCategoria = [];
        $evolucionCargas = [];
        $cargasPorEstado = [];
        $semaforos = [];

        if (!$sinAlcance) {
            $progresoPorModulo = $metrics->progresoPorModulo($institucionId, $dependenciaAlcance, $periodoIds, $moduloIds, $cargaIdCorte);

            // Ajuste 3 (sprint correctivo "Ajustes funcionales..."): el
            // módulo "Participante" es de acceso COMPARTIDO universal
            // (AuthorizationService::MODULOS_UNIVERSALES) — no pertenece
            // a ninguna dependencia, así que no debe inflar los cálculos
            // de CUMPLIMIENTO por dependencia: la tarjeta de pendientes
            // del operador y la tabla "Avance por dependencia" del
            // administrador lo excluyen. "Progreso por módulo" (zona 3,
            // informativa) SÍ lo sigue mostrando — ahí no se cuenta nada
            // "por dependencia", solo se informa del módulo.
            $moduloIdsCumplimiento = $this->excluirModulo($moduloIds, $this->idModuloPorSlug('participante'));

            $totales = $esAdmin
                // El administrador conserva su visión institucional
                // consolidada SIN excluir nada (sección "Para el
                // administrador" del ajuste: "no perder los datos
                // globales").
                ? $metrics->totales($institucionId, $dependenciaAlcance, $periodoIds, $moduloIds, $cargaIdCorte)
                : $metrics->totales($institucionId, $dependenciaAlcance, $periodoIds, $moduloIdsCumplimiento, $cargaIdCorte);

            $erroresPorCategoria = $metrics->erroresPorCategoria($institucionId, $dependenciaAlcance, $periodoIds);
            $evolucionCargas = $metrics->evolucionCargas($institucionId, $dependenciaAlcance, $hoy, 6);
            $cargasPorEstado = $metrics->cargasPorEstado($institucionId, $dependenciaAlcance, $periodoIds);

            foreach ($progresoPorModulo as $fila) {
                $corte = $calendarioService->corteParaModulo($fila['modulo_slug'], $hoy);
                $semaforos[$fila['modulo_id']] = $semaforoService->evaluar(
                    $corte,
                    $fila['total_requeridas'],
                    $fila['completadas'],
                    $fila['con_errores'],
                    $hoy
                );
            }

            if ($esAdmin) {
                $progresoPorDependencia = $metrics->progresoPorDependencia($institucionId, $periodoIds, $moduloIdsCumplimiento, $cargaIdCorte);
            }
        }

        $proximoVencimientoTile = $this->proximoVencimientoTile($progresoPorModulo, $calendarioService, $hoy);

        $estadisticas = (new PlantillaCatalogoService())->estadisticasGlobales();
        $documentoAyudaService = new DocumentoAyudaService();

        $this->view('dashboard.index', [
            'user' => $user,
            'roles' => $roles,
            'esAdmin' => $esAdmin,
            'sinAlcance' => $sinAlcance,
            'estadisticas' => $estadisticas,
            'metricasSistema' => $this->metricasSistema(),
            'manualValidacionDisponible' => $documentoAyudaService->disponible(DocumentoAyudaService::TIPO_VALIDACION),
            'manualConceptosDisponible' => $documentoAyudaService->disponible(DocumentoAyudaService::TIPO_CONCEPTOS),
            'documentosNormatividad' => $this->documentosNormatividad($documentoAyudaService),
            'tablasReferencia' => $documentoAyudaService->listarTablasReferencia(),
            'puntoCorteProgreso' => $puntoCorteFecha,
            'mensajesInstitucionales' => $calendarioService->mensajesInstitucionales(),
            'textoResolucionOficial' => $calendarioService->textoResolucionOficial(),
            'calendario' => $this->mesesCalendario($calendarioService, $hoy),
            'hoy' => $hoy,
            'progresoPorModulo' => $progresoPorModulo,
            'totales' => $totales,
            'progresoPorDependencia' => $progresoPorDependencia,
            'erroresPorCategoria' => $erroresPorCategoria,
            'evolucionCargas' => $evolucionCargas,
            'cargasPorEstado' => $cargasPorEstado,
            'semaforos' => $semaforos,
            'proximoVencimientoTile' => $proximoVencimientoTile,
        ]);
    }

    /**
     * Doce meses (el actual + los 11 siguientes) ya resueltos con sus
     * eventos — la vista solo itera y pinta, nunca calcula fechas.
     *
     * @return list<array{anio:int,mes:int,etiqueta:string,eventos:list<array<string,mixed>>}>
     */
    private function mesesCalendario(CalendarioInstitucionalService $servicio, \DateTimeImmutable $hoy): array
    {
        $meses = [];

        for ($i = 0; $i < 12; $i++) {
            $cursor = $hoy->modify("first day of +{$i} month");
            $anio = (int) $cursor->format('Y');
            $mes = (int) $cursor->format('n');

            $meses[] = [
                'anio' => $anio,
                'mes' => $mes,
                'etiqueta' => ucfirst(self::NOMBRES_MES[$mes]) . ' ' . $anio,
                'dias_en_mes' => (int) $cursor->format('t'),
                'dia_semana_inicio' => (int) $cursor->format('N'), // 1=lunes .. 7=domingo
                'es_mes_actual' => $i === 0,
                'eventos' => $servicio->eventosDelMes($anio, $mes),
            ];
        }

        return $meses;
    }

    /**
     * Tarjeta "Próximo vencimiento" (sprint correctivo "Ajustes
     * funcionales...", ajuste 2): el PRÓXIMO evento institucional cuya
     * fecha todavía no ha llegado, calculado en cada petición a partir de
     * la fecha actual y los eventos de `CalendarioInstitucionalService`
     * — nunca una fecha fija en el código. Se recorre `corteParaModulo()`
     * (ya corregido, ver su docblock) para cada módulo del ALCANCE real
     * del usuario (`$progresoPorModulo`, ya filtrado por dependencia/
     * módulos autorizados en `index()`) y se toma el de fecha más
     * próxima — así un usuario cuyo alcance no cubre todo el calendario
     * institucional solo ve lo aplicable a él. Si su alcance no tiene
     * NINGÚN módulo con corte definido (p. ej. solo "Participante"), cae
     * al próximo reporte interno general
     * (`CalendarioInstitucionalService::proximoReporteInterno()`), que sí
     * considera las 4 fechas sin excluir Información Financiera ni
     * Derechos Pecuniarios.
     *
     * Nunca mezcla las fechas OFICIALES (31 jul/31 ene) con esta tarjeta
     * — `corteParaModulo()`/`proximoReporteInterno()` solo conocen los 4
     * plazos internos (ver sus propios docblocks).
     *
     * @param list<array{modulo_id:int,modulo_nombre:string,modulo_slug:string,...}> $progresoPorModulo
     * @return array{valor:string,label:string,variante:string}
     */
    private function proximoVencimientoTile(
        array $progresoPorModulo,
        CalendarioInstitucionalService $calendarioService,
        \DateTimeImmutable $hoy
    ): array {
        $candidatos = [];

        foreach ($progresoPorModulo as $fila) {
            $corte = $calendarioService->corteParaModulo($fila['modulo_slug'], $hoy);

            if ($corte !== null) {
                $candidatos[] = $corte;
            }
        }

        if ($candidatos === []) {
            $candidatos[] = $calendarioService->proximoReporteInterno($hoy);
        }

        usort($candidatos, static fn (array $a, array $b): int => $a['fecha'] <=> $b['fecha']);
        $proximo = $candidatos[0];

        $diasRestantes = (int) $hoy->setTime(0, 0)->diff($proximo['fecha'])->days;
        $proximoAVencer = $diasRestantes <= SemaforoCumplimientoService::DIAS_ALERTA;

        return [
            'valor' => $this->formatearFechaConAnio($proximo['fecha']),
            'label' => ($proximoAVencer ? 'Próximo a vencer' : 'A tiempo')
                . ' · ' . $diasRestantes . ' día(s) restante(s) · ' . $proximo['titulo'],
            'variante' => $proximoAVencer ? 'warning' : 'success',
        ];
    }

    private function formatearFechaConAnio(\DateTimeImmutable $fecha): string
    {
        return (int) $fecha->format('j') . ' de ' . self::NOMBRES_MES[(int) $fecha->format('n')]
            . ' de ' . $fecha->format('Y');
    }

    /**
     * Quita un módulo de una lista de módulos en alcance (Ajuste 3). Si
     * `$moduloIds` es `null` ("todos los módulos activos", el caso del
     * administrador), se resuelve primero la lista completa real para
     * poder excluir uno solo sin perder los demás — nunca se interpreta
     * null como "ninguno".
     *
     * @param list<int>|null $moduloIds
     * @return list<int>|null
     */
    private function excluirModulo(?array $moduloIds, ?int $idExcluir): ?array
    {
        if ($idExcluir === null) {
            return $moduloIds;
        }

        if ($moduloIds === null) {
            $moduloIds = array_map(
                'intval',
                Database::getConnection()->query('SELECT id FROM modulos WHERE activo = 1')->fetchAll(\PDO::FETCH_COLUMN)
            );
        }

        return array_values(array_diff($moduloIds, [$idExcluir]));
    }

    /**
     * Las 3 filas de la tabla "Normatividad > Resolución" (Ajuste 5): la
     * vista solo itera, nunca decide disponibilidad por sí misma.
     *
     * Fase 3 (sprint "Tablas de referencia..."): `etiqueta` ya no es
     * siempre la constante fija — usa `nombreVisible()`, que prioriza el
     * `titulo` editado por el administrador y solo cae a la etiqueta por
     * defecto mientras no se ha cargado ningún documento.
     *
     * @return list<array{tipo:string,etiqueta:string,disponible:bool,ruta_descarga:string}>
     */
    private function documentosNormatividad(DocumentoAyudaService $servicio): array
    {
        $filas = [];

        foreach (self::RUTAS_NORMATIVIDAD as $tipo => $ruta) {
            $filas[] = [
                'tipo' => $tipo,
                'etiqueta' => $servicio->nombreVisible($tipo),
                'disponible' => $servicio->disponible($tipo),
                'ruta_descarga' => $ruta,
            ];
        }

        return $filas;
    }

    private function idModuloPorSlug(string $slug): ?int
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM modulos WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Conteos reales adicionales para el panel administrativo. Todos
     * provienen de consultas a la BD — nunca valores fijos.
     *
     * @return array{usuarios:int,usuarios_activos:int,cargas:int,prevalidaciones:int}
     */
    private function metricasSistema(): array
    {
        $pdo = Database::getConnection();

        return [
            'usuarios' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'usuarios_activos' => (int) $pdo->query('SELECT COUNT(*) FROM users WHERE activo = 1')->fetchColumn(),
            'cargas' => (int) $pdo->query('SELECT COUNT(*) FROM cargas')->fetchColumn(),
            'prevalidaciones' => (int) $pdo->query('SELECT COUNT(*) FROM prevalidaciones')->fetchColumn(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function usuarioCompleto(int $userId): array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);

        return $stmt->fetch();
    }
}
