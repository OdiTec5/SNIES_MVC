<?php
/** @var array<string,mixed>|null $configuracion */
/** @var array<string,string> $errores */
$esEdicion = $configuracion !== null && isset($configuracion['id']);
$accion = $esEdicion ? url('admin/configuracion/' . (int) $configuracion['id']) : url('admin/configuracion');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar parámetro' : 'Nuevo parámetro' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/configuracion')) ?>">&larr; Configuración del sistema</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar parámetro' : 'Nuevo parámetro' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="clave">Clave</label>
            <input class="form-control" type="text" id="clave" name="clave" maxlength="100"
                   <?= $esEdicion ? 'readonly' : 'required' ?>
                   value="<?= e((string) ($configuracion['clave'] ?? '')) ?>">
            <p class="helper-text">Minúsculas, números, punto y guion bajo (p. ej. <code>app.nombre</code>).</p>
            <?php if (isset($errores['clave'])): ?>
                <span class="field-error"><?= e($errores['clave']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="valor">Valor</label>
            <textarea class="form-control" id="valor" name="valor"><?= e((string) ($configuracion['valor'] ?? '')) ?></textarea>
        </div>

        <?php if (!$esEdicion): ?>
            <div class="form-group">
                <label for="tipo">Tipo</label>
                <select class="form-control" id="tipo" name="tipo">
                    <?php foreach (['string', 'integer', 'boolean', 'json'] as $tipoOpcion): ?>
                        <option value="<?= e($tipoOpcion) ?>" <?= ($configuracion['tipo'] ?? 'string') === $tipoOpcion ? 'selected' : '' ?>>
                            <?= e($tipoOpcion) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['tipo'])): ?>
                    <span class="field-error"><?= e($errores['tipo']) ?></span>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <p class="helper-text"><strong>Tipo:</strong> <?= e((string) $configuracion['tipo']) ?> (no editable)</p>
        <?php endif; ?>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($configuracion['descripcion'] ?? '')) ?></textarea>
        </div>

        <?php if (!$esEdicion): ?>
            <div class="form-group form-check">
                <input type="checkbox" id="editable" name="editable" value="1"
                       <?= (!isset($configuracion['editable']) || (int) $configuracion['editable'] === 1) ? 'checked' : '' ?>>
                <label for="editable">Editable desde esta pantalla</label>
            </div>
        <?php endif; ?>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
