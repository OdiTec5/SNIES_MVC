<?php
/** @var string|null $error */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PVS | Iniciar sesión</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/login.css')) ?>?v=<?= asset_version('assets/css/login.css') ?>">
</head>
<body class="login-body">
<main class="login-card">
    <img class="login-card__logo" src="<?= e(url('assets/images/login-logo-ua.png')) ?>"
         alt="Universidad del Atlántico — Vigilada Mineducación">
    <p class="login-identidad">
        <span class="login-identidad__sigla">PVS</span>
        <span class="login-identidad__nombre">(Prevalidador SNIES)</span>
    </p>

    <?php if ($error !== null): ?>
        <p class="login-alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(url('login')) ?>">
        <?= csrf_field() ?>

        <div class="login-field">
            <label for="email">Correo electrónico</label>
            <input class="login-input" type="email" id="email" name="email" required autofocus
                   placeholder="nombre@correo.com">
        </div>

        <div class="login-field">
            <label for="password">Contraseña</label>
            <div class="login-password-wrap">
                <input class="login-input" type="password" id="password" name="password" required>
                <button type="button" class="login-password-toggle" id="password-toggle"
                        aria-label="Mostrar contraseña" aria-pressed="false">
                    <svg class="icon-eye" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                    <svg class="icon-eye-off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden>
                        <path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a21.6 21.6 0 0 1 5.06-6.06M9.9 4.24A10.4 10.4 0 0 1 12 4c7 0 11 8 11 8a21.6 21.6 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                        <path d="M1 1l22 22"></path>
                    </svg>
                </button>
            </div>
        </div>

        <a class="login-forgot" href="<?= e(url('login/recuperar')) ?>">¿Olvidó su contraseña?</a>

        <button type="submit" class="login-submit">&rarr; Entrar</button>
    </form>

    <a class="login-register" href="<?= e(url('registro')) ?>">Regístrate</a>
</main>
<script>
(function () {
    var boton = document.getElementById('password-toggle');
    var campo = document.getElementById('password');

    if (!boton || !campo) {
        return;
    }

    var iconoOjo = boton.querySelector('.icon-eye');
    var iconoOjoTachado = boton.querySelector('.icon-eye-off');

    boton.addEventListener('click', function () {
        var mostrando = campo.type === 'text';

        campo.type = mostrando ? 'password' : 'text';
        boton.setAttribute('aria-pressed', String(!mostrando));
        boton.setAttribute('aria-label', mostrando ? 'Mostrar contraseña' : 'Ocultar contraseña');
        iconoOjo.hidden = !mostrando;
        iconoOjoTachado.hidden = mostrando;
    });
})();
</script>
</body>
</html>
