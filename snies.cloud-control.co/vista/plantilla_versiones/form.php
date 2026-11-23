<?php
/** @var array<string,mixed> $plantilla */
/** @var array<string,mixed>|null $version */
/** @var array<string,string> $errores */
$esEdicion = $version !== null && isset($version['id']);
$accion = $esEdicion
    ? url('plantillas/versiones/' . (int) $version['id'])
    : url('plantillas/' . (int) $plantilla['id'] . '/versiones');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar versión' : 'Nueva versión' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">&larr; Versiones de <?= e($plantilla['nombre']) ?></a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar versión de: ' : 'Nueva versión de: ' ?><?= e($plantilla['nombre']) ?></h1>

    <form method="post" action="<?= e($accion) ?>" enctype="multipart/form-data" class="form-card">
        <?= csrf_field() ?>

        <?php if (!$esEdicion): ?>
            <div class="form-group">
                <label for="version">Versión</label>
                <input class="form-control" type="text" id="version" name="version" maxlength="20" required
                       value="<?= e((string) ($version['version'] ?? '')) ?>">
                <?php if (isset($errores['version'])): ?>
                    <span class="field-error"><?= e($errores['version']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="archivo">Archivo (.xlsx o .xls)</label>
                <input type="file" id="archivo" name="archivo" accept=".xlsx,.xls" required>
                <?php if (isset($errores['archivo'])): ?>
                    <span class="field-error"><?= e($errores['archivo']) ?></span>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <p><strong>Versión:</strong> <?= e((string) $version['version']) ?></p>
            <p class="helper-text"><strong>Archivo actual:</strong> <?= e((string) ($version['nombre_archivo_original'] ?? '')) ?> (no editable)</p>
        <?php endif; ?>

        <div class="form-group">
            <label for="fecha_publicacion">Fecha de publicación</label>
            <input class="form-control" type="date" id="fecha_publicacion" name="fecha_publicacion"
                   value="<?= e((string) ($version['fecha_publicacion'] ?? '')) ?>">
            <?php if (isset($errores['fecha_publicacion'])): ?>
                <span class="field-error"><?= e($errores['fecha_publicacion']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="notas">Notas</label>
            <textarea class="form-control" id="notas" name="notas"><?= e((string) ($version['notas'] ?? '')) ?></textarea>
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activa" name="activa" value="1"
                   <?= (!isset($version['activa']) || (int) $version['activa'] === 1) ? 'checked' : '' ?>>
            <label for="activa">Activa (publicada)</label>
        </div>
        <p class="helper-text">
            Al marcarla como activa, cualquier otra versión activa de esta misma plantilla se
            desactivará automáticamente — solo puede haber una versión publicada a la vez.
            Ninguna versión se elimina: el histórico permanece disponible.
        </p>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
