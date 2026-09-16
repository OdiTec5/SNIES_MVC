<?php
/** @var array<int,array<string,mixed>> $modulos */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Módulos — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('dashboard')) ?>">&larr; Panel</a></p>
    <h1>Módulos</h1>

    <p><a href="<?= e(url('modulos/crear')) ?>">+ Nuevo módulo</a></p>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
        <tr>
            <th>Nombre</th>
            <th>Descripción</th>
            <th>Orden</th>
            <th>Estado</th>
            <th>Plantillas</th>
            <th>Acciones</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($modulos as $modulo): ?>
            <tr>
                <td><?= e($modulo['nombre']) ?></td>
                <td><?= e((string) ($modulo['descripcion'] ?? '')) ?></td>
                <td><?= (int) $modulo['orden'] ?></td>
                <td><?= ((int) $modulo['activo']) === 1 ? 'Activo' : 'Inactivo' ?></td>
                <td>
                    <a href="<?= e(url('modulos/' . (int) $modulo['id'] . '/plantillas')) ?>">
                        <?= (int) $modulo['total_plantillas'] ?>
                    </a>
                </td>
                <td>
                    <a href="<?= e(url('modulos/' . (int) $modulo['id'] . '/editar')) ?>">Editar</a>

                    <form method="post" action="<?= e(url('modulos/' . (int) $modulo['id'] . '/estado')) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <button type="submit">
                            <?= ((int) $modulo['activo']) === 1 ? 'Desactivar' : 'Activar' ?>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
