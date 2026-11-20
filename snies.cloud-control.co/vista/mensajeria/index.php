<?php
/** @var 'recibidos'|'enviados' $pestana */
/** @var array<int,array<string,mixed>> $mensajes */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mensajería — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Mensajería</h1>

    <p><a class="btn btn-primary" href="<?= e(url('mensajeria/crear')) ?>">+ Nuevo mensaje</a></p>

    <div class="tabs">
        <a class="tabs__item <?= $pestana === 'recibidos' ? 'is-active' : '' ?>" href="<?= e(url('mensajeria')) ?>">Recibidos</a>
        <a class="tabs__item <?= $pestana === 'enviados' ? 'is-active' : '' ?>" href="<?= e(url('mensajeria/enviados')) ?>">Enviados</a>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <?php if ($pestana === 'recibidos'): ?>
                    <th>De</th>
                <?php else: ?>
                    <th>Para</th>
                <?php endif; ?>
                <th>Asunto</th>
                <th>Fecha</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($mensajes as $mensaje): ?>
                <?php $noLeido = $pestana === 'recibidos' && (int) $mensaje['leido'] === 0; ?>
                <tr class="<?= $noLeido ? 'mensaje-fila--no-leido' : '' ?>">
                    <td>
                        <?php if ($pestana === 'recibidos'): ?>
                            <?= e((string) ($mensaje['remitente_nombre'] ?? 'Sistema')) ?>
                        <?php else: ?>
                            <?= e((string) $mensaje['destinatario_nombre']) ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="<?= e(url('mensajeria/' . (int) $mensaje['id'])) ?>">
                            <?= $noLeido ? '<strong>' . e((string) $mensaje['asunto']) . '</strong>' : e((string) $mensaje['asunto']) ?>
                        </a>
                    </td>
                    <td><?= e((string) $mensaje['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($mensajes === []): ?>
                <tr>
                    <td colspan="3">
                        <?= $pestana === 'recibidos' ? 'No tiene mensajes recibidos.' : 'No ha enviado ningún mensaje.' ?>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
