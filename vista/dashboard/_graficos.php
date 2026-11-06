<?php
/**
 * Funciones de RENDERIZADO puro para los gráficos del dashboard (Sprint
 * "Dashboard institucional"): reciben datos ya calculados por
 * `Servicio\Dashboard\DashboardMetricsService` y solo producen HTML/CSS
 * — ningún cálculo estadístico vive aquí (section 10 del encargo:
 * "evitar cálculos estadísticos directamente en las vistas"). Sin
 * dependencias JavaScript nuevas: todo es HTML + CSS (barras, conic-
 * gradient para el donut, SVG inline para la línea de evolución).
 */

declare(strict_types=1);

/**
 * Progreso por módulo (zona 3 del encargo correctivo): cada módulo como
 * su propia fila-tarjeta (borde, relleno, tipografía grande), con el
 * semáforo como distintivo de texto (no solo un punto de color), el
 * porcentaje visualmente destacado y los conteos como insignias en vez
 * de una sola línea de texto diminuto.
 *
 * @param list<array{modulo_id:int,modulo_nombre:string,modulo_slug:string,total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float}> $filas
 * @param array<int,array{estado:string,etiqueta:string}> $semaforos
 */
function dashboard_grafico_progreso_modulos(array $filas, array $semaforos): string
{
    if ($filas === []) {
        return dashboard_estado_vacio('Todavía no hay módulos en el alcance de este panel.');
    }

    $html = '';

    foreach ($filas as $fila) {
        $semaforo = $semaforos[$fila['modulo_id']] ?? ['estado' => 'gris', 'etiqueta' => 'Sin información'];
        $pct = number_format($fila['porcentaje'], 1);

        $html .= '<div class="modulo-row">';
        $html .= '<div class="modulo-row__top">';
        $html .= '<span class="semaforo-pill semaforo-pill--' . e($semaforo['estado']) . '">' . e($semaforo['etiqueta']) . '</span>';
        $html .= '<span class="modulo-row__nombre">' . e($fila['modulo_nombre']) . '</span>';
        $html .= '<span class="modulo-row__pct">' . $pct . '%</span>';
        $html .= '</div>';
        $html .= '<div class="progreso-track"><div class="progreso-fill progreso-fill--' . e($semaforo['estado']) . '" style="width: ' . $pct . '%"></div></div>';
        $html .= '<div class="modulo-row__badges">';
        $html .= '<span class="count-badge count-badge--success">' . (int) $fila['completadas'] . ' completada(s)</span>';
        $html .= '<span class="count-badge">' . (int) $fila['pendientes'] . ' pendiente(s)</span>';
        $html .= '<span class="count-badge count-badge--danger">' . (int) $fila['con_errores'] . ' con error(es)</span>';
        $html .= '<span class="count-badge">' . (int) $fila['total_requeridas'] . ' requerida(s) en total</span>';
        $html .= '</div>';
        $html .= '</div>';
    }

    return $html;
}

/**
 * Tarjetas de indicadores principales (zona 2 del encargo): avance
 * general, completadas, pendientes, con errores y próximo vencimiento.
 * Recibe los totales y la tarjeta de "Próximo vencimiento" YA armada por
 * el controlador (`DashboardController::proximoVencimientoTile()`) —
 * aquí solo se arma el HTML, ningún cálculo de fechas.
 *
 * @param array{total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float} $totales
 * @param array{valor:string,label:string,variante:string} $proximoVencimientoTile
 */
function dashboard_kpi_cards(array $totales, array $proximoVencimientoTile): string
{
    $iconoAvance = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>';
    $iconoCompletadas = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';
    $iconoPendientes = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>';
    $iconoErrores = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>';
    $iconoCalendario = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>';

    $tarjetas = [
        ['variante' => '', 'icono' => $iconoAvance, 'valor' => number_format($totales['porcentaje'], 1) . '%', 'label' => 'Avance general'],
        ['variante' => 'success', 'icono' => $iconoCompletadas, 'valor' => (string) $totales['completadas'], 'label' => 'Plantillas completadas'],
        ['variante' => 'muted', 'icono' => $iconoPendientes, 'valor' => (string) $totales['pendientes'], 'label' => 'Plantillas pendientes'],
        ['variante' => 'danger', 'icono' => $iconoErrores, 'valor' => (string) $totales['con_errores'], 'label' => 'Plantillas con errores'],
        ['variante' => $proximoVencimientoTile['variante'], 'icono' => $iconoCalendario, 'valor' => $proximoVencimientoTile['valor'], 'label' => $proximoVencimientoTile['label']],
    ];

    $html = '<div class="kpi-grid">';
    foreach ($tarjetas as $t) {
        $claseVariante = $t['variante'] !== '' ? ' kpi-card--' . e($t['variante']) : '';
        $html .= '<div class="kpi-card' . $claseVariante . '">';
        $html .= '<div class="kpi-card__icon">' . $t['icono'] . '</div>';
        $html .= '<div class="kpi-card__texto"><div class="kpi-card__value">' . e($t['valor']) . '</div>';
        $html .= '<div class="kpi-card__label">' . e($t['label']) . '</div></div>';
        $html .= '</div>';
    }
    $html .= '</div>';

    return $html;
}

/**
 * Barras verticales simples (gráficos 2 y 4: cargas por estado, errores
 * por categoría).
 *
 * @param list<array{etiqueta:string,total:int,color:?string}> $filas
 */
