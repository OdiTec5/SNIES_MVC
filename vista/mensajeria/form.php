<?php
/** @var array<int,array<string,mixed>> $destinatarios */
/** @var array<string,mixed> $valores */
/** @var array<string,string> $errores */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nuevo mensaje — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mensajeria')) ?>">&larr; Mensajería</a>
    <h1 class="page-title">Nuevo mensaje</h1>

    <form method="post" action="<?= e(url('mensajeria')) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="destinatario_id">Para</label>
            <select class="form-control" id="destinatario_id" name="destinatario_id" required>
                <option value="">Seleccione un destinatario&hellip;</option>
                <?php foreach ($destinatarios as $destinatario): ?>
                    <option value="<?= (int) $destinatario['id'] ?>"
                        <?= ((int) ($valores['destinatario_id'] ?? 0)) === (int) $destinatario['id'] ? 'selected' : '' ?>>
                        <?= e((string) $destinatario['nombre']) ?> (<?= e((string) $destinatario['email']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errores['destinatario_id'])): ?>
                <span class="field-error"><?= e($errores['destinatario_id']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="asunto">Asunto</label>
            <input class="form-control" type="text" id="asunto" name="asunto" maxlength="200"
                   value="<?= e((string) ($valores['asunto'] ?? '')) ?>" required>
            <?php if (isset($errores['asunto'])): ?>
                <span class="field-error"><?= e($errores['asunto']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="cuerpo">Mensaje</label>
            <textarea class="form-control" id="cuerpo" name="cuerpo" rows="6" required><?= e((string) ($valores['cuerpo'] ?? '')) ?></textarea>
            <?php if (isset($errores['cuerpo'])): ?>
                <span class="field-error"><?= e($errores['cuerpo']) ?></span>
            <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Enviar</button>
    </form>
</main>
</body>
</html>
