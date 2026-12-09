<?php
/** @var array<string,mixed> $modulo */
/** @var array<int,array<string,mixed>> $plantillas */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($modulo['nombre']) ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mis-modulos')) ?>">&larr; Mis módulos</a>
    <h1 class="page-title"><?= e($modulo['nombre']) ?></h1>
    <p class="page-subtitle"><?= e((string) ($modulo['descripcion'] ?? '')) ?></p>

    <?php if ($plantillas === []): ?>
        <p class="alert alert-error">Este módulo todavía no tiene plantillas activas.</p>
    <?php else: ?>
        <div class="card-grid">
            <?php foreach ($plantillas as $plantilla): ?>
                <article class="card">
                    <h3 class="card__title"><?= e($plantilla['nombre']) ?></h3>
                    <?php if (($plantilla['descripcion'] ?? '') !== ''): ?>
                        <p class="card__meta"><?= e((string) $plantilla['descripcion']) ?></p>
                    <?php endif; ?>

                    <p class="card__meta">
                        <?php if ($plantilla['version_activa'] !== null): ?>
                            Versión activa: v<?= e((string) $plantilla['version_activa']) ?>
                        <?php else: ?>
                            <span class="badge badge-danger">Sin versión activa</span>
                        <?php endif; ?>
                    </p>

                    <p class="card__meta">
                        <?php if (!$plantilla['tiene_archivo_activo']): ?>
                            <span class="badge badge-danger" title="No tiene ninguna versión activa con archivo cargado">Sin archivo</span>
                        <?php elseif (!$plantilla['tiene_validacion_transversal_activa']): ?>
                            <span class="badge badge-info" title="Ejecuta las validaciones generales (estructura, completitud, formato y consistencia). La comparación contra el maestro de Participantes no está activa para esta plantilla (no configurada, no aplicable, o excluida).">Validación general</span>
                        <?php else: ?>
                            <span class="badge badge-success" title="Ejecuta las validaciones generales y, además, la validación transversal contra el maestro de Participantes (existencia de NUM_DOCUMENTO y, si la hoja los trae, PRIMER_NOMBRE y PRIMER_APELLIDO; el detalle por hoja aparece en el resultado).">Validación general + Participantes</span>
                        <?php endif; ?>
                    </p>

                    <div class="card__actions">
                        <?php if ($plantilla['tiene_archivo_activo']): ?>
                            <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url('plantillas/versiones/' . (int) $plantilla['version_activa_id'] . '/descargar')) ?>">Descargar</a>
                        <?php endif; ?>
                        <a class="btn btn-primary btn-sm" href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargar?plantilla_id=' . (int) $plantilla['id'])) ?>">Cargar archivo</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargas?plantilla_id=' . (int) $plantilla['id'])) ?>">Historial</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
