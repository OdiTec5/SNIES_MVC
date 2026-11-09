<?php
/** @var array<string,mixed> $modulo */
/** @var array<int,array<string,mixed>> $usuarios */
/** @var array<int,int> $asignados */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Usuarios autorizados — <?= e($modulo['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos')) ?>">&larr; Módulos</a>
    <h1 class="page-title">Usuarios autorizados: <?= e($modulo['nombre']) ?></h1>
    <p class="page-subtitle">
        Solo los usuarios marcados aquí pueden usar el espacio de trabajo de este módulo
        (consultar sus plantillas, cargar archivos y ver su historial). No afecta los
        permisos administrativos generales.
    </p>

    <form method="post" action="<?= e(url('modulos/' . (int) $modulo['id'] . '/usuarios')) ?>">
        <?= csrf_field() ?>

        <?php if ($usuarios === []): ?>
            <p>No hay usuarios registrados.</p>
        <?php else: ?>
            <?php foreach ($usuarios as $usuario): ?>
                <div class="form-check">
                    <input type="checkbox" id="usuario_<?= (int) $usuario['id'] ?>" name="usuarios[]"
                           value="<?= (int) $usuario['id'] ?>"
                        <?= in_array((int) $usuario['id'], $asignados, true) ? 'checked' : '' ?>>
                    <label for="usuario_<?= (int) $usuario['id'] ?>">
                        <?= e($usuario['nombre']) ?> (<?= e($usuario['email']) ?>)
                        <?php if (((int) $usuario['activo']) !== 1): ?>
                            <span class="badge badge-muted">Inactivo</span>
                        <?php endif; ?>
                    </label>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <button type="submit" class="btn btn-primary" style="margin-top:12px">Guardar</button>
    </form>
</main>
</body>
</html>
