<?php
/** @var array<string,mixed>|null $modulo */
/** @var array<string,string> $errores */
$esEdicion = $modulo !== null && isset($modulo['id']);
$accion = $esEdicion ? url('modulos/' . (int) $modulo['id']) : url('modulos');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?> — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('modulos')) ?>">&larr; Módulos</a></p>
    <h1><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?></h1>

    <form method="post" action="<?= e($accion) ?>">
        <?= csrf_field() ?>

        <p>
            <label>Nombre<br>
                <input type="text" name="nombre" maxlength="100" required
                       value="<?= e((string) ($modulo['nombre'] ?? '')) ?>">
            </label>
            <?php if (isset($errores['nombre'])): ?>
                <br><span role="alert"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Slug<br>
                <input type="text" name="slug" maxlength="100" required
                       value="<?= e((string) ($modulo['slug'] ?? '')) ?>">
            </label>
            <?php if (isset($errores['slug'])): ?>
                <br><span role="alert"><?= e($errores['slug']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Descripción<br>
                <textarea name="descripcion"><?= e((string) ($modulo['descripcion'] ?? '')) ?></textarea>
            </label>
        </p>

        <p>
            <label>Icono<br>
                <input type="text" name="icono" maxlength="50" value="<?= e((string) ($modulo['icono'] ?? '')) ?>">
            </label>
        </p>

        <p>
            <label>Orden<br>
                <input type="number" name="orden" value="<?= (int) ($modulo['orden'] ?? 0) ?>">
            </label>
        </p>

        <p>
            <label>
                <input type="checkbox" name="activo" value="1"
                       <?= (!isset($modulo['activo']) || (int) $modulo['activo'] === 1) ? 'checked' : '' ?>>
                Activo
            </label>
        </p>

        <button type="submit">Guardar</button>
    </form>
</body>
</html>
