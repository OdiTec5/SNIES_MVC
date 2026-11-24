<?php
/** @var array<string,mixed>|null $plantilla */
/** @var array<int,array<string,mixed>> $modulos */
/** @var array<string,string> $errores */
$esEdicion = $plantilla !== null && isset($plantilla['id']);
$accion = $esEdicion ? url('plantillas/' . (int) $plantilla['id']) : url('plantillas');
$moduloSeleccionado = (int) ($plantilla['modulo_id'] ?? 0);

// Regreso a la sección padre real: las plantillas del módulo cuando se
// conoce (edición o "?modulo_id=" desde el catálogo/módulo), si no, a
// Módulos. El nombre sale de $modulos, que la vista ya recibe.
$regresoUrl = url('modulos');
$regresoTexto = 'Módulos';
foreach ($modulos as $moduloRegreso) {
    if ((int) $moduloRegreso['id'] === $moduloSeleccionado) {
        $regresoUrl = url('modulos/' . $moduloSeleccionado . '/plantillas');
        $regresoTexto = 'Plantillas de ' . $moduloRegreso['nombre'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar plantilla' : 'Nueva plantilla' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e($regresoUrl) ?>">&larr; <?= e($regresoTexto) ?></a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar plantilla' : 'Nueva plantilla' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="modulo_id">Módulo</label>
            <select class="form-control" id="modulo_id" name="modulo_id" required>
                <option value="">-- Seleccione --</option>
                <?php foreach ($modulos as $modulo): ?>
                    <option value="<?= (int) $modulo['id'] ?>"
                        <?= ((int) $modulo['id'] === $moduloSeleccionado) ? 'selected' : '' ?>>
                        <?= e($modulo['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errores['modulo_id'])): ?>
                <span class="field-error"><?= e($errores['modulo_id']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="150" required
                   value="<?= e((string) ($plantilla['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="slug">Slug</label>
            <input class="form-control" type="text" id="slug" name="slug" maxlength="150"
                   value="<?= e((string) ($plantilla['slug'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($plantilla['descripcion'] ?? '')) ?></textarea>
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activa" name="activa" value="1"
                   <?= (!isset($plantilla['activa']) || (int) $plantilla['activa'] === 1) ? 'checked' : '' ?>>
            <label for="activa">Activa</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
