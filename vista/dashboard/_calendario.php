<?php
/**
 * Calendario institucional compacto + cuadro resaltado (secciones 3 y 4
 * del encargo "Dashboard institucional"; reubicado como PRIMERA zona de
 * la página por el sprint correctivo "Rediseño visual y organización
 * del Dashboard institucional" — ver `.dashboard-hero` en app.css y el
 * informe de ese sprint sobre por qué antes no aparecía). Variables ya
 * resueltas por `DashboardController::mesesCalendario()` y
 * `CalendarioInstitucionalService` — esta vista solo itera, nunca
 * calcula fechas.
 *
 * Se incluye desde `vista/dashboard/index.php` ANTES de cualquier otro
 * contenido del panel (progreso, indicadores, estadísticas), dentro de
 * un `<section class="dashboard-hero">` que el propio index.php abre —
 * este parcial solo aporta sus dos columnas internas.
 *
 * @var list<array{anio:int,mes:int,etiqueta:string,dias_en_mes:int,dia_semana_inicio:int,es_mes_actual:bool,eventos:list<array<string,mixed>>}> $calendario
 * @var list<array{titulo:string,nota:string}> $mensajesInstitucionales
 * @var string $textoResolucionOficial
 */
$diasSemana = ['L', 'M', 'M', 'J', 'V', 'S', 'D'];
?>
    <div class="calendar" id="calendario-institucional">
        <div class="calendar__header">
            <button type="button" class="calendar__nav" data-calendar-prev aria-label="Mes anterior">&lsaquo;</button>
            <span class="calendar__titulo" data-calendar-titulo></span>
            <button type="button" class="calendar__nav" data-calendar-next aria-label="Mes siguiente">&rsaquo;</button>
            <button type="button" class="calendar__expand" data-calendar-expand aria-label="Ampliar calendario" title="Ampliar calendario">&#10530;</button>
        </div>

        <div class="calendar__grid calendar__grid--dow">
            <?php foreach ($diasSemana as $d): ?><span><?= e($d) ?></span><?php endforeach; ?>
        </div>

        <div class="calendar__months">
            <?php foreach ($calendario as $mesData): ?>
                <div
                    class="calendar__month"
                    data-calendar-month
                    data-titulo="<?= e($mesData['etiqueta']) ?>"
                    <?= $mesData['es_mes_actual'] ? '' : 'hidden' ?>
                >
                    <div class="calendar__grid">
                        <?php for ($vacio = 1; $vacio < $mesData['dia_semana_inicio']; $vacio++): ?>
                            <span class="calendar__day calendar__day--vacio"></span>
                        <?php endfor; ?>
                        <?php for ($dia = 1; $dia <= $mesData['dias_en_mes']; $dia++): ?>
                            <?php
                                $evento = null;
                                foreach ($mesData['eventos'] as $candidato) {
                                    if ($candidato['dia'] === $dia) {
                                        $evento = $candidato;
                                        break;
                                    }
                                }
                            ?>
                            <?php if ($evento !== null): ?>
                                <?php $esOficial = $evento['clasificacion'] === \Servicio\Dashboard\CalendarioInstitucionalService::CLASIFICACION_FECHA_OFICIAL; ?>
                                <button
                                    type="button"
                                    class="calendar__day calendar__day--evento<?= $esOficial ? ' calendar__day--oficial' : '' ?>"
                                    data-evento-titulo="<?= e($evento['titulo']) ?>"
                                    <?= $esOficial ? 'data-evento-oficial' : '' ?>
                                    title="<?= e($evento['titulo']) ?>"
                                ><?= $dia ?></button>
                            <?php else: ?>
                                <span class="calendar__day"><?= $dia ?></span>
                            <?php endif; ?>
                        <?php endfor; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <p class="calendar__seleccion helper-text" data-calendar-seleccion>Seleccione un día para ver sus eventos.</p>

        <div class="calendar__leyenda">
            <span class="calendar__leyenda-item">
                <span class="calendar__day calendar__day--evento calendar__leyenda-swatch"></span>
                Reporte interno
            </span>
            <span class="calendar__leyenda-item">
                <span class="calendar__day calendar__day--evento calendar__day--oficial calendar__leyenda-swatch"></span>
                Fecha oficial (Resol. 9573)
            </span>
        </div>
    </div>

    <div class="modal-overlay" id="modal-resolucion-oficial" hidden>
        <div class="modal modal--sm" role="dialog" aria-modal="true" aria-labelledby="modal-resolucion-titulo">
            <div class="modal__header">
                <h2 class="modal__title" id="modal-resolucion-titulo">Resolución 9573 del 2021</h2>
                <button type="button" class="modal__close" data-modal-close aria-label="Cerrar">&times;</button>
            </div>
            <div class="modal__body">
                <p><?= e($textoResolucionOficial) ?></p>
            </div>
            <div class="modal__footer">
                <button type="button" class="btn btn-secondary" data-modal-close>Cerrar</button>
            </div>
        </div>
    </div>

    <div class="institutional-box">
        <?php foreach ($mensajesInstitucionales as $mensaje): ?>
            <div class="institutional-box__item">
                <strong><?= e($mensaje['titulo']) ?></strong>
                <p><?= e($mensaje['nota']) ?></p>
            </div>
        <?php endforeach; ?>
    </div>
