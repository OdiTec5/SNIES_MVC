<?php
/** @var array<string,mixed> $plantilla */
/** @var array<int,array<string,mixed>> $versiones */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Versiones — <?= e($plantilla['nombre']) ?></title>
</head>
<body>
    <p><a href="<?= e(url('modulos/' . (int) $plantilla['modulo_id'] . '/plantillas')) ?>">&larr; Plantillas</a></p>
    <h1>Versiones de: <?= e($plantilla['nombre']) ?></h1>

    <p><a href="<?= e(url('plantillas/' . (int) $plantilla['id'] . '/versiones/crear')) ?>">+ Nueva versión</a></p>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
        <tr>
            <th>Versión</th>
            <th>Archivo</th>
            <th>Tamaño</th>
            <th>Publicación</th>
            <th>Estado</th>
            <th>Acciones</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($versiones as $version): ?>
            <tr>
                <td><?= e($version['version']) ?></td>
                <td><?= e((string) ($version['nombre_archivo_original'] ?? '')) ?></td>
                <td>
                    <?= $version['tamano_bytes'] !== null
                        ? number_format((float) $version['tamano_bytes'] / 1024, 1) . ' KB'
                        : '-' ?>
                </td>
                <td><?= e((string) ($version['fecha_publicacion'] ?? '')) ?></td>
                <td><?= ((int) $version['activa']) === 1 ? 'Activa' : 'Inactiva' ?></td>
                <td>
                    <a href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/descargar')) ?>">Descargar</a>
                    <a href="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/editar')) ?>">Editar</a>

                    <form method="post" action="<?= e(url('plantillas/versiones/' . (int) $version['id'] . '/estado')) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <button type="submit">
                            <?= ((int) $version['activa']) === 1 ? 'Desactivar' : 'Activar' ?>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
