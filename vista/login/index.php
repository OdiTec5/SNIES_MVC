<?php
/** @var string|null $error */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<main class="container container--narrow" style="padding-top:64px">
    <h1 class="page-title">Prevalidador SNIES/HECAA</h1>
    <p class="page-subtitle">Ingrese con su cuenta institucional.</p>

    <?php if ($error !== null): ?>
        <p class="alert alert-error"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="email">Correo electrónico</label>
            <input class="form-control" type="email" id="email" name="email" required autofocus>
        </div>

        <div class="form-group">
            <label for="password">Contraseña</label>
            <input class="form-control" type="password" id="password" name="password" required>
        </div>

        <button type="submit" class="btn btn-primary">Ingresar</button>
    </form>
</main>
</body>
</html>
