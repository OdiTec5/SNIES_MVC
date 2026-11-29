<?php
/** @var array<string,mixed> $plantilla */
/** @var array<int,array<string,mixed>> $versiones */
/** @var string|null $errorEliminacion */
/** @var string|null $mensajeCreacion */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Versiones — <?= e($plantilla['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos/' . (int) $plantilla['modulo_id'] . '/plantillas')) ?>">&larr; Plantillas del módulo</a>
    <h1 class="page-title">Versiones de: <?= e($plantilla['nombre']) ?></h1>
    <p class="page-subtitle">
        Solo puede haber una versión activa (publicada) a la vez; el histórico se conserva
        siempre, aunque se active una versión más reciente.
    </p>

    <?php if (!empty($mensajeCreacion)): ?>
        <div class="alert alert-success"><?= e($mensajeCreacion) ?></div>
    <?php endif; ?>

    <p>
        <a class="btn btn-primary" href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones/crear')) ?>">
            <?= $versiones === [] ? '+ Subir archivo oficial' : '+ Nueva versión' ?>
        </a>
    </p>

    <?php if (!empty($errorEliminacion)): ?>
        <div class="alert alert-error"><?= e($errorEliminacion) ?></div>
    <?php endif; ?>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Versión</th>
                <th>Archivo</th>
                <th>Tamaño</th>
                <th>Publicación</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($versiones as $version): ?>
                <tr>
                    <td><?= e($version['version']) ?></td>
                    <td><?= e((string) ($version['nombre_archivo_original'] ?? '')) ?></td>
                    <td>
                        <?= $version['tamano_bytes'] !== null
                            ? number_format((float) $version['tamano_bytes'] / 1024, 1) . ' KB'
                            : '-' ?>
                    </td>
                    <td><?= e((string) ($version['fecha_publicacion'] ?? '')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $version['activa']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $version['activa']) === 1 ? 'Activa' : 'Inactiva' ?>
                        </span>
                    </td>
                    <td>
                        <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/descargar')) ?>">Descargar</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/editar')) ?>">Editar</a>

                        <form method="post" action="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $version['activa']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>

                        <button type="button" class="btn btn-danger btn-sm" data-delete-trigger
                                data-delete-plantilla="<?= e($plantilla['nombre']) ?>"
                                data-delete-version="<?= e($version['version']) ?>"
                                data-delete-action="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/eliminar')) ?>">
                            Eliminar
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($versiones === []): ?>
                <tr><td colspan="6">Esta plantilla todavía no tiene ninguna versión cargada.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>

<?php require base_path('vista/partials/modal_plantilla.php'); ?>
</body>
</html>
