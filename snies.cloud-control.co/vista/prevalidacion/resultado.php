<?php
/** @var array<string,mixed> $carga */
/** @var array<string,mixed> $prevalidacion */
/** @var array<int,array<string,mixed>> $detalles */
/** @var string $origenDefinicion 'curada'|'auto'|'ninguna' */
/** @var bool $tieneValidacionTransversalActiva */
/** @var list<array{hoja:string,documento:string,modo:string,compara:list<string>}> $comprobacionesTransversales INC-003-A */
/** @var bool $transversalSinReejecutar INC-003-A: resultado de un motor anterior a la validación transversal */
$comprobacionesTransversales = $comprobacionesTransversales ?? [];
$transversalSinReejecutar = $transversalSinReejecutar ?? false;
/** @var array{estado:string,resumen:array<string,mixed>}|null $incorporacion INC-PROD-002 */
$incorporacion = $incorporacion ?? null;
$estado = (string) $prevalidacion['estado'];
// Sprint 6.1: contadores independientes; las advertencias no cambian el estado.
$totalErrores = (int) $prevalidacion['total_errores'];
$totalAdvertencias = (int) $prevalidacion['total_advertencias'];
$badgeEstado = match ($estado) {
    'COMPLETADA' => ((int) $prevalidacion['total_errores']) === 0 ? 'badge-success' : 'badge-danger',
    'ERROR_TECNICO' => 'badge-danger',
    default => 'badge-muted',
};

/**
 * Un valor que es solo espacios (o tiene espacios al inicio/fin) se ve
 * como una celda vacía en HTML, igual que en Excel (Sprint 4H.1): el
 * navegador colapsa los espacios en blanco. Se muestra entre comillas y
 * con los espacios sustituidos por "·" para que sean visibles.
 */
