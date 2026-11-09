<?php
/** @var array<int,array<string,mixed>> $periodos */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Periodos — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Periodos</h1>

    <p><a class="btn btn-primary" href="<?= e(url('admin/periodos/crear')) ?>">+ Nuevo período</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Año</th>
                <th>Semestre</th>
                <th>Inicio</th>
                <th>Fin</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($periodos as $periodo): ?>
                <tr>
                    <td><?= e($periodo['nombre']) ?></td>
                    <td><?= (int) $periodo['anio'] ?></td>
                    <td><?= (int) $periodo['semestre'] ?></td>
                    <td><?= e((string) ($periodo['fecha_inicio'] ?? '')) ?></td>
                    <td><?= e((string) ($periodo['fecha_fin'] ?? '')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $periodo['activo']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $periodo['activo']) === 1 ? 'Activo' : 'Inactivo' ?>
                        </span>
                    </td>
                    <td>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/periodos/' . (int) $periodo['id'] . '/editar')) ?>">Editar</a>
                        <form method="post" action="<?= e(url('admin/periodos/' . (int) $periodo['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $periodo['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($periodos === []): ?>
                <tr><td colspan="7">No hay periodos registrados.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
