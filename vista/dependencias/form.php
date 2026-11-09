<?php
/** @var array<string,mixed>|null $dependencia */
/** @var array<int,array<string,mixed>> $instituciones */
/** @var array<string,string> $errores */
$esEdicion = $dependencia !== null && isset($dependencia['id']);
$accion = $esEdicion ? url('admin/dependencias/' . (int) $dependencia['id']) : url('admin/dependencias');
$institucionSeleccionada = (int) ($dependencia['institucion_id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar dependencia' : 'Nueva dependencia' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/dependencias')) ?>">&larr; Dependencias</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar dependencia' : 'Nueva dependencia' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="institucion_id">Institución</label>
            <select class="form-control" id="institucion_id" name="institucion_id" required>
                <option value="">-- Seleccione --</option>
                <?php foreach ($instituciones as $institucion): ?>
                    <option value="<?= (int) $institucion['id'] ?>"
                        <?= ((int) $institucion['id'] === $institucionSeleccionada) ? 'selected' : '' ?>>
                        <?= e($institucion['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errores['institucion_id'])): ?>
                <span class="field-error"><?= e($errores['institucion_id']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="150" required
                   value="<?= e((string) ($dependencia['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="sigla">Sigla</label>
            <input class="form-control" type="text" id="sigla" name="sigla" maxlength="20"
                   value="<?= e((string) ($dependencia['sigla'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($dependencia['descripcion'] ?? '')) ?></textarea>
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (!isset($dependencia['activo']) || (int) $dependencia['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activa</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
