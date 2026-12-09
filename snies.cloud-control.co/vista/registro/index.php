<?php
/** @var array<int,array<string,mixed>> $instituciones */
/** @var array<int,array<string,mixed>> $dependencias */
/** @var array<string,string> $errores */
/** @var array<string,mixed> $valores */
/** @var bool $enviado */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PVS | Registro</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/login.css')) ?>?v=<?= asset_version('assets/css/login.css') ?>">
</head>
<body class="login-body login-body--registro">
<main class="login-card<?= $enviado ? '' : ' login-card--registro' ?>">
    <img class="login-card__logo" src="<?= e(url('assets/images/login-logo-ua.png')) ?>"
         alt="Universidad del Atlántico — Vigilada Mineducación">
    <h1 class="login-identidad">
        <span class="login-identidad__sigla">PVS</span>
        <span class="login-identidad__nombre">(Prevalidador SNIES)</span>
    </h1>
    <p class="login-card__lead">Solicitud de acceso para personal institucional.</p>

    <?php if ($enviado): ?>
        <p class="login-alert login-alert--success">
            Su solicitud fue registrada. Un administrador la revisará y, si es aprobada,
            podrá iniciar sesión con el correo y la contraseña indicados.
        </p>
        <a class="login-submit" href="<?= e(url('login')) ?>">Ir a iniciar sesión</a>
    <?php else: ?>
        <form class="login-form--registro" method="post" action="<?= e(url('registro')) ?>">
            <?= csrf_field() ?>

            <div class="login-field">
                <label for="nombre">Nombre completo</label>
                <input class="login-input" type="text" id="nombre" name="nombre" maxlength="150" required
                       value="<?= e((string) ($valores['nombre'] ?? '')) ?>">
                <?php if (isset($errores['nombre'])): ?>
                    <span class="login-field-error"><?= e($errores['nombre']) ?></span>
                <?php endif; ?>
            </div>

            <div class="login-field">
                <label for="email">Correo institucional</label>
                <input class="login-input" type="email" id="email" name="email" maxlength="150" required
                       value="<?= e((string) ($valores['email'] ?? '')) ?>">
                <?php if (isset($errores['email'])): ?>
                    <span class="login-field-error"><?= e($errores['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="login-field">
                <label for="institucion_id">Institución</label>
                <select class="login-input" id="institucion_id" name="institucion_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($instituciones as $institucion): ?>
                        <option value="<?= (int) $institucion['id'] ?>"
                            <?= ((int) ($valores['institucion_id'] ?? 0) === (int) $institucion['id']) ? 'selected' : '' ?>>
                            <?= e($institucion['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['institucion_id'])): ?>
                    <span class="login-field-error"><?= e($errores['institucion_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="login-field">
                <label for="dependencia_id">Dependencia (opcional)</label>
                <select class="login-input" id="dependencia_id" name="dependencia_id">
                    <option value="">-- Sin dependencia --</option>
                    <?php foreach ($dependencias as $dependencia): ?>
                        <option value="<?= (int) $dependencia['id'] ?>"
                            <?= ((int) ($valores['dependencia_id'] ?? 0) === (int) $dependencia['id']) ? 'selected' : '' ?>>
                            <?= e($dependencia['institucion_nombre']) ?> — <?= e($dependencia['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['dependencia_id'])): ?>
                    <span class="login-field-error"><?= e($errores['dependencia_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="login-field">
                <label for="password">Contraseña</label>
                <input class="login-input" type="password" id="password" name="password" required>
                <p class="login-helper">Mínimo 8 caracteres.</p>
                <?php if (isset($errores['password'])): ?>
                    <span class="login-field-error"><?= e($errores['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="login-field">
                <label for="password_confirmacion">Confirmar contraseña</label>
                <input class="login-input" type="password" id="password_confirmacion" name="password_confirmacion" required>
            </div>

            <div class="login-field login-field--completo">
                <label for="mensaje">Para qué necesita acceso (opcional)</label>
                <textarea class="login-input" id="mensaje" name="mensaje" rows="3" maxlength="1000"><?= e((string) ($valores['mensaje'] ?? '')) ?></textarea>
                <?php if (isset($errores['mensaje'])): ?>
                    <span class="login-field-error"><?= e($errores['mensaje']) ?></span>
                <?php endif; ?>
            </div>

            <button type="submit" class="login-submit">Enviar solicitud</button>
        </form>
        <a class="login-back" href="<?= e(url('login')) ?>">&larr; Ya tengo una cuenta</a>
    <?php endif; ?>
</main>
</body>
</html>
