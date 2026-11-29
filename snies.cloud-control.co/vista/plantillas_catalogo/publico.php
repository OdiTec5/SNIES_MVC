<?php
/** @var array<int,array<string,mixed>> $modulos */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Plantillas oficiales — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Plantillas oficiales</h1>
    <p class="page-subtitle">
        Plantillas publicadas por módulo. Descargue la versión vigente, diligénciela y luego
        súbala en "Mis cargas" para ejecutar la prevalidación.
    </p>

    <?php if ($modulos === []): ?>
        <p>Todavía no hay módulos activos con plantillas disponibles.</p>
    <?php endif; ?>

    <?php foreach ($modulos as $modulo): ?>
        <?php if ($modulo['plantillas'] === []): ?>
            <?php continue; ?>
        <?php endif; ?>
        <section class="module-block">
            <div class="module-block__header">
                <h2 class="module-block__title"><?= e($modulo['nombre']) ?></h2>
                <span class="module-block__stats">
                    <?= (int) $modulo['plantillas_cargadas'] ?> de <?= (int) $modulo['total_plantillas'] ?> disponible(s)
                </span>
            </div>

            <div class="card-grid">
                <?php foreach ($modulo['plantillas'] as $plantilla): ?>
                    <article class="card">
                        <h3 class="card__title"><?= e($plantilla['nombre']) ?></h3>

                        <?php if ($plantilla['version_activa_id'] !== null): ?>
                            <p class="card__meta"><span class="badge badge-success">Disponible</span></p>
                            <p class="card__meta">Versión: <?= e((string) $plantilla['version_activa']) ?></p>
                            <?php if ($plantilla['fecha_publicacion'] !== null): ?>
                                <p class="card__meta">Publicada: <?= e((string) $plantilla['fecha_publicacion']) ?></p>
                            <?php endif; ?>
                            <div class="card__actions">
                                <a class="btn btn-primary btn-sm" data-descarga
                                   href="<?= e(url('plantillas/versiones/' . (int) $plantilla['version_activa_id'] . '/descargar')) ?>">
                                    Descargar
                                </a>
                            </div>
                        <?php else: ?>
                            <p class="card__meta"><span class="badge badge-muted">Pendiente de publicación</span></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</main>
</body>
</html>
