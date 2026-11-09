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
    <title>Solicitar acceso — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<main class="container container--narrow" style="padding-top:64px">
    <h1 class="page-title">Prevalidador SNIES/HECAA</h1>
    <p class="page-subtitle">Solicitud de acceso para personal institucional.</p>

    <?php if ($enviado): ?>
        <p class="alert alert-success">
            Su solicitud fue registrada. Un administrador la revisará y, si es aprobada,
            podrá iniciar sesión con el correo y la contraseña indicados.
        </p>
        <p><a class="btn btn-secondary" href="<?= e(url('login')) ?>">Ir a iniciar sesión</a></p>
    <?php else: ?>
        <form method="post" action="<?= e(url('registro')) ?>" class="form-card">
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="nombre">Nombre completo</label>
                <input class="form-control" type="text" id="nombre" name="nombre" maxlength="150" required
                       value="<?= e((string) ($valores['nombre'] ?? '')) ?>">
                <?php if (isset($errores['nombre'])): ?>
                    <span class="field-error"><?= e($errores['nombre']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="email">Correo institucional</label>
                <input class="form-control" type="email" id="email" name="email" maxlength="150" required
                       value="<?= e((string) ($valores['email'] ?? '')) ?>">
                <?php if (isset($errores['email'])): ?>
                    <span class="field-error"><?= e($errores['email']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="institucion_id">Institución</label>
                <select class="form-control" id="institucion_id" name="institucion_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($instituciones as $institucion): ?>
                        <option value="<?= (int) $institucion['id'] ?>"
                            <?= ((int) ($valores['institucion_id'] ?? 0) === (int) $institucion['id']) ? 'selected' : '' ?>>
                            <?= e($institucion['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['institucion_id'])): ?>
                    <span class="field-error"><?= e($errores['institucion_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="dependencia_id">Dependencia (opcional)</label>
                <select class="form-control" id="dependencia_id" name="dependencia_id">
                    <option value="">-- Sin dependencia --</option>
                    <?php foreach ($dependencias as $dependencia): ?>
                        <option value="<?= (int) $dependencia['id'] ?>"
                            <?= ((int) ($valores['dependencia_id'] ?? 0) === (int) $dependencia['id']) ? 'selected' : '' ?>>
                            <?= e($dependencia['institucion_nombre']) ?> — <?= e($dependencia['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['dependencia_id'])): ?>
                    <span class="field-error"><?= e($errores['dependencia_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="password">Contraseña</label>
                <input class="form-control" type="password" id="password" name="password" required>
                <p class="helper-text">Mínimo 8 caracteres.</p>
                <?php if (isset($errores['password'])): ?>
                    <span class="field-error"><?= e($errores['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="password_confirmacion">Confirmar contraseña</label>
                <input class="form-control" type="password" id="password_confirmacion" name="password_confirmacion" required>
            </div>

            <div class="form-group">
                <label for="mensaje">Para qué necesita acceso (opcional)</label>
                <textarea class="form-control" id="mensaje" name="mensaje" rows="3" maxlength="1000"><?= e((string) ($valores['mensaje'] ?? '')) ?></textarea>
                <?php if (isset($errores['mensaje'])): ?>
                    <span class="field-error"><?= e($errores['mensaje']) ?></span>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary">Enviar solicitud</button>
        </form>
        <p style="margin-top:12px"><a href="<?= e(url('login')) ?>">&larr; Ya tengo una cuenta</a></p>
    <?php endif; ?>
</main>
</body>
</html>
