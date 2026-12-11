<?php
/** @var bool $enviado */
/** @var string|null $error */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PVS | Recuperar contraseña</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/login.css')) ?>?v=<?= asset_version('assets/css/login.css') ?>">
</head>
<body class="login-body">
<main class="login-card">
    <img class="login-card__logo" src="<?= e(url('assets/images/login-logo-ua.png')) ?>"
         alt="Universidad del Atlántico — Vigilada Mineducación">
    <p class="login-card__subtitle">Recuperar contraseña</p>

    <?php /* SEC-006 (v1.2.0): el envío de enlaces por correo no está habilitado
             (sin SMTP configurado). El restablecimiento lo realiza un administrador
             desde Administración > Usuarios. El servicio de enlaces se conserva
             para una versión posterior; esta vista no promete un correo. */ ?>
    <?php if ($enviado): ?>
        <p class="login-info-text">
            Si el correo ingresado corresponde a una cuenta activa, solicite el restablecimiento
            de su contraseña a un administrador institucional: en esta versión no se envían
            enlaces de recuperación por correo.
        </p>
    <?php else: ?>
        <?php if ($error !== null): ?>
            <p class="login-alert"><?= e($error) ?></p>
        <?php endif; ?>

        <p class="login-info-text">
            Para restablecer su contraseña, comuníquese con un administrador institucional e
            indíquele el correo electrónico de su cuenta. El administrador le asignará una
            contraseña nueva, que podrá cambiar después desde «Mi perfil».
        </p>
        <p class="login-info-text">
            Por seguridad, nunca comparta su contraseña actual: el administrador no la necesita.
        </p>
    <?php endif; ?>

    <a class="login-back" href="<?= e(url('login')) ?>">&larr; Volver a iniciar sesión</a>
</main>
</body>
</html>
