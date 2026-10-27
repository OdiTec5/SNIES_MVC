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
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mis-modulos/' . (int) $modulo['id'])) ?>">&larr; <?= e($modulo['nombre']) ?></a>
    <h1 class="page-title">Plantillas oficiales: <?= e($modulo['nombre']) ?></h1>
    <p class="page-subtitle">
        Solo consulta y descarga — sustituir una plantilla oficial o cambiar su versión requiere
        autorización administrativa (Configuración &rarr; Módulos).
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Descripción</th>
                <th>Versión activa</th>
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
                        <?php if ($plantilla['version_activa'] !== null): ?>
                            v<?= e((string) $plantilla['version_activa']) ?>
                        <?php else: ?>
                            <span class="badge badge-danger">Sin versión activa</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!$plantilla['tiene_archivo_activo']): ?>
                            <span class="badge badge-danger" title="No tiene ninguna versión activa con archivo cargado">Sin archivo</span>
                        <?php elseif (!$plantilla['tiene_definicion_curada']): ?>
                            <span class="badge badge-info" title="Tiene archivo oficial: puede ejecutar estructura, completitud y formato general derivados de su propio archivo. Catálogos, comparación contra Participantes y periodo quedan pendientes de configuración específica.">Validación general</span>
                        <?php else: ?>
                            <span class="badge badge-success" title="Tiene definición curada completa: incluye también reglas específicas (catálogos, Participantes, periodo, etc.)">Lista</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($plantilla['tiene_archivo_activo']): ?>
                            <a class="btn btn-secondary btn-sm" href="<?= e(url('plantillas/versiones/' . (int) $plantilla['version_activa_id'] . '/descargar')) ?>">Descargar</a>
                        <?php else: ?>
                            <span class="badge badge-muted">Sin archivo disponible</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($plantillas === []): ?>
                <tr><td colspan="5">Este módulo todavía no tiene plantillas activas.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
