<?php
/** @var array<string,mixed> $carga */
/** @var array<string,mixed> $prevalidacion */
/** @var array<int,array<string,mixed>> $detalles */
$estado = (string) $prevalidacion['estado'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Resultado de prevalidación — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a></p>
    <p><a href="<?= e(url('cargas/' . (int) $carga['id'] . '/prevalidaciones')) ?>">Ver historial de esta carga</a></p>
    <h1>Resultado de prevalidación</h1>

    <p>
        Este resultado corresponde únicamente a las prevalidaciones internas implementadas
        (formato, completitud, estructura y consistencia entre hojas). No constituye
        aprobación ante SNIES/HECAA.
    </p>

    <h2>Resumen</h2>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th>Archivo</th><td><?= e((string) $carga['nombre_archivo_original']) ?></td></tr>
        <tr><th>Plantilla</th><td><?= e((string) $carga['plantilla_nombre']) ?></td></tr>
        <tr><th>Versión</th><td><?= e((string) $carga['version']) ?></td></tr>
        <tr><th>Período</th><td><?= e((string) $carga['periodo_nombre']) ?></td></tr>
        <tr><th>Fecha</th><td><?= e((string) $prevalidacion['created_at']) ?></td></tr>
        <tr><th>Estado</th><td><?= e($estado) ?></td></tr>
        <tr><th>Versión del motor</th><td><?= e((string) ($prevalidacion['version_motor'] ?? '')) ?></td></tr>
        <tr>
            <th>Duración</th>
            <td><?= $prevalidacion['duracion_ms'] !== null ? e((string) $prevalidacion['duracion_ms']) . ' ms' : '-' ?></td>
        </tr>
        <?php if ($estado === 'COMPLETADA'): ?>
            <tr><th>Errores</th><td><?= (int) $prevalidacion['total_errores'] ?></td></tr>
            <tr><th>Advertencias</th><td><?= (int) $prevalidacion['total_advertencias'] ?></td></tr>
        <?php endif; ?>
    </table>

    <?php if ($estado === 'ERROR_TECNICO'): ?>
        <p role="alert">
            No fue posible procesar el archivo: <?= e((string) $prevalidacion['mensaje_error']) ?>.
            Esto es un error técnico, no un resultado de prevalidación. La carga volvió al
            estado "Pendiente" para que pueda intentarlo nuevamente.
        </p>
    <?php elseif ($estado === 'EN_PROCESO'): ?>
        <p role="alert">Esta prevalidación todavía está en proceso.</p>
    <?php elseif ($detalles === []): ?>
        <p><strong>El archivo no presentó errores ni advertencias según las validaciones implementadas.</strong></p>
    <?php else: ?>
        <h2>Detalle</h2>
        <table border="1" cellpadding="6" cellspacing="0">
            <thead>
            <tr>
                <th>Tipo</th>
                <th>Código</th>
                <th>Categoría</th>
                <th>Hoja</th>
                <th>Fila</th>
                <th>Columna/Campo</th>
                <th>Mensaje</th>
                <th>Valor actual</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($detalles as $detalle): ?>
                <tr>
                    <td><?= e((string) $detalle['tipo']) ?></td>
                    <td><?= e((string) $detalle['codigo']) ?></td>
                    <td><?= e((string) $detalle['categoria']) ?></td>
                    <td><?= e((string) ($detalle['hoja'] ?? '')) ?></td>
                    <td><?= e((string) ($detalle['fila'] ?? '')) ?></td>
                    <td><?= e((string) ($detalle['campo'] ?? $detalle['columna'] ?? '')) ?></td>
                    <td><?= e((string) $detalle['mensaje']) ?></td>
                    <td><?= e((string) ($detalle['valor_actual'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</body>
</html>