function dashboard_grafico_barras(array $filas, string $sinDatosTexto): string
{
    $filas = array_values(array_filter($filas, static fn (array $f): bool => true));

    if ($filas === [] || array_sum(array_column($filas, 'total')) === 0) {
        return dashboard_estado_vacio($sinDatosTexto);
    }

    $maximo = max(array_column($filas, 'total'));
    $maximo = $maximo > 0 ? $maximo : 1;

    $html = '<div class="chart-columnas">';

    foreach ($filas as $fila) {
        $alturaPct = round(($fila['total'] / $maximo) * 100, 1);
        $color = $fila['color'] ?? 'var(--color-primary)';
        $html .= '<div class="chart-columnas__col">';
        $html .= '<div class="chart-columnas__valor">' . (int) $fila['total'] . '</div>';
        $html .= '<div class="chart-columnas__barra" style="height: ' . max($alturaPct, 2) . '%; background: ' . e($color) . '"></div>';
        $html .= '<div class="chart-columnas__etiqueta">' . e($fila['etiqueta']) . '</div>';
        $html .= '</div>';
    }

    $html .= '</div>';

    return $html;
}

/**
 * Donut (conic-gradient CSS, sin canvas ni SVG) para completadas vs.
 * pendientes vs. con errores (gráfico 3).
 *
 * @param array{total_requeridas:int,completadas:int,pendientes:int,con_errores:int,porcentaje:float} $totales
 */
function dashboard_grafico_donut(array $totales): string
{
    if ($totales['total_requeridas'] === 0) {
        return dashboard_estado_vacio('Todavía no hay plantillas requeridas en este alcance.');
    }

    $total = $totales['total_requeridas'];
    $pctCompletadas = $totales['completadas'] / $total * 100;
    $pctConErrores = $totales['con_errores'] / $total * 100;
    $pctPendientes = 100 - $pctCompletadas - $pctConErrores;

    $corte1 = number_format($pctCompletadas, 2);
    $corte2 = number_format($pctCompletadas + $pctConErrores, 2);

    $gradient = sprintf(
        'conic-gradient(var(--color-success) 0%% %1$s%%, var(--color-danger) %1$s%% %2$s%%, var(--color-muted-text) %2$s%% 100%%)',
        $corte1,
        $corte2
    );

    $html = '<div class="chart-donut-wrap">';
    $html .= '<div class="chart-donut" style="background: ' . $gradient . '">';
    $html .= '<div class="chart-donut__centro">' . number_format($totales['porcentaje'], 1) . '%</div>';
    $html .= '</div>';
    $html .= '<ul class="chart-donut__leyenda">';
    $html .= '<li><span class="leyenda-dot leyenda-dot--success"></span> Completadas (' . (int) $totales['completadas'] . ')</li>';
    $html .= '<li><span class="leyenda-dot leyenda-dot--danger"></span> Con errores (' . (int) $totales['con_errores'] . ')</li>';
    $html .= '<li><span class="leyenda-dot leyenda-dot--muted"></span> Pendientes (' . (int) ($totales['pendientes']) . ')</li>';
    $html .= '</ul>';
    $html .= '</div>';

    return $html;
}

/**
 * Línea de evolución (SVG inline, sin librería) para cargas y
 * prevalidaciones por mes (gráfico 5).
 *
 * @param list<array{mes:string,cargas:int,prevalidaciones:int}> $filas
 */
function dashboard_grafico_evolucion(array $filas): string
{
    $totalActividad = array_sum(array_column($filas, 'cargas')) + array_sum(array_column($filas, 'prevalidaciones'));

    if ($filas === [] || $totalActividad === 0) {
        return dashboard_estado_vacio('Todavía no hay actividad registrada en los últimos meses.');
    }

    $ancho = 560;
    $alto = 160;
    $margen = 24;
    $n = count($filas);
    $maximo = max(1, max(array_merge(array_column($filas, 'cargas'), array_column($filas, 'prevalidaciones'))));

    $paso = $n > 1 ? ($ancho - 2 * $margen) / ($n - 1) : 0;

    $puntosCargas = [];
    $puntosPrev = [];
    $etiquetas = '';

    foreach ($filas as $i => $fila) {
        $x = $margen + $i * $paso;
        $yCargas = $alto - $margen - (($fila['cargas'] / $maximo) * ($alto - 2 * $margen));
        $yPrev = $alto - $margen - (($fila['prevalidaciones'] / $maximo) * ($alto - 2 * $margen));
        $puntosCargas[] = number_format($x, 1) . ',' . number_format($yCargas, 1);
        $puntosPrev[] = number_format($x, 1) . ',' . number_format($yPrev, 1);
        $etiquetas .= '<text x="' . number_format($x, 1) . '" y="' . ($alto - 4) . '" class="chart-evolucion__etiqueta">' . e(substr($fila['mes'], 5, 2) . '/' . substr($fila['mes'], 2, 2)) . '</text>';
    }

    $html = '<svg class="chart-evolucion" viewBox="0 0 ' . $ancho . ' ' . $alto . '" role="img" aria-label="Evolución de cargas y prevalidaciones por mes">';
    $html .= '<polyline points="' . implode(' ', $puntosCargas) . '" class="chart-evolucion__linea chart-evolucion__linea--cargas" />';
    $html .= '<polyline points="' . implode(' ', $puntosPrev) . '" class="chart-evolucion__linea chart-evolucion__linea--prevalidaciones" />';
    $html .= $etiquetas;
    $html .= '</svg>';
    $html .= '<ul class="chart-donut__leyenda">';
    $html .= '<li><span class="leyenda-dot leyenda-dot--primary"></span> Cargas</li>';
    $html .= '<li><span class="leyenda-dot leyenda-dot--orange"></span> Prevalidaciones</li>';
    $html .= '</ul>';

    return $html;
}

function dashboard_estado_vacio(string $mensaje): string
{
    return '<p class="empty-state">' . e($mensaje) . '</p>';
}
