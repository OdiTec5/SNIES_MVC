<?php
/** @var array<string,mixed> $modulo */
/** @var array<int,array<string,mixed>> $plantillas */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Plantillas — <?= e($modulo['nombre']) ?></title>
</head>
<body>
    <p><a href="<?= e(url('modulos')) ?>">&larr; Módulos</a></p>
    <h1>Plantillas del módulo: <?= e($modulo['nombre']) ?></h1>

    <p><a href="<?= e(url('plantillas/crear?modulo_id=' . (int) $modulo['id'])) ?>">+ Nueva plantilla</a></p>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
        <tr>
            <th>Nombre</th>
            <th>Descripción</th>
            <th>Estado</th>
            <th>Versiones</th>
            <th>Acciones</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($plantillas as $plantilla): ?>
            <tr>
                <td><?= e($plantilla['nombre']) ?></td>
                <td><?= e((string) ($plantilla['descripcion'] ?? '')) ?></td>
                <td><?= ((int) $plantilla['activa']) === 1 ? 'Activa' : 'Inactiva' ?></td>
                <td>
                    <a href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones')) ?>">
                        <?= (int) $plantilla['total_versiones'] ?>
                    </a>
                </td>
                <td>
                    <a href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/editar')) ?>">Editar</a>

                    <form method="post" action="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/estado')) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <button type="submit">
                            <?= ((int) $plantilla['activa']) === 1 ? 'Desactivar' : 'Activar' ?>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
