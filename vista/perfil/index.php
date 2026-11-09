<?php
/** @var array<string,mixed> $usuario */
/** @var array<int,array{nombre:string,slug:string}> $roles */
/** @var array<string,string> $errores */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mi perfil — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Mi perfil</h1>

    <div class="form-card">
        <p class="card__meta"><strong>Nombre:</strong> <?= e((string) $usuario['nombre']) ?></p>
        <p class="card__meta"><strong>Correo:</strong> <?= e((string) $usuario['email']) ?></p>
        <p class="card__meta"><strong>Institución:</strong> <?= e((string) ($usuario['institucion_nombre'] ?? 'Sin asignar')) ?></p>
        <p class="card__meta"><strong>Dependencia:</strong> <?= e((string) ($usuario['dependencia_nombre'] ?? 'Sin asignar')) ?></p>
        <p class="card__meta">
            <strong>Roles:</strong>
            <?= $roles === [] ? 'Sin roles asignados' : e(implode(', ', array_column($roles, 'nombre'))) ?>
        </p>
        <p class="helper-text">
            Para corregir su nombre, correo, institución o dependencia, comuníquese con el administrador.
        </p>
    </div>

    <h2 class="section-title">Cambiar contraseña</h2>

    <form method="post" action="<?= e(url('perfil/password')) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="password_actual">Contraseña actual</label>
            <input class="form-control" type="password" id="password_actual" name="password_actual" required>
            <?php if (isset($errores['password_actual'])): ?>
                <span class="field-error"><?= e($errores['password_actual']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="password_nueva">Nueva contraseña</label>
            <input class="form-control" type="password" id="password_nueva" name="password_nueva" required>
            <?php if (isset($errores['password_nueva'])): ?>
                <span class="field-error"><?= e($errores['password_nueva']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="password_confirmacion">Confirmar nueva contraseña</label>
            <input class="form-control" type="password" id="password_confirmacion" name="password_confirmacion" required>
        </div>

        <button type="submit" class="btn btn-primary">Actualizar contraseña</button>
    </form>
</main>
</body>
</html>
