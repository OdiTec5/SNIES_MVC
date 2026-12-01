<?php
/** @var array{id:int,nombre:string,email:string} $user */
/** @var array<int,array{nombre:string,slug:string}> $roles */
/** @var bool $esAdmin */
/** @var bool $sinAlcance */
/** @var array{total_modulos_activos:int,total_plantillas:int,plantillas_con_version_activa:int,plantillas_pendientes:int} $estadisticas */
/** @var array{usuarios:int,usuarios_activos:int,cargas:int,prevalidaciones:int} $metricasSistema */
/** @var bool $manualValidacionDisponible */
/** @var bool $manualConceptosDisponible */
/** @var list<array{titulo:string,nota:string}> $mensajesInstitucionales */
/** @var list<array{anio:int,mes:int,etiqueta:string,dias_en_mes:int,dia_semana_inicio:int,es_mes_actual:bool,eventos:list<array<string,mixed>>}> $calendario */
/** @var \DateTimeImmutable $hoy */
/** @var list<array{modulo_id:int,modulo_nombre:string,modulo_slug:string,total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}> $progresoPorModulo */
/** @var array{total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float} $totales */
/** @var list<array{dependencia_id:int,dependencia_nombre:string,total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}> $progresoPorDependencia */
/** @var list<array{categoria:string,total:int}> $erroresPorCategoria */
/** @var list<array{mes:string,cargas:int,prevalidaciones:int}> $evolucionCargas */
/** @var list<array{estado:string,color:?string,total:int}> $cargasPorEstado */
/** @var array<int,array{estado:string,etiqueta:string,corte_titulo:?string,corte_fecha:?string}> $semaforos */
/** @var array{valor:string,label:string,variante:string} $proximoVencimientoTile */
/** @var list<array{tipo:string,etiqueta:string,disponible:bool,ruta_descarga:string}> $documentosNormatividad */
/** @var list<array<string,mixed>> $tablasReferencia */
/** @var \DateTimeImmutable|null $puntoCorteProgreso */
require_once base_path('vista/dashboard/_graficos.php');

