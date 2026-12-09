<?php
/** @var array<int,array<string,mixed>> $modulos */
/** @var bool $puedeGestionar */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestión de plantillas oficiales — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <div class="tabs">
        <a class="tabs__item is-active" href="<?= e(url('admin/plantillas')) ?>">Gestión de plantillas</a>
        <a class="tabs__item" href="<?= e(url('modulos')) ?>">Módulos</a>
    </div>
    <h1 class="page-title">Gestión de plantillas oficiales</h1>
    <p class="page-subtitle">
        Catálogo completo agrupado por módulo. El sistema está preparado para las 52 plantillas
        oficiales: los módulos/plantillas que todavía no tengan un archivo oficial cargado se
        muestran como "Pendiente" hasta que se suba su Excel real.
    </p>

    <?php if ($modulos === []): ?>
        <p>Todavía no hay módulos registrados. <a href="<?= e(url('modulos/crear')) ?>">Crear el primer módulo</a>.</p>
    <?php endif; ?>

    <?php foreach ($modulos as $modulo): ?>
        <section class="module-block">
            <div class="module-block__header">
                <h2 class="module-block__title">
                    <?= e($modulo['nombre']) ?>
                    <?php if ((int) $modulo['activo'] !== 1): ?>
                        <span class="badge badge-muted">Módulo inactivo</span>
                    <?php endif; ?>
                </h2>
                <span class="module-block__stats">
                    <?= (int) $modulo['total_plantillas'] ?> plantilla(s)
                    &middot; <?= (int) $modulo['plantillas_cargadas'] ?> cargada(s)
                    &middot; <?= (int) $modulo['plantillas_pendientes'] ?> pendiente(s)
                </span>
            </div>

            <?php if ($modulo['plantillas'] === []): ?>
                <div class="card-grid">
                    <p>Este módulo todavía no tiene plantillas registradas.
                        <?php if ($puedeGestionar): ?>
                            <a href="<?= e(url('plantillas/crear?modulo_id=' . (int) $modulo['id'])) ?>">+ Nueva plantilla</a>
                        <?php endif; ?>
                    </p>
                </div>
            <?php else: ?>
                <div class="card-grid">
                    <?php foreach ($modulo['plantillas'] as $plantilla): ?>
                        <article class="card">
                            <h3 class="card__title"><?= e($plantilla['nombre']) ?></h3>

                            <?php if ($plantilla['version_activa_id'] !== null): ?>
                                <p class="card__meta"><span class="badge badge-success">Cargada</span></p>
                                <p class="card__meta">Versión: <?= e((string) $plantilla['version_activa']) ?></p>
                                <?php if ($plantilla['fecha_publicacion'] !== null): ?>
                                    <p class="card__meta">Publicada: <?= e((string) $plantilla['fecha_publicacion']) ?></p>
                                <?php endif; ?>
                                <p class="card__meta">Archivo: <?= e((string) $plantilla['nombre_archivo_original']) ?></p>
                                <?php if ($plantilla['tamano_bytes'] !== null): ?>
                                    <p class="card__meta">
                                        <?= number_format((float) $plantilla['tamano_bytes'] / 1024, 1) ?> KB
                                    </p>
                                <?php endif; ?>
                            <?php else: ?>
                                <p class="card__meta"><span class="badge badge-muted">Pendiente</span></p>
                                <?php if ((int) $plantilla['total_versiones'] > 0): ?>
                                    <p class="helper-text">Tiene versiones anteriores sin publicar.</p>
                                <?php endif; ?>
                            <?php endif; ?>

                            <div class="card__actions">
                                <?php if ($plantilla['version_activa_id'] !== null): ?>
                                    <a class="btn btn-secondary btn-sm" data-descarga
                                       href="<?= e(url('plantillas/versiones/' . (int) $plantilla['version_activa_id'] . '/descargar')) ?>">
                                        Descargar
                                    </a>
                                <?php endif; ?>

                                <a class="btn btn-secondary btn-sm"
                                   href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">
                                    Ver versiones
                                </a>

                                <?php if ($puedeGestionar): ?>
                                    <a class="btn btn-primary btn-sm"
                                       href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones/crear')) ?>">
                                        <?= $plantilla['version_activa_id'] !== null ? 'Nueva versión' : 'Subir plantilla' ?>
                                    </a>

                                    <?php if ($plantilla['version_activa_id'] !== null): ?>
                                        <button type="button" class="btn btn-danger btn-sm" data-delete-trigger
                                                data-delete-plantilla="<?= e($plantilla['nombre']) ?>"
                                                data-delete-version="<?= e((string) $plantilla['version_activa']) ?>"
                                                data-delete-action="<?= e(url('plantillas/versiones/' . (int) $plantilla['version_activa_id'] . '/eliminar')) ?>">
                                            Eliminar
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</main>

<?php if ($puedeGestionar): ?>
    <?php require base_path('vista/partials/modal_plantilla.php'); ?>
<?php endif; ?>
</body>
</html>
