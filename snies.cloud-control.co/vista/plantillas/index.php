<?php
/** @var array<string,mixed> $modulo */
/** @var array<int,array<string,mixed>> $plantillas */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Plantillas — <?= e($modulo['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos')) ?>">&larr; Módulos</a>
    <h1 class="page-title">Plantillas del módulo: <?= e($modulo['nombre']) ?></h1>

    <p><a class="btn btn-primary" href="<?= e(url('plantillas/crear?modulo_id=' . (int) $modulo['id'])) ?>">+ Nueva plantilla</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Descripción</th>
                <th>Estado</th>
                <th>Versiones</th>
                <th>Versión vigente</th>
                <th>Preparada para prevalidar</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($plantillas as $plantilla): ?>
                <tr>
                    <td><?= e($plantilla['nombre']) ?></td>
                    <td><?= e((string) ($plantilla['descripcion'] ?? '')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $plantilla['activa']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $plantilla['activa']) === 1 ? 'Activa' : 'Inactiva' ?>
                        </span>
                    </td>
                    <td>
                        <a href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">
                            <?= (int) $plantilla['total_versiones'] ?>
                        </a>
                    </td>
                    <td>
                        <?php if ($plantilla['version_activa'] !== null): ?>
                            <?= e((string) $plantilla['version_activa']) ?><br>
                            <small><?= e((string) $plantilla['archivo_activo_nombre']) ?></small>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!$plantilla['tiene_archivo_activo']): ?>
                            <span class="badge badge-danger" title="No tiene ninguna versión activa con archivo cargado">Sin archivo</span>
                        <?php elseif (!$plantilla['tiene_validacion_transversal_activa']): ?>
                            <span class="badge badge-info" title="Ejecuta las validaciones generales (estructura, completitud, formato y consistencia). La comparación contra el maestro de Participantes no está activa para esta plantilla (no configurada, no aplicable, o excluida).">Validación general</span>
                        <?php else: ?>
                            <span class="badge badge-success" title="Ejecuta las validaciones generales y, además, la validación transversal contra el maestro de Participantes (existencia de NUM_DOCUMENTO y, si la hoja los trae, PRIMER_NOMBRE y PRIMER_APELLIDO; el detalle por hoja aparece en el resultado).">Validación general + Participantes</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a class="btn btn-primary btn-sm" href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">Gestionar versiones</a>
                        <a class="btn btn-secondary btn-sm" href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/editar')) ?>">Editar</a>

                        <form method="post" action="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/estado')) ?>" class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?= ((int) $plantilla['activa']) === 1 ? 'Desactivar' : 'Activar' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($plantillas === []): ?>
                <tr><td colspan="7">Este módulo todavía no tiene plantillas registradas.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
