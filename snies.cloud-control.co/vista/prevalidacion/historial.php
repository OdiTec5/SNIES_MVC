<?php
/** @var array<string,mixed> $carga */
/** @var array<int,array<string,mixed>> $historial */
$badgePorEstado = static function (string $estado): string {
    return match ($estado) {
        'COMPLETADA' => 'badge-success',
        'ERROR_TECNICO' => 'badge-danger',
        default => 'badge-muted',
    };
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Historial de prevalidaciones — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a>
    <h1 class="page-title">Historial de prevalidaciones: <?= e((string) $carga['nombre_archivo_original']) ?></h1>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Fecha</th>
                <th>Usuario</th>
                <th>Estado</th>
                <th>Errores</th>
                <th>Advertencias</th>
                <th>Duración</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($historial as $ejecucion): ?>
                <tr>
                    <td><?= e((string) $ejecucion['created_at']) ?></td>
                    <td><?= e((string) $ejecucion['usuario_nombre']) ?></td>
                    <td>
                        <span class="badge <?= $badgePorEstado((string) $ejecucion['estado']) ?>">
                            <?= e((string) $ejecucion['estado']) ?>
                        </span>
                    </td>
                    <td><?= (int) $ejecucion['total_errores'] ?></td>
                    <td>
                        <?php if ((int) $ejecucion['total_advertencias'] > 0): ?>
                            <span class="badge badge-warning"><?= (int) $ejecucion['total_advertencias'] ?></span>
                        <?php else: ?>
                            0
                        <?php endif; ?>
                    </td>
                    <td><?= $ejecucion['duracion_ms'] !== null ? (int) $ejecucion['duracion_ms'] . ' ms' : '-' ?></td>
                    <td>
                        <a class="btn btn-secondary btn-sm"
                           href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones/' . (int) $ejecucion['id'])) ?>">
                            Ver
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($historial === []): ?>
                <tr><td colspan="7">Todavía no se ha ejecutado ninguna prevalidación para esta carga.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
