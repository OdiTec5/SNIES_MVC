<?php
/** @var array<int,array<string,mixed>> $modulos */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mis módulos — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <h1 class="page-title">Mis módulos</h1>
    <p class="page-subtitle">Los módulos a los que tiene acceso autorizado.</p>

    <?php if ($modulos === []): ?>
        <p class="alert alert-error">
            Todavía no tiene ningún módulo asignado. Contacte a un administrador para que le
            autorice el acceso a un módulo.
        </p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Módulo</th>
                    <th>Descripción</th>
                    <th>Acciones</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($modulos as $modulo): ?>
                    <tr>
                        <td><?= e($modulo['nombre']) ?></td>
                        <td><?= e((string) ($modulo['descripcion'] ?? '')) ?></td>
                        <td>
                            <a class="btn btn-primary btn-sm" href="<?= e(url('mis-modulos/' . (int) $modulo['id'])) ?>">Entrar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
