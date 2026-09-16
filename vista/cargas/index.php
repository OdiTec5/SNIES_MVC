<?php
/** @var array<int,array<string,mixed>> $cargas */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Mis cargas — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('dashboard')) ?>">&larr; Panel</a></p>
    <h1>Mis cargas</h1>

    <p><a href="<?= e(url('cargas/crear')) ?>">+ Nueva carga</a></p>

    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
        <tr>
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
                <td><?= e((string) $carga['nombre_archivo_original']) ?></td>
                <td><?= e((string) $carga['plantilla_nombre']) ?></td>
                <td><?= e((string) $carga['version']) ?></td>
                <td><?= e((string) $carga['periodo_nombre']) ?></td>
                <td>
                    <span style="<?= $carga['estado_color'] !== null ? 'color:' . e((string) $carga['estado_color']) : '' ?>">
                        <?= e((string) $carga['estado_nombre']) ?>
                    </span>
                </td>
                <td><?= e((string) $carga['created_at']) ?></td>
                <td>
                    <a href="<?= e(url('cargas/' . (int) $carga['id'] . '/descargar')) ?>">Descargar</a>
                    <a href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones')) ?>">Historial</a>

                    <form method="post" action="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidar')) ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <button type="submit">Prevalidar</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($cargas === []): ?>
            <tr><td colspan="7">Todavía no ha realizado ninguna carga.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</body>
</html>
