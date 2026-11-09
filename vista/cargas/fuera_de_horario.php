<?php
/** @var array{inicio: ?string, cierre: ?string} $horario */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Fuera de horario — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('cargas')) ?>">&larr; Cargas</a>
    <h1 class="page-title">No es posible ingresar información en este momento</h1>
    <p class="alert alert-error">
        <?php if (($horario['inicio'] ?? null) !== null && ($horario['cierre'] ?? null) !== null): ?>
            El horario habilitado para ingresar información es de
            <strong><?= e((string) $horario['inicio']) ?></strong> a
            <strong><?= e((string) $horario['cierre']) ?></strong>.
            Intente nuevamente dentro de ese horario, o comuníquese con el administrador.
        <?php else: ?>
            En este momento no es posible ingresar información. Comuníquese con el administrador.
        <?php endif; ?>
    </p>
</main>
</body>
</html>
