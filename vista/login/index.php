<?php
/** @var string|null $error */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Iniciar sesión — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <h1>Iniciar sesión</h1>

    <?php if ($error !== null): ?>
        <p role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="">
        <?= csrf_field() ?>

        <p>
            <label for="email">Correo electrónico</label><br>
            <input type="email" id="email" name="email" required autofocus>
        </p>

        <p>
            <label for="password">Contraseña</label><br>
            <input type="password" id="password" name="password" required>
        </p>

        <button type="submit">Ingresar</button>
    </form>
</body>
</html>
