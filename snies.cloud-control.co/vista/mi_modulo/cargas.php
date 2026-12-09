<?php
/** @var array<string,mixed> $modulo */
/** @var array<string,mixed>|null $plantillaFiltro */
/** @var array<int,array<string,mixed>> $cargas */
$badgePorEstado = static function (string $estado): string {
    return match ($estado) {
        'Prevalidada' => 'badge-success',
        'Con errores' => 'badge-danger',
        default => 'badge-muted',
    };
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Historial — <?= e($modulo['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mis-modulos/' . (int) $modulo['id'])) ?>">&larr; <?= e($modulo['nombre']) ?></a>
    <h1 class="page-title">
        Historial de cargas: <?= e($modulo['nombre']) ?>
        <?php if ($plantillaFiltro !== null): ?>
            — <?= e((string) $plantillaFiltro['nombre']) ?>
        <?php endif; ?>
    </h1>
    <p class="page-subtitle">
        Cargas de todos los usuarios autorizados para <?= $plantillaFiltro !== null ? 'esta plantilla' : 'este módulo' ?>, no solo las propias.
        <?php if ($plantillaFiltro !== null): ?>
            <a href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargas')) ?>">Ver historial completo del módulo</a>.
        <?php endif; ?>
    </p>

    <p>
        <a class="btn btn-primary" href="<?= e(url(
            'mis-modulos/' . (int) $modulo['id'] . '/cargar'
            . ($plantillaFiltro !== null ? '?plantilla_id=' . (int) $plantillaFiltro['id'] : '')
        )) ?>">+ Cargar archivo</a>
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Usuario</th>
                <th>Archivo</th>
                <th>Plantilla</th>
                <th>Versión</th>
                <th>Período</th>
                <th>Estado</th>
                <th>Fecha</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($cargas as $carga): ?>
                <tr>
                    <td><?= e((string) $carga['usuario_nombre']) ?></td>
                    <td><?= e((string) $carga['nombre_archivo_original']) ?></td>
                    <td><?= e((string) $carga['plantilla_nombre']) ?></td>
                    <td><?= e((string) $carga['version']) ?></td>
                    <td><?= e((string) $carga['periodo_nombre']) ?></td>
                    <td>
                        <span class="badge <?= $badgePorEstado((string) $carga['estado_nombre']) ?>">
                            <?= e((string) $carga['estado_nombre']) ?>
                        </span>
                    </td>
                    <td><?= e((string) $carga['created_at']) ?></td>
                    <td>
                        <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url('cargas/' . (int) $carga['id'] . '/descargar')) ?>">Descargar</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones')) ?>">Resultados</a>

                        <form method="post" action="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidar')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-primary btn-sm">Prevalidar</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($cargas === []): ?>
                <tr><td colspan="8">Todavía no hay cargas registradas en este módulo.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
