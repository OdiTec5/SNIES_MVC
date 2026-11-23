<?php
/** @var array<int,array<string,mixed>> $modulos */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Módulos — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <div class="tabs">
        <a class="tabs__item" href="<?= e(url('admin/plantillas')) ?>">Gestión de plantillas</a>
        <a class="tabs__item is-active" href="<?= e(url('modulos')) ?>">Módulos</a>
    </div>
    <h1 class="page-title">Módulos</h1>
    <p class="page-subtitle">Catálogo de módulos de la plataforma (compartido por todas las instituciones).</p>

    <p><a class="btn btn-primary" href="<?= e(url('modulos/crear')) ?>">+ Nuevo módulo</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Descripción</th>
                <th>Dependencia</th>
                <th>Orden</th>
                <th>Estado</th>
                <th>Plantillas</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($modulos as $modulo): ?>
                <tr>
                    <td><?= e($modulo['nombre']) ?></td>
                    <td><?= e((string) ($modulo['descripcion'] ?? '')) ?></td>
                    <td>
                        <?php if ($modulo['dependencia_nombre'] !== null): ?>
                            <?= e((string) $modulo['institucion_nombre']) ?> — <?= e((string) $modulo['dependencia_nombre']) ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td><?= (int) $modulo['orden'] ?></td>
                    <td>
                        <span class="badge <?= ((int) $modulo['activo']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $modulo['activo']) === 1 ? 'Activo' : 'Inactivo' ?>
                        </span>
                    </td>
                    <td>
                        <a href="<?= e(url('modulos/' . (int) $modulo['id'] . '/plantillas')) ?>">
                            <?= (int) $modulo['total_plantillas'] ?>
                        </a>
                    </td>
                    <td>
                        <a class="btn btn-primary btn-sm" href="<?= e(url('modulos/' . (int) $modulo['id'] . '/plantillas')) ?>">Gestionar plantillas</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('modulos/' . (int) $modulo['id'] . '/editar')) ?>">Editar</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('modulos/' . (int) $modulo['id'] . '/usuarios')) ?>">Usuarios autorizados</a>

                        <form method="post" action="<?= e(url('modulos/' . (int) $modulo['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $modulo['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($modulos === []): ?>
                <tr><td colspan="7">Todavía no hay módulos registrados.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
