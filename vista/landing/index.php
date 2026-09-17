<?php
/** @var string $appName */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($appName) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<main class="container container--narrow" style="padding-top:64px">
    <h1 class="page-title"><?= e($appName) ?></h1>
    <p class="page-subtitle">
        Esqueleto del proyecto en funcionamiento. La interfaz institucional definitiva de esta
        página se construirá en una fase posterior.
    </p>
    <p><a class="btn btn-primary" href="<?= e(url('login')) ?>">Iniciar sesión</a></p>
</main>
</body>
</html>
