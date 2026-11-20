<?php
/** @var array<int,array<string,mixed>> $dependencias */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dependencias — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Dependencias</h1>

    <p><a class="btn btn-primary" href="<?= e(url('admin/dependencias/crear')) ?>">+ Nueva dependencia</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Institución</th>
                <th>Nombre</th>
                <th>Sigla</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($dependencias as $dependencia): ?>
                <tr>
                    <td><?= e($dependencia['institucion_nombre']) ?></td>
                    <td><?= e($dependencia['nombre']) ?></td>
                    <td><?= e((string) ($dependencia['sigla'] ?? '')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $dependencia['activo']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $dependencia['activo']) === 1 ? 'Activa' : 'Inactiva' ?>
                        </span>
                    </td>
                    <td>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/dependencias/' . (int) $dependencia['id'] . '/editar')) ?>">Editar</a>
                        <form method="post" action="<?= e(url('admin/dependencias/' . (int) $dependencia['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $dependencia['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($dependencias === []): ?>
                <tr><td colspan="5">No hay dependencias registradas.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
