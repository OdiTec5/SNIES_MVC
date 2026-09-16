<?php
/** @var array<string,mixed>|null $plantilla */
/** @var array<int,array<string,mixed>> $modulos */
/** @var array<string,string> $errores */
$esEdicion = $plantilla !== null && isset($plantilla['id']);
$accion = $esEdicion ? url('plantillas/' . (int) $plantilla['id']) : url('plantillas');
$moduloSeleccionado = (int) ($plantilla['modulo_id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title><?= $esEdicion ? 'Editar plantilla' : 'Nueva plantilla' ?> — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <h1><?= $esEdicion ? 'Editar plantilla' : 'Nueva plantilla' ?></h1>

    <form method="post" action="<?= e($accion) ?>">
        <?= csrf_field() ?>

        <p>
            <label>Módulo<br>
                <select name="modulo_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($modulos as $modulo): ?>
                        <option value="<?= (int) $modulo['id'] ?>"
                            <?= ((int) $modulo['id'] === $moduloSeleccionado) ? 'selected' : '' ?>>
                            <?= e($modulo['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (isset($errores['modulo_id'])): ?>
                <br><span role="alert"><?= e($errores['modulo_id']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Nombre<br>
                <input type="text" name="nombre" maxlength="150" required
                       value="<?= e((string) ($plantilla['nombre'] ?? '')) ?>">
            </label>
            <?php if (isset($errores['nombre'])): ?>
                <br><span role="alert"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Slug<br>
                <input type="text" name="slug" maxlength="150" value="<?= e((string) ($plantilla['slug'] ?? '')) ?>">
            </label>
        </p>

        <p>
            <label>Descripción<br>
                <textarea name="descripcion"><?= e((string) ($plantilla['descripcion'] ?? '')) ?></textarea>
            </label>
        </p>

        <p>
            <label>
                <input type="checkbox" name="activa" value="1"
                       <?= (!isset($plantilla['activa']) || (int) $plantilla['activa'] === 1) ? 'checked' : '' ?>>
                Activa
            </label>
        </p>

        <button type="submit">Guardar</button>
    </form>
</body>
</html>
