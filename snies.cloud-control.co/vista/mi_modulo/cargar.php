<?php
/** @var array<string,mixed> $modulo */
/** @var array<string,mixed>|null $plantillaFiltro */
/** @var array<int,array<string,mixed>> $versiones */
/** @var array<int,array<string,mixed>> $periodos */
/** @var array<int,array<string,mixed>> $dependencias */
/** @var int $dependenciaUsuario */
/** @var array<string,mixed> $valores */
/** @var array<string,string> $errores */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cargar archivo — <?= e($modulo['nombre']) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('mis-modulos/' . (int) $modulo['id'])) ?>">&larr; <?= e($modulo['nombre']) ?></a>
    <h1 class="page-title">
        Cargar archivo diligenciado: <?= e($modulo['nombre']) ?>
        <?php if ($plantillaFiltro !== null): ?>
            — <?= e((string) $plantillaFiltro['nombre']) ?>
        <?php endif; ?>
    </h1>
    <?php if ($plantillaFiltro !== null): ?>
        <p class="page-subtitle">
            Plantilla preseleccionada desde la tarjeta.
            <a href="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargar')) ?>">Ver todas las plantillas del módulo</a>.
        </p>
    <?php endif; ?>

    <?php if ($versiones === []): ?>
        <p class="alert alert-error">
            <?= $plantillaFiltro !== null
                ? 'Esta plantilla todavía no tiene una versión activa disponible para cargar.'
                : 'Este módulo todavía no tiene ninguna plantilla con una versión activa disponible para cargar.' ?>
            Contacte a un administrador.
        </p>
    <?php else: ?>
        <form method="post" action="<?= e(url('mis-modulos/' . (int) $modulo['id'] . '/cargar')) ?>" enctype="multipart/form-data" class="form-card">
            <?= csrf_field() ?>
            <?php if ($plantillaFiltro !== null): ?>
                <input type="hidden" name="plantilla_id" value="<?= (int) $plantillaFiltro['id'] ?>">
            <?php endif; ?>

            <div class="form-group">
                <label for="plantilla_version_id">Plantilla y versión</label>
                <select class="form-control" id="plantilla_version_id" name="plantilla_version_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($versiones as $version): ?>
                        <option value="<?= (int) $version['id'] ?>"
                            <?= ((int) ($valores['plantilla_version_id'] ?? 0) === (int) $version['id']) ? 'selected' : '' ?>>
                            <?= e($version['plantilla_nombre']) ?> — v<?= e($version['version']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['plantilla_version_id'])): ?>
                    <span class="field-error"><?= e($errores['plantilla_version_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="periodo_id">Período</label>
                <select class="form-control" id="periodo_id" name="periodo_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($periodos as $periodo): ?>
                        <option value="<?= (int) $periodo['id'] ?>"
                            <?= ((int) ($valores['periodo_id'] ?? 0) === (int) $periodo['id']) ? 'selected' : '' ?>>
                            <?= e($periodo['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['periodo_id'])): ?>
                    <span class="field-error"><?= e($errores['periodo_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="dependencia_id">Dependencia</label>
                <select class="form-control" id="dependencia_id" name="dependencia_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($dependencias as $dependencia): ?>
                        <?php
                        $seleccionada = (int) ($valores['dependencia_id'] ?? $dependenciaUsuario) === (int) $dependencia['id'];
                        ?>
                        <option value="<?= (int) $dependencia['id'] ?>" <?= $seleccionada ? 'selected' : '' ?>>
                            <?= e($dependencia['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errores['dependencia_id'])): ?>
                    <span class="field-error"><?= e($errores['dependencia_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="archivo">Archivo (.xlsx o .xls)</label>
                <input type="file" id="archivo" name="archivo" accept=".xlsx,.xls" required>
                <?php if (isset($errores['archivo'])): ?>
                    <span class="field-error"><?= e($errores['archivo']) ?></span>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary">Subir carga</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
