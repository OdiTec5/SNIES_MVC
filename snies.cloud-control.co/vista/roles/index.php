<?php
/** @var array<int,array<string,mixed>> $roles */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Roles y permisos — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <div class="tabs">
        <a class="tabs__item" href="<?= e(url('admin/usuarios')) ?>">Usuarios</a>
        <a class="tabs__item is-active" href="<?= e(url('admin/roles')) ?>">Roles y permisos</a>
        <a class="tabs__item" href="<?= e(url('admin/solicitudes-registro')) ?>">Solicitudes de registro</a>
    </div>
    <h1 class="page-title">Roles y permisos</h1>
    <p class="page-subtitle">Los permisos de este proyecto se administran por rol (no hay permisos directos por usuario); asigne roles a cada cuenta desde su ficha en Gestión de usuarios.</p>

    <p><a class="btn btn-primary" href="<?= e(url('admin/roles/crear')) ?>">+ Nuevo rol</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Slug</th>
                <th>Descripción</th>
                <th>Usuarios</th>
                <th>Permisos</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($roles as $rol): ?>
                <tr>
                    <td><?= e($rol['nombre']) ?></td>
                    <td><?= e($rol['slug']) ?></td>
                    <td><?= e((string) ($rol['descripcion'] ?? '')) ?></td>
                    <td><?= (int) $rol['total_usuarios'] ?></td>
                    <td><?= (int) $rol['total_permisos'] ?></td>
                    <td>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/roles/' . (int) $rol['id'] . '/editar')) ?>">Editar</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
