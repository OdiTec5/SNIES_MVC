<?php
/** @var string $q */
/** @var array<int,array<string,mixed>> $participantes */
/** @var int $totalCoincidencias */
/** @var int $limite */
/** @var bool $puedeExportarMaestro */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Participantes — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Participantes</h1>
    <p class="page-subtitle">
        Maestro nacional de participantes — consulta, creación y actualización manual de registros
        individuales. Para incorporar participantes en volumen, use la carga de la plantilla oficial
        del módulo "Participante".
    </p>

    <p>
        <a class="btn btn-primary" href="<?= e(url('participantes/crear')) ?>">+ Nuevo participante</a>
        <?php if (!empty($puedeExportarMaestro)): ?>
            <a class="btn btn-secondary" data-descarga="nativa" href="<?= e(url('participantes/maestro/descargar')) ?>">Descargar maestro de participantes</a>
        <?php endif; ?>
    </p>
    <?php if (!empty($puedeExportarMaestro)): ?>
    <p class="helper-text">
        La descarga genera una fotografía de solo lectura del maestro (participantes globales y de su
        institución) en formato CSV (compatible con Excel), con los documentos conservados como texto
        para no perder ceros iniciales.
    </p>
    <?php endif; ?>

    <form method="get" action="<?= e(url('participantes')) ?>" class="form-card" style="max-width:100%">
        <div class="form-group">
            <label for="q">Buscar por documento, id_participante, nombre o apellido</label>
            <input class="form-control" type="text" id="q" name="q" value="<?= e($q) ?>"
                   placeholder="Escriba al menos un término para buscar" autofocus>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Buscar</button>
        <?php if ($q !== ''): ?>
            <a class="btn btn-secondary btn-sm" href="<?= e(url('participantes')) ?>">Limpiar</a>
        <?php endif; ?>
    </form>

    <?php if ($q === ''): ?>
        <p class="alert">
            Escriba un término de búsqueda para
            consultarlo (no se muestra el listado completo).
        </p>
    <?php else: ?>
        <p class="page-subtitle">
            <?= $totalCoincidencias ?> coincidencia(s)
            <?php if ($totalCoincidencias > $limite): ?>
                — mostrando las primeras <?= $limite ?>. Afine la búsqueda para ver un resultado más específico.
            <?php endif; ?>
        </p>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>ID participante</th>
                    <th>Documento</th>
                    <th>Primer nombre</th>
                    <th>Segundo nombre</th>
                    <th>Primer apellido</th>
                    <th>Segundo apellido</th>
                    <th>Acciones</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($participantes as $participante): ?>
                    <tr>
                        <td><?= e((string) $participante['id_participante']) ?></td>
                        <td><?= e((string) $participante['num_documento']) ?></td>
                        <td><?= e((string) $participante['primer_nombre']) ?></td>
                        <td><?= e((string) ($participante['segundo_nombre'] ?? '')) ?></td>
                        <td><?= e((string) $participante['primer_apellido']) ?></td>
                        <td><?= e((string) ($participante['segundo_apellido'] ?? '')) ?></td>
                        <td>
                            <a class="btn btn-secondary btn-sm" href="<?= e(url('participantes/' . (int) $participante['id'] . '/editar')) ?>">Editar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($participantes === []): ?>
                    <tr><td colspan="7">Sin coincidencias para "<?= e($q) ?>".</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
