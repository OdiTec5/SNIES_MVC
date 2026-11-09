<?php
/** @var array<string,mixed>|null $participante */
/** @var array<string,string> $errores */
$esEdicion = $participante !== null && isset($participante['id']);
$accion = $esEdicion ? url('participantes/' . (int) $participante['id']) : url('participantes');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar participante' : 'Nuevo participante' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('participantes')) ?>">&larr; Participantes</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar participante' : 'Nuevo participante' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="id_participante">ID participante</label>
            <input class="form-control" type="text" id="id_participante" name="id_participante" maxlength="50" required
                   value="<?= e((string) ($participante['id_participante'] ?? '')) ?>">
            <?php if (isset($errores['id_participante'])): ?>
                <span class="field-error"><?= e($errores['id_participante']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="num_documento">Número de documento</label>
            <input class="form-control" type="text" id="num_documento" name="num_documento" maxlength="30" required
                   value="<?= e((string) ($participante['num_documento'] ?? '')) ?>">
            <?php if (isset($errores['num_documento'])): ?>
                <span class="field-error"><?= e($errores['num_documento']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="primer_nombre">Primer nombre</label>
            <input class="form-control" type="text" id="primer_nombre" name="primer_nombre" maxlength="100" required
                   value="<?= e((string) ($participante['primer_nombre'] ?? '')) ?>">
            <?php if (isset($errores['primer_nombre'])): ?>
                <span class="field-error"><?= e($errores['primer_nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="segundo_nombre">Segundo nombre (opcional)</label>
            <input class="form-control" type="text" id="segundo_nombre" name="segundo_nombre" maxlength="100"
                   value="<?= e((string) ($participante['segundo_nombre'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="primer_apellido">Primer apellido</label>
            <input class="form-control" type="text" id="primer_apellido" name="primer_apellido" maxlength="100" required
                   value="<?= e((string) ($participante['primer_apellido'] ?? '')) ?>">
            <?php if (isset($errores['primer_apellido'])): ?>
                <span class="field-error"><?= e($errores['primer_apellido']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="segundo_apellido">Segundo apellido (opcional)</label>
            <input class="form-control" type="text" id="segundo_apellido" name="segundo_apellido" maxlength="100"
                   value="<?= e((string) ($participante['segundo_apellido'] ?? '')) ?>">
            <?php if (isset($errores['segundo_nombre'])): ?>
                <span class="field-error"><?= e($errores['segundo_nombre']) ?></span>
            <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</main>
</body>
</html>
