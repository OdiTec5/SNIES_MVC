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
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos')) ?>">&larr; Módulos</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="100" required
                   value="<?= e((string) ($modulo['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="slug">Slug</label>
            <input class="form-control" type="text" id="slug" name="slug" maxlength="100" required
                   value="<?= e((string) ($modulo['slug'] ?? '')) ?>">
            <?php if (isset($errores['slug'])): ?>
                <span class="field-error"><?= e($errores['slug']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($modulo['descripcion'] ?? '')) ?></textarea>
        </div>

        <div class="form-group">
            <label for="icono">Icono</label>
            <input class="form-control" type="text" id="icono" name="icono" maxlength="50"
                   value="<?= e((string) ($modulo['icono'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="orden">Orden</label>
            <input class="form-control" type="number" id="orden" name="orden" value="<?= (int) ($modulo['orden'] ?? 0) ?>">
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (!isset($modulo['activo']) || (int) $modulo['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activo</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
