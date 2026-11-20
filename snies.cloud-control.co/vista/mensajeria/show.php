<?php
/** @var array<string,mixed> $mensaje */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e((string) $mensaje['asunto']) ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mensajeria')) ?>">&larr; Mensajería</a>
    <h1 class="page-title"><?= e((string) $mensaje['asunto']) ?></h1>

    <div class="form-card">
        <p class="card__meta">
            <strong>De:</strong> <?= e((string) ($mensaje['remitente_nombre'] ?? 'Sistema')) ?>
        </p>
        <p class="card__meta">
            <strong>Para:</strong> <?= e((string) $mensaje['destinatario_nombre']) ?>
        </p>
        <p class="card__meta">
            <strong>Fecha:</strong> <?= e((string) $mensaje['created_at']) ?>
        </p>
        <hr>
        <p class="mensaje-cuerpo"><?= nl2br(e((string) $mensaje['cuerpo'])) ?></p>
    </div>
</main>
</body>
</html>