$valorLegible = static function (?string $valor): string {
    if ($valor === null || $valor === '') {
        return '';
    }

    if (trim($valor) !== $valor || trim($valor) === '') {
        return '"' . str_replace(' ', '·', $valor) . '"';
    }

    return $valor;
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Resultado de prevalidación — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a>
    <p><a href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones')) ?>">Ver historial de esta carga</a></p>
    <h1 class="page-title">Resultado de prevalidación</h1>

    <p class="page-subtitle">
        Este resultado corresponde únicamente a las prevalidaciones internas implementadas
        (formato, completitud, estructura y consistencia entre hojas). No constituye
        aprobación ante SNIES/HECAA.
    </p>

    <?php if (!$tieneValidacionTransversalActiva): ?>
        <p class="alert" style="background:var(--color-info-bg);color:var(--color-info)">
            La prevalidación ejecutó las reglas generales aplicables a esta plantilla (estructura,
            completitud, formato y consistencia entre hojas), pero no contó con validación transversal
            de participantes: la comparación conjunta contra el maestro de Participantes no está
            activa para esta plantilla (no configurada, no aplicable, o excluida).
        </p>
    <?php elseif ($transversalSinReejecutar): ?>
        <p class="alert" style="background:var(--color-info-bg);color:var(--color-info)">
            Este resultado se generó con una versión anterior del motor y no incluye la validación transversal
            contra el maestro de Participantes, que ahora sí aplica a esta plantilla. Vuelva a ejecutar la
            prevalidación para aplicarla.
        </p>
    <?php elseif ($comprobacionesTransversales !== []): ?>
        <div class="alert" style="background:var(--color-info-bg);color:var(--color-info)">
            Además de las reglas generales, la prevalidación ejecutó la validación transversal contra el maestro
            de Participantes (registros de su institución y registros globales):
            <ul>
                <?php foreach ($comprobacionesTransversales as $comprobacion): ?>
                    <?php $compara = implode(' y ', $comprobacion['compara']); ?>
                    <li>
                        <strong><?= e($comprobacion['hoja']) ?></strong>:
                        <?php if ($comprobacion['modo'] === 'si_existe'): ?>
                            <?php if ($compara !== ''): ?>
                                si <?= e($comprobacion['documento']) ?> está registrado en el maestro, se comparan
                                <?= e($compara) ?> con ese mismo registro (no se exige que el documento exista).
                            <?php else: ?>
                                no se exige que <?= e($comprobacion['documento']) ?> exista en el maestro.
                            <?php endif; ?>
                        <?php else: ?>
                            <?= e($comprobacion['documento']) ?> debe existir en el maestro<?php if ($compara !== ''): ?>
                                y <?= e($compara) ?> deben coincidir con un mismo registro<?php endif; ?>.
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <h2 class="section-title">Resumen</h2>
    <div class="table-wrap">
        <table class="table">
            <tr><th>Archivo</th><td><?= e((string) $carga['nombre_archivo_original']) ?></td></tr>
            <tr><th>Plantilla</th><td><?= e((string) $carga['plantilla_nombre']) ?></td></tr>
            <tr><th>Versión</th><td><?= e((string) $carga['version']) ?></td></tr>
            <tr><th>Período</th><td><?= e((string) $carga['periodo_nombre']) ?></td></tr>
            <tr><th>Fecha</th><td><?= e((string) $prevalidacion['created_at']) ?></td></tr>
            <tr><th>Estado</th><td><span class="badge <?= $badgeEstado ?>"><?= e($estado) ?></span></td></tr>
            <tr><th>Versión del motor</th><td><?= e((string) ($prevalidacion['version_motor'] ?? '')) ?></td></tr>
            <tr>
                <th>Duración</th>
                <td><?= $prevalidacion['duracion_ms'] !== null ? e((string) $prevalidacion['duracion_ms']) . ' ms' : '-' ?></td>
            </tr>
            <?php if ($estado === 'COMPLETADA'): ?>
                <tr>
                    <th>Errores</th>
                    <td><span class="badge <?= $totalErrores > 0 ? 'badge-danger' : 'badge-success' ?>"><?= $totalErrores ?></span></td>
                </tr>
                <tr>
                    <th>Advertencias</th>
                    <td><span class="badge <?= $totalAdvertencias > 0 ? 'badge-warning' : 'badge-muted' ?>"><?= $totalAdvertencias ?></span></td>
                </tr>
            <?php endif; ?>
        </table>
    </div>

    <?php if ($incorporacion !== null): ?>
        <?php $r = $incorporacion['resumen']; ?>
        <h2 class="section-title">Maestro de participantes</h2>
        <?php if ($incorporacion['estado'] === 'completada' || $incorporacion['estado'] === 'sin_nuevos'): ?>
            <div class="alert alert-success" role="status">
                <p>
                    <?php if ($incorporacion['estado'] === 'completada'): ?>
                        Incorporación completada: <?= (int) $r['nuevos'] ?> participante(s) nuevo(s) agregado(s) al maestro.
                    <?php else: ?>
                        El archivo no tenía participantes nuevos; el maestro no cambió.
                    <?php endif; ?>
                    Registros procesados: <?= (int) ($r['procesados'] ?? 0) ?>.
                    Ya existentes, conservados sin cambios: <?= (int) ($r['existentes_omitidos'] ?? 0) ?>.
                </p>
                <?php if ((int) ($r['discrepancias'] ?? 0) > 0): ?>
                    <p>
                        <?= (int) $r['discrepancias'] ?> participante(s) ya registrado(s) tienen en el archivo un nombre o apellido
                        distinto del maestro (filas <?= e(implode(', ', array_map('intval', (array) ($r['filas_discrepancia'] ?? [])))) ?><?= (int) $r['discrepancias'] > count((array) ($r['filas_discrepancia'] ?? [])) ? '…' : '' ?>).
                        Se conservó el registro existente; si es un error, debe corregirse en el maestro.
                    </p>
                <?php endif; ?>
            </div>
        <?php elseif ($incorporacion['estado'] === 'rechazada'): ?>
            <p class="alert alert-error" role="status">
                No se incorporó ningún participante: el archivo tiene <?= (int) ($r['conflictos'] ?? 0) ?> participante(s) con
                datos contradictorios (filas <?= e(implode(', ', array_map('intval', (array) ($r['filas_conflicto'] ?? [])))) ?>).
                Corrija esas filas y vuelva a cargar el archivo.
            </p>
        <?php elseif ($incorporacion['estado'] === 'fallida'): ?>
            <p class="alert alert-error" role="status">
                El archivo se prevalidó sin errores, pero la incorporación al maestro de participantes falló y no se
                incorporó ningún participante<?= ($r['motivo'] ?? '') === 'maestro_ocupado' ? ' (el maestro estaba siendo actualizado por otra operación)' : '' ?>.
                Vuelva a ejecutar la prevalidación para intentarlo de nuevo.
            </p>
        <?php elseif ($incorporacion['estado'] === 'bloqueada'): ?>
            <p class="alert alert-error" role="status">
                No se incorporaron participantes al maestro porque el archivo tiene errores. Corríjalos y vuelva a cargarlo.
            </p>
        <?php else: ?>
            <p class="alert" style="background:var(--color-info-bg);color:var(--color-info)" role="status">
                Esta prevalidación no registra una incorporación al maestro de participantes (se ejecutó con una versión
                anterior). Vuelva a ejecutarla para incorporar los participantes nuevos.
            </p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($estado === 'COMPLETADA'): ?>
        <p>
            <a class="btn btn-primary" data-descarga
               href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones/' . (int) $prevalidacion['id'] . '/descargar')) ?>">
                Descargar archivo <?= $totalErrores > 0 ? 'con errores marcados ' : ($totalAdvertencias > 0 ? 'con advertencias marcadas ' : '') ?>
            </a>
        </p>
    <?php endif; ?>

    <?php if ($estado === 'ERROR_TECNICO'): ?>
        <p class="alert alert-error">
            No fue posible procesar el archivo: <?= e((string) $prevalidacion['mensaje_error']) ?>.
            Esto es un error técnico, no un resultado de prevalidación. La carga volvió al
            estado "Pendiente" para que pueda intentarlo nuevamente.
        </p>
    <?php elseif ($estado === 'EN_PROCESO'): ?>
        <p class="alert alert-error">Esta prevalidación todavía está en proceso.</p>
    <?php elseif ($detalles === []): ?>
        <p class="alert alert-success">El archivo no presentó errores ni advertencias según las validaciones implementadas.</p>
    <?php else: ?>
        <?php if ($totalAdvertencias > 0): ?>
            <div class="alert alert-warning" role="note">
                <?php if ($totalErrores === 0): ?>
                    <p>No se encontraron errores en las validaciones locales.</p>
                <?php endif; ?>
                <p>
                    Las advertencias no impiden la prevalidación local. Las comprobaciones pendientes deberán
                    realizarse en el SNIES oficial. La prevalidación local no equivale a la aceptación del Ministerio.
                </p>
            </div>
        <?php endif; ?>
        <h2 class="section-title">Detalle</h2>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Tipo</th>
                    <th>Código</th>
                    <th>Categoría</th>
                    <th>Hoja</th>
                    <th>Fila</th>
                    <th>Celda</th>
                    <th>Columna/Campo</th>
                    <th>Mensaje</th>
                    <th>Valor actual</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($detalles as $detalle): ?>
                    <tr>
                        <td>
                            <span class="badge <?= $detalle['tipo'] === 'error' ? 'badge-danger' : ($detalle['tipo'] === 'advertencia' ? 'badge-warning' : 'badge-muted') ?>">
                                <?= e((string) $detalle['tipo']) ?>
                            </span>
                        </td>
                        <td><?= e((string) $detalle['codigo']) ?></td>
                        <td><?= e((string) $detalle['categoria']) ?></td>
                        <td><?= e((string) ($detalle['hoja'] ?? '')) ?></td>
                        <td><?= e((string) ($detalle['fila'] ?? '')) ?></td>
                        <td><?= e((string) ($detalle['celda'] ?? '')) ?></td>
                        <td><?= e((string) ($detalle['campo'] ?? $detalle['columna'] ?? '')) ?></td>
                        <td><?= e((string) $detalle['mensaje']) ?></td>
                        <td><?= e($valorLegible($detalle['valor_actual'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
