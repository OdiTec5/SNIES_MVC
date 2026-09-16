<?php
/** @var array<string,mixed> $carga */
/** @var array<int,array<string,mixed>> $historial */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Historial de prevalidaciones — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a></p>
    <h1>Historial de prevalidaciones: <?= e((string) $carga['nombre_archivo_original']) ?></h1>

    <table border="1" cellpadding="6" cellspacing="0">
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
                <td><?= e((string) $ejecucion['estado']) ?></td>
                <td><?= (int) $ejecucion['total_errores'] ?></td>
                <td><?= (int) $ejecucion['total_advertencias'] ?></td>
                <td><?= $ejecucion['duracion_ms'] !== null ? (int) $ejecucion['duracion_ms'] . ' ms' : '-' ?></td>
                <td>
                    <a href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones/' . (int) $ejecucion['id'])) ?>">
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
</body>
</html>