// Versión de dashboard-calendario.js basada en su fecha de modificación
// real: evita que un navegador sirva una copia en caché desactualizada
// (mismo mecanismo que asset_version(), ver nucleo/helpers.php, que ya
// cubre app.css aquí y en el resto de las vistas).
$calendarioJsVersion = @filemtime(base_path('public/assets/js/dashboard-calendario.js')) ?: time();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Panel — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <h1 class="page-title">Panel</h1>
    <p class="page-subtitle">
        <?= e($user['nombre']) ?> &middot; <?= e($user['email']) ?> &middot;
        <?= $roles === [] ? 'sin roles asignados' : e(implode(', ', array_column($roles, 'nombre'))) ?>
        &middot; <?= $esAdmin ? 'Panel consolidado institucional' : 'Panel de mi dependencia' ?>
    </p>

    <!-- Zona 1 (primera zona visible, siempre, sin importar el perfil ni
         el alcance): calendario institucional + mensajes obligatorios. -->
    <section class="dashboard-hero">
        <?php require base_path('vista/dashboard/_calendario.php'); ?>
    </section>

    <?php if ($sinAlcance): ?>
        <div class="alert alert-error">
            Su usuario todavía no tiene institución<?= $esAdmin ? '' : ' o dependencia' ?> asignada, así
            que no es posible calcular su progreso, semáforo ni estadísticas. Comuníquese con el
            administrador para que complete esta asignación.
        </div>
    <?php else: ?>
        <!-- Zona 2: indicadores principales -->
        <section class="dashboard-section-card">
            <h2 class="section-title">Indicadores principales</h2>
            <?= dashboard_kpi_cards($totales, $proximoVencimientoTile) ?>
        </section>

        <?php if ($esAdmin): ?>
            <!-- Zona 5: avance por dependencia (exclusiva del administrador), inmediatamente
                 después de los indicadores principales: prioridad visual del panel. -->
            <section class="dashboard-section-card dashboard-section-card--destacada">
                <h2 class="section-title">Avance por dependencia</h2>
                <?php if ($progresoPorDependencia === []): ?>
                    <p class="empty-state">Todavía no hay dependencias activas con datos suficientes.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Dependencia</th>
                                    <th>Completadas</th>
                                    <th>Pendientes</th>
                                    <th>Con errores</th>
                                    <th>Avance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($progresoPorDependencia as $dep): ?>
                                    <tr>
                                        <td><?= e($dep['dependencia_nombre']) ?></td>
                                        <td><?= (int) $dep['completadas'] ?></td>
                                        <td><?= (int) $dep['pendientes'] ?></td>
                                        <td><?= (int) $dep['con_errores'] ?></td>
                                        <td>
                                            <div class="dep-avance">
                                                <span class="dep-avance__pct"><?= number_format($dep['porcentaje'], 1) ?>%</span>
                                                <div class="progreso-track">
                                                    <div class="progreso-fill progreso-fill--primary" style="width: <?= number_format($dep['porcentaje'], 1) ?>%"></div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- Zona 3: progreso por módulo -->
        <section class="dashboard-section-card">
            <h2 class="section-title">Progreso de plantillas por módulo</h2>
            <?= dashboard_grafico_progreso_modulos($progresoPorModulo, $semaforos) ?>
        </section>

        <!-- Zona 4: estadísticas -->
        <section class="dashboard-section-card">
            <h2 class="section-title">Estadísticas</h2>
            <div class="dashboard-charts-grid">
                <div class="chart-card">
                    <h3 class="chart-card__title">Completadas vs. pendientes vs. con errores</h3>
                    <?= dashboard_grafico_donut($totales) ?>
                </div>
                <div class="chart-card">
                    <h3 class="chart-card__title">Cargas por estado (periodo vigente)</h3>
                    <?= dashboard_grafico_barras(
                        array_map(
                            // Colores semánticos e institucionales (presentación; el dato no cambia).
                            static fn (array $f): array => ['etiqueta' => $f['estado'], 'total' => $f['total'], 'color' => match ($f['estado']) {
                                'Pendiente' => 'var(--color-muted-text)',
                                'En proceso' => 'var(--color-primary)',
                                'Prevalidada' => 'var(--color-success)',
                                'Con errores' => 'var(--color-danger)',
                                default => $f['color'],
                            }],
                            $cargasPorEstado
                        ),
                        'Todavía no hay cargas registradas en el periodo vigente.'
                    ) ?>
                </div>
                <div class="chart-card">
                    <h3 class="chart-card__title">Errores por categoría de validación</h3>
                    <?= dashboard_grafico_barras(
                        array_map(
                            // Series diferenciadas con la paleta institucional (presentación).
                            static fn (array $f, int $i): array => ['etiqueta' => $f['categoria'], 'total' => $f['total'], 'color' => [
                                'var(--color-primary)', 'var(--color-brand-orange)', 'var(--color-brand-navy-60)', 'var(--color-brand-orange-60)',
                            ][$i % 4]],
                            array_values($erroresPorCategoria),
                            array_keys(array_values($erroresPorCategoria))
                        ),
                        'No se han encontrado errores en el periodo vigente.'
                    ) ?>
                </div>
                <div class="chart-card chart-card--ancha">
                    <h3 class="chart-card__title">Evolución de cargas y prevalidaciones</h3>
                    <?= dashboard_grafico_evolucion($evolucionCargas) ?>
                </div>
            </div>
        </section>

    <?php endif; ?>

    <?php if ($esAdmin): ?>
        <!-- Ajuste 1 (sprint correctivo "Ajustes funcionales..."): esta
             sección (conteos globales del catálogo completo, no acotados
             a dependencia ni módulo autorizado) es exclusiva del
             administrador — un operador nunca debe verla. -->
        <h2 class="section-title">Estado del catálogo de plantillas</h2>
        <div class="stat-grid">
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $estadisticas['total_modulos_activos'] ?></div>
                <div class="stat-card__label">Módulos activos</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $estadisticas['total_plantillas'] ?></div>
                <div class="stat-card__label">Plantillas registradas</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $estadisticas['plantillas_con_version_activa'] ?></div>
                <div class="stat-card__label">Con versión publicada</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $estadisticas['plantillas_pendientes'] ?></div>
                <div class="stat-card__label">Pendientes de cargar</div>
            </div>
        </div>

        <h2 class="section-title">Sistema</h2>
        <div class="stat-grid">
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $metricasSistema['usuarios'] ?></div>
                <div class="stat-card__label">Usuarios</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $metricasSistema['usuarios_activos'] ?></div>
                <div class="stat-card__label">Usuarios activos</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $metricasSistema['cargas'] ?></div>
                <div class="stat-card__label">Cargas</div>
            </div>
            <div class="stat-card">
                <div class="stat-card__value"><?= (int) $metricasSistema['prevalidaciones'] ?></div>
                <div class="stat-card__label">Prevalidaciones</div>
            </div>
        </div>
    <?php endif; ?>

    <h2 class="section-title">Accesos</h2>
    <div class="card-grid card-grid--accesos">
        <article class="card">
            <h3 class="card__title">Mis módulos</h3>
            <p class="card__meta">
                Consultar las plantillas oficiales, cargar un archivo diligenciado y revisar el
                historial de cada módulo al que tiene acceso autorizado.
            </p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" href="<?= e(url('mis-modulos')) ?>">Entrar a mis módulos</a>
            </div>
        </article>
    </div>

    <section class="dashboard-section-card">
    <h2 class="section-title">Manuales</h2>
    <div class="dashboard-docs-grid dashboard-docs-grid--tres">
        <article class="card">
            <h3 class="card__title">Manual de usuario del Prevalidador</h3>
            <p class="card__meta">
                <span class="badge badge-success">Disponible</span>
            </p>
            <p class="card__meta">
                Guía de uso de esta aplicación: acceso, módulos, carga de archivos, prevalidación,
                participantes y mensajería.
            </p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" data-descarga href="<?= e(url('manuales/prevalidador')) ?>">Descargar</a>
            </div>
        </article>

        <article class="card">
            <h3 class="card__title">Manual de validación SNIES</h3>
            <?php if ($manualValidacionDisponible): ?>
                <p class="card__meta"><span class="badge badge-success">Disponible</span></p>
                <div class="card__actions">
                    <a class="btn btn-primary btn-sm" data-descarga href="<?= e(url('manuales/validacion/descargar')) ?>">Descargar</a>
                </div>
            <?php else: ?>
                <p class="card__meta"><span class="badge badge-muted">No disponible</span></p>
                <p class="helper-text">Todavía no se ha cargado este documento.</p>
            <?php endif; ?>
        </article>

        <article class="card">
            <h3 class="card__title">Manual de conceptos SNIES</h3>
            <?php if ($manualConceptosDisponible): ?>
                <p class="card__meta"><span class="badge badge-success">Disponible</span></p>
                <div class="card__actions">
                    <a class="btn btn-primary btn-sm" data-descarga href="<?= e(url('manuales/conceptos/descargar')) ?>">Descargar</a>
                </div>
            <?php else: ?>
                <p class="card__meta"><span class="badge badge-muted">No disponible</span></p>
                <p class="helper-text">Todavía no se ha cargado este documento.</p>
            <?php endif; ?>
        </article>

    </div>
    </section>

    <!-- Normatividad y tablas de referencia: dos columnas proporcionadas. -->
    <section class="dashboard-section-card">
    <h2 class="section-title">Normatividad y tablas de referencia</h2>
    <div class="dashboard-docs-grid dashboard-docs-grid--dos">
        <!-- Ajuste 5 (sprint correctivo "Ajustes funcionales..."): tarjeta
             "Normatividad" con subtítulo "Resolución" y 3 espacios
             independientes. La carga/reemplazo real vive en la pantalla
             administrativa ya existente (/admin/manuales, reutilizada tal
             cual — ver DocumentoAyudaService) — aquí solo se enlaza para
             el administrador; el operador solo ve descarga. -->
        <article class="card">
            <h3 class="card__title">Normatividad</h3>
            <p class="card__meta helper-text">Resolución</p>
            <div class="table-wrap">
                <table class="table table--ajustada">
                    <thead>
                        <tr>
                            <th>Documento</th>
                            <th>Estado</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documentosNormatividad as $documento): ?>
                            <tr>
                                <td><?= e($documento['etiqueta']) ?></td>
                                <td>
                                    <?php if ($documento['disponible']): ?>
                                        <span class="badge badge-success">Disponible</span>
                                    <?php else: ?>
                                        <span class="badge badge-muted">Pendiente</span>
                                    <?php endif; ?>
                                </td>
                                <td class="celda-acciones">
                                    <?php if ($documento['disponible']): ?>
                                        <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url($documento['ruta_descarga'])) ?>">Descargar</a>
                                    <?php endif; ?>
                                    <?php if ($esAdmin): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(url('admin/manuales')) ?>">
                                            <?= $documento['disponible'] ? 'Reemplazar' : 'Cargar' ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <!-- Fase 2 (sprint "Tablas de referencia..."): listado + descarga
             para cualquier usuario autorizado; administración
             (cargar/renombrar/reemplazar/eliminar) vive en
             /admin/tablas-referencia, enlazada solo para el administrador —
             mismo criterio exacto que la tarjeta "Normatividad" de arriba. -->
        <article class="card">
            <h3 class="card__title">Tablas de referencia</h3>
            <div class="table-wrap">
                <table class="table table--ajustada">
                    <thead>
                        <tr>
                            <th>Documento</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tablasReferencia as $tabla): ?>
                            <tr>
                                <td><?= e((string) $tabla['titulo']) ?></td>
                                <td class="celda-acciones">
                                    <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url('tablas-referencia/' . (int) $tabla['id'] . '/descargar')) ?>">Descargar</a>
                                    <?php if ($esAdmin): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(url('admin/tablas-referencia')) ?>">Administrar</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($tablasReferencia === []): ?>
                            <tr>
                                <td colspan="2">
                                    Todavía no se ha cargado ninguna tabla de referencia.
                                    <?php if ($esAdmin): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(url('admin/tablas-referencia')) ?>">Cargar</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </div>
    </section>

    <?php if ($esAdmin): ?>
        <!-- Fase 5 (mismo sprint): acción administrativa dedicada, protegida
             también en backend (ver DashboardAdminController) — ocultar este
             botón aquí es solo una conveniencia visual, no la autorización real. -->
        <section class="dashboard-section-card">
            <h2 class="section-title">Mantenimiento del progreso</h2>
            <div class="accion-mantenimiento">
                <div class="accion-mantenimiento__texto">
                <h3 class="card__title">Reiniciar progreso de plantillas</h3>
                <p class="card__meta">
                    Lleva los indicadores de progreso a 0% sin afectar las cargas, prevalidaciones ni archivos
                    existentes: solo las cargas realizadas DESPUÉS del reinicio volverán a contar.
                </p>
                <?php if ($puntoCorteProgreso !== null): ?>
                    <p class="card__meta helper-text">Último reinicio: <?= e($puntoCorteProgreso->format('d/m/Y H:i')) ?></p>
                <?php endif; ?>
                </div>
                <form class="accion-mantenimiento__accion" method="post" action="<?= e(url('admin/dashboard/reiniciar-progreso')) ?>"
                      onsubmit="return confirm('¿Reiniciar visualmente el progreso de plantillas? Las cargas, prevalidaciones y archivos existentes se conservan intactos; solo las cargas posteriores a este momento volverán a contar para el progreso.');">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-danger btn-sm">Reiniciar progreso de plantillas</button>
                </form>
            </div>
        </section>
    <?php endif; ?>
</main>

<script src="<?= e(url('assets/js/dashboard-calendario.js')) ?>?v=<?= (int) $calendarioJsVersion ?>" defer></script>
</body>
</html>
