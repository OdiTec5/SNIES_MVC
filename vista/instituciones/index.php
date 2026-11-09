<?php
/** @var array<int,array<string,mixed>> $instituciones */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Instituciones — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Instituciones</h1>

    <p><a class="btn btn-primary" href="<?= e(url('admin/instituciones/crear')) ?>">+ Nueva institución</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Código SNIES</th>
                <th>Nombre</th>
                <th>Sigla</th>
                <th>Tipo</th>
                <th>Dependencias</th>
                <th>Usuarios</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($instituciones as $institucion): ?>
                <tr>
                    <td><?= e($institucion['codigo_snies']) ?></td>
                    <td><?= e($institucion['nombre']) ?></td>
                    <td><?= e((string) ($institucion['sigla'] ?? '')) ?></td>
                    <td><?= e((string) ($institucion['tipo'] ?? '')) ?></td>
                    <td><?= (int) $institucion['total_dependencias'] ?></td>
                    <td><?= (int) $institucion['total_usuarios'] ?></td>
                    <td>
                        <span class="badge <?= ((int) $institucion['activo']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $institucion['activo']) === 1 ? 'Activa' : 'Inactiva' ?>
                        </span>
                    </td>
                    <td>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/instituciones/' . (int) $institucion['id'] . '/editar')) ?>">Editar</a>
                        <form method="post" action="<?= e(url('admin/instituciones/' . (int) $institucion['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $institucion['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($instituciones === []): ?>
                <tr><td colspan="8">No hay instituciones registradas.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
