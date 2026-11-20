<?php
/** @var array<int,array<string,mixed>> $configuraciones */
/** @var array{inicio: ?string, cierre: ?string} $horario */
/** @var array<string,string> $erroresHorario */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Configuración del sistema — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Configuración del sistema</h1>
    <p class="page-subtitle">
        Ajustes reales que la aplicación consulta, agrupados por tarjeta.
    </p>

    <div class="config-landing">
        <div class="config-card">
            <h2 class="config-card__title">Reloj</h2>
            <p class="config-card__desc">
                Horario en el que los usuarios pueden ingresar información (crear cargas).
                Fuera de este horario, solo el administrador (<span class="star-admin">&#9733;</span>)
                puede hacerlo de forma extemporánea.
            </p>

            <?php if (($horario['inicio'] ?? null) === null): ?>
                <p class="helper-text">Todavía no hay horario configurado: por ahora no hay restricción.</p>
            <?php endif; ?>

            <form method="post" action="<?= e(url('admin/configuracion/horario')) ?>" class="config-card__form">
                <?= csrf_field() ?>

                <div class="form-group">
                    <label for="horario_inicio">Hora de inicio</label>
                    <input class="form-control" type="time" id="horario_inicio" name="horario_inicio"
                           value="<?= e((string) ($horario['inicio'] ?? '')) ?>" required>
                    <?php if (isset($erroresHorario['horario_inicio'])): ?>
                        <span class="field-error"><?= e($erroresHorario['horario_inicio']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label for="horario_cierre">Hora de cierre</label>
                    <input class="form-control" type="time" id="horario_cierre" name="horario_cierre"
                           value="<?= e((string) ($horario['cierre'] ?? '')) ?>" required>
                    <?php if (isset($erroresHorario['horario_cierre'])): ?>
                        <span class="field-error"><?= e($erroresHorario['horario_cierre']) ?></span>
                    <?php endif; ?>
                </div>

                <button type="submit" class="btn btn-primary">Guardar horario</button>
            </form>
        </div>
    </div>

    <h2 class="section-title">Otros parámetros</h2>
    <p class="page-subtitle">
        Valores de configuración en clave/valor. Solo se muestran aquí ajustes que la
        aplicación realmente consulta; no se inventan parámetros sin efecto.
    </p>

    <p><a class="btn btn-primary" href="<?= e(url('admin/configuracion/crear')) ?>">+ Nuevo parámetro</a></p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Clave</th>
                <th>Valor</th>
                <th>Tipo</th>
                <th>Descripción</th>
                <th>Editable</th>
                <th>Actualizado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($configuraciones as $configuracion): ?>
                <tr>
                    <td><?= e($configuracion['clave']) ?></td>
                    <td><?= e((string) ($configuracion['valor'] ?? '')) ?></td>
                    <td><?= e($configuracion['tipo']) ?></td>
                    <td><?= e((string) ($configuracion['descripcion'] ?? '')) ?></td>
                    <td>
                        <span class="badge <?= ((int) $configuracion['editable']) === 1 ? 'badge-success' : 'badge-muted' ?>">
                            <?= ((int) $configuracion['editable']) === 1 ? 'Sí' : 'No' ?>
                        </span>
                    </td>
                    <td><?= e((string) ($configuracion['updated_at'] ?? '')) ?></td>
                    <td>
                        <?php if ((int) $configuracion['editable'] === 1): ?>
                            <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/configuracion/' . (int) $configuracion['id'] . '/editar')) ?>">Editar</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($configuraciones === []): ?>
                <tr><td colspan="7">Todavía no hay configuraciones registradas.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
