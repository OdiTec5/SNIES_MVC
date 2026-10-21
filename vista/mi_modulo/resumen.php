<?php
/** @var array<string,mixed> $modulo */
/** @var int $totalPlantillas */
/** @var int $totalCargas */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($modulo['nombre']) ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mis-modulos')) ?>">&larr; Mis módulos</a>
    <h1 class="page-title"><?= e($modulo['nombre']) ?></h1>
    <p class="page-subtitle"><?= e((string) ($modulo['descripcion'] ?? '')) ?></p>

    <div class="table-wrap">
        <table class="table">
            <tr><th>Plantillas activas</th><td><?= $totalPlantillas ?></td></tr>
            <tr><th>Cargas registradas</th><td><?= $totalCargas ?></td></tr>
        </table>
    </div>

    <p style="margin-top:16px">
        <a class="btn btn-secondary" href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/plantillas')) ?>">Plantillas oficiales</a>
        <a class="btn btn-primary" href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargar')) ?>">Cargar archivo diligenciado</a>
        <a class="btn btn-secondary" href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargas')) ?>">Historial de cargas</a>
    </p>
</main>
</body>
</html>
