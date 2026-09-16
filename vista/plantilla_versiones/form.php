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
    <title><?= $esEdicion ? 'Editar versión' : 'Nueva versión' ?> — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">&larr; Versiones</a></p>
    <h1><?= $esEdicion ? 'Editar versión de: ' : 'Nueva versión de: ' ?><?= e($plantilla['nombre']) ?></h1>

    <form method="post" action="<?= e($accion) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>

        <?php if (!$esEdicion): ?>
            <p>
                <label>Versión<br>
                    <input type="text" name="version" maxlength="20" required
                           value="<?= e((string) ($version['version'] ?? '')) ?>">
                </label>
                <?php if (isset($errores['version'])): ?>
                    <br><span role="alert"><?= e($errores['version']) ?></span>
                <?php endif; ?>
            </p>

            <p>
                <label>Archivo (.xlsx o .xls)<br>
                    <input type="file" name="archivo" accept=".xlsx,.xls" required>
                </label>
                <?php if (isset($errores['archivo'])): ?>
                    <br><span role="alert"><?= e($errores['archivo']) ?></span>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <p><strong>Versión:</strong> <?= e((string) $version['version']) ?></p>
            <p><strong>Archivo actual:</strong> <?= e((string) ($version['nombre_archivo_original'] ?? '')) ?> (no editable)</p>
        <?php endif; ?>

        <p>
            <label>Fecha de publicación<br>
                <input type="date" name="fecha_publicacion" value="<?= e((string) ($version['fecha_publicacion'] ?? '')) ?>">
            </label>
            <?php if (isset($errores['fecha_publicacion'])): ?>
                <br><span role="alert"><?= e($errores['fecha_publicacion']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Notas<br>
                <textarea name="notas"><?= e((string) ($version['notas'] ?? '')) ?></textarea>
            </label>
        </p>

        <p>
            <label>
                <input type="checkbox" name="activa" value="1"
                       <?= (!isset($version['activa']) || (int) $version['activa'] === 1) ? 'checked' : '' ?>>
                Activa
            </label>
        </p>

        <button type="submit">Guardar</button>
    </form>
</body>
</html>
