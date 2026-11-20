<?php
/** @var bool $enviado */
/** @var string|null $error */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperar contraseña — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/login.css')) ?>?v=<?= asset_version('assets/css/login.css') ?>">
</head>
<body class="login-body">
<main class="login-card">
    <img class="login-card__logo" src="<?= e(url('assets/images/login-logo-ua.png')) ?>"
         alt="Universidad del Atlántico — Vigilada Mineducación">
    <p class="login-card__subtitle">Recuperar contraseña</p>

    <?php if ($enviado): ?>
        <p class="login-info-text">
            Si el correo ingresado corresponde a una cuenta activa, en unos minutos recibirá un
            enlace para restablecer su contraseña. El enlace es de un solo uso y expira en
            60&nbsp;minutos.
        </p>
        <p class="login-info-text">
            Si no lo recibe, verifique la bandeja de correo no deseado o comuníquese con un
            administrador institucional.
        </p>
    <?php else: ?>
        <?php if ($error !== null): ?>
            <p class="login-alert"><?= e($error) ?></p>
        <?php endif; ?>

        <p class="login-info-text">
            Ingrese el correo electrónico de su cuenta y le enviaremos un enlace para
            restablecer su contraseña.
        </p>

        <form method="post" action="<?= e(url('login/recuperar')) ?>">
            <?= csrf_field() ?>

            <div class="login-field">
                <label for="email">Correo electrónico</label>
                <input class="login-input" type="email" id="email" name="email" required autofocus
                       placeholder="nombre@correo.com">
            </div>

            <button type="submit" class="login-submit">Enviar enlace</button>
        </form>
    <?php endif; ?>

    <a class="login-back" href="<?= e(url('login')) ?>">&larr; Volver a iniciar sesión</a>
</main>
</body>
</html>
