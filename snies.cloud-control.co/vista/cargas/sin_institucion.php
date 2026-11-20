<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sin institución asociada — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a>
    <h1 class="page-title">No es posible crear una carga</h1>
    <p class="alert alert-error">
        Su usuario no tiene una institución y dependencia asociadas. Comuníquese con el
        administrador para que se lo asigne antes de poder subir un archivo.
    </p>
</main>
</body>
</html>
