<?php
/** @var array<string,mixed>|null $institucion */
/** @var array<string,string> $errores */
$esEdicion = $institucion !== null && isset($institucion['id']);
$accion = $esEdicion ? url('admin/instituciones/' . (int) $institucion['id']) : url('admin/instituciones');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar institución' : 'Nueva institución' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/instituciones')) ?>">&larr; Instituciones</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar institución' : 'Nueva institución' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="codigo_snies">Código SNIES</label>
            <input class="form-control" type="text" id="codigo_snies" name="codigo_snies" maxlength="20" required
                   value="<?= e((string) ($institucion['codigo_snies'] ?? '')) ?>">
            <?php if (isset($errores['codigo_snies'])): ?>
                <span class="field-error"><?= e($errores['codigo_snies']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="200" required
                   value="<?= e((string) ($institucion['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="sigla">Sigla</label>
            <input class="form-control" type="text" id="sigla" name="sigla" maxlength="50"
                   value="<?= e((string) ($institucion['sigla'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="nit">NIT</label>
            <input class="form-control" type="text" id="nit" name="nit" maxlength="20"
                   value="<?= e((string) ($institucion['nit'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="tipo">Tipo</label>
            <input class="form-control" type="text" id="tipo" name="tipo" maxlength="50"
                   value="<?= e((string) ($institucion['tipo'] ?? '')) ?>">
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (!isset($institucion['activo']) || (int) $institucion['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activa</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
