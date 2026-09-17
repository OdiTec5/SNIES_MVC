<?php
/** @var array<int,array<string,mixed>> $usuarios */
/** @var array<int,bool> $idsAdmin */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Usuarios — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Usuarios</h1>

    <p><a class="btn btn-primary" href="<?= e(url('admin/usuarios/crear')) ?>">+ Nuevo usuario</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Correo</th>
                <th>Institución</th>
                <th>Dependencia</th>
                <th>Roles</th>
                <th>Estado</th>
                <th>Creado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($usuarios as $usuario): ?>
                <tr>
                    <td>
                        <?php if (isset($idsAdmin[(int) $usuario['id']])): ?>
                            <span class="star-admin" title="Rol administrativo">&#9733;</span>
                        <?php endif; ?>
                        <?= e($usuario['nombre']) ?>
                    </td>
                    <td><?= e($usuario['email']) ?></td>
                    <td><?= e((string) ($usuario['institucion_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($usuario['dependencia_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($usuario['roles_nombres'] ?? 'Sin roles')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $usuario['activo']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $usuario['activo']) === 1 ? 'Activo' : 'Inactivo' ?>
                        </span>
                    </td>
                    <td><?= e((string) $usuario['created_at']) ?></td>
                    <td>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/editar')) ?>">Editar</a>

                        <form method="post"
                              action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/' . (((int) $usuario['activo']) === 1 ? 'desactivar' : 'activar'))) ?>"
                              class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $usuario['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($usuarios === []): ?>
                <tr><td colspan="8">No hay usuarios registrados.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
