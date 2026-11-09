<?php
/** @var array<string,mixed>|null $periodo */
/** @var array<string,string> $errores */
$esEdicion = $periodo !== null && isset($periodo['id']);
$accion = $esEdicion ? url('admin/periodos/' . (int) $periodo['id']) : url('admin/periodos');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar período' : 'Nuevo período' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/periodos')) ?>">&larr; Periodos</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar período' : 'Nuevo período' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="20" required
                   placeholder="2026-1" value="<?= e((string) ($periodo['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="anio">Año</label>
            <input class="form-control" type="number" id="anio" name="anio" min="2000" max="2100" required
                   value="<?= e((string) ($periodo['anio'] ?? '')) ?>">
            <?php if (isset($errores['anio'])): ?>
                <span class="field-error"><?= e($errores['anio']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="semestre">Semestre</label>
            <select class="form-control" id="semestre" name="semestre" required>
                <option value="">-- Seleccione --</option>
                <option value="1" <?= ((int) ($periodo['semestre'] ?? 0) === 1) ? 'selected' : '' ?>>1</option>
                <option value="2" <?= ((int) ($periodo['semestre'] ?? 0) === 2) ? 'selected' : '' ?>>2</option>
            </select>
            <?php if (isset($errores['semestre'])): ?>
                <span class="field-error"><?= e($errores['semestre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="fecha_inicio">Fecha de inicio</label>
            <input class="form-control" type="date" id="fecha_inicio" name="fecha_inicio"
                   value="<?= e((string) ($periodo['fecha_inicio'] ?? '')) ?>">
            <?php if (isset($errores['fecha_inicio'])): ?>
                <span class="field-error"><?= e($errores['fecha_inicio']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="fecha_fin">Fecha de fin</label>
            <input class="form-control" type="date" id="fecha_fin" name="fecha_fin"
                   value="<?= e((string) ($periodo['fecha_fin'] ?? '')) ?>">
            <?php if (isset($errores['fecha_fin'])): ?>
                <span class="field-error"><?= e($errores['fecha_fin']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (isset($periodo['activo']) && (int) $periodo['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activo</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
