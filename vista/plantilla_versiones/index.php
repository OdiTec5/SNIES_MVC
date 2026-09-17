<?php
/** @var array<string,mixed> $plantilla */
/** @var array<int,array<string,mixed>> $versiones */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Versiones — <?= e($plantilla['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos/' . (int) $plantilla['modulo_id'] . '/plantillas')) ?>">&larr; Plantillas</a>
    <h1 class="page-title">Versiones de: <?= e($plantilla['nombre']) ?></h1>
    <p class="page-subtitle">
        Solo puede haber una versión activa (publicada) a la vez; el histórico se conserva
        siempre, aunque se active una versión más reciente.
    </p>

    <p><a class="btn btn-primary" href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones/crear')) ?>">+ Nueva versión</a></p>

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
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/descargar')) ?>">Descargar</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/editar')) ?>">Editar</a>

                        <form method="post" action="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $version['activa']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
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
</body>
</html>
