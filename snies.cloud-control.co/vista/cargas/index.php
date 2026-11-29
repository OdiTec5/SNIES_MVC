<?php
/** @var array<int,array<string,mixed>> $cargas */
/** @var 'propias'|'todas' $modo */
/** @var bool $esAdmin */
$esTodas = $modo === 'todas';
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
    <title><?= $esTodas ? 'Todas las cargas' : 'Mis cargas' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title"><?= $esTodas ? 'Todas las cargas' : 'Mis cargas' ?></h1>
    <?php if ($esTodas): ?>
        <p class="page-subtitle">
            Cargas de todos los usuarios (<span class="star-admin">&#9733;</span> vista de administrador).
            Cada usuario, al entrar a "Cargas", solo ve las suyas.
        </p>
    <?php endif; ?>

    <p>
        <?php if ($esTodas): ?>
            <a class="btn btn-secondary" href="<?= e(url('cargas')) ?>">&larr; Ver solo mis cargas</a>
        <?php else: ?>
            <a class="btn btn-primary" href="<?= e(url('cargas/crear')) ?>">+ Nueva carga</a>
            <?php if ($esAdmin): ?>
                <a class="btn btn-secondary" href="<?= e(url('cargas/todas')) ?>">Ver todas las cargas (todos los usuarios)</a>
            <?php endif; ?>
        <?php endif; ?>
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <?php if ($esTodas): ?>
                    <th>Usuario</th>
                    <th>Institución</th>
                <?php endif; ?>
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
                    <?php if ($esTodas): ?>
                        <td><?= e((string) $carga['usuario_nombre']) ?></td>
                        <td><?= e((string) $carga['institucion_nombre']) ?></td>
                    <?php endif; ?>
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
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones')) ?>">Historial</a>

                        <form method="post" action="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidar')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-primary btn-sm">Prevalidar</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($cargas === []): ?>
                <tr><td colspan="<?= $esTodas ? 9 : 7 ?>"><?= $esTodas ? 'Todavía no hay cargas registradas.' : 'Todavía no ha realizado ninguna carga.' ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
