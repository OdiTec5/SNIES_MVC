<?php
/**
 * @var list<array<string,mixed>> $tablas
 * @var array<string,string> $errores
 * @var int|null $idConError
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tablas de referencia — Administración</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/configuracion')) ?>">&larr; Configuración</a>
    <h1 class="page-title">Tablas de referencia</h1>
    <p class="page-subtitle">
        Administre los archivos de referencia (Excel o CSV) disponibles para consulta y descarga desde el
        Panel principal. Cada tabla tiene su propio nombre visible, independiente del nombre del archivo.
    </p>

    <?php if (isset($errores['crear'])): ?>
        <p class="alert alert-error"><?= e($errores['crear']) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(url('admin/tablas-referencia/crear')) ?>" enctype="multipart/form-data" class="form-card">
        <?= csrf_field() ?>
        <h3 class="card__title">Cargar nueva tabla de referencia</h3>
        <div class="form-group">
            <label for="titulo-nueva">Nombre visible</label>
            <input class="form-control" type="text" id="titulo-nueva" name="titulo" maxlength="200" required
                   placeholder="Ej. Tabla de códigos de municipios">
        </div>
        <div class="form-group">
            <label for="archivo-nuevo">Archivo (.xlsx, .xls o .csv)</label>
            <input type="file" id="archivo-nuevo" name="archivo" accept=".xlsx,.xls,.csv" required>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Cargar</button>
    </form>

    <div class="card-grid">
        <?php foreach ($tablas as $tabla): ?>
            <?php $id = (int) $tabla['id']; ?>
            <article class="card">
                <h3 class="card__title"><?= e((string) $tabla['titulo']) ?></h3>
                <p class="card__meta">
                    Archivo actual: <?= e((string) $tabla['nombre_archivo_original']) ?><br>
                    Tamaño: <?= number_format((float) $tabla['tamano_bytes'] / 1024, 1) ?> KB<br>
                    Última actualización: <?= e((string) $tabla['fecha_publicacion']) ?>
                </p>

                <?php if (isset($errores[(string) $id])): ?>
                    <p class="alert alert-error"><?= e($errores[(string) $id]) ?></p>
                <?php endif; ?>

                <div class="card__actions">
                    <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url('tablas-referencia/' . $id . '/descargar')) ?>">Descargar</a>
                </div>

                <form method="post" action="<?= e(url('admin/tablas-referencia/' . $id . '/renombrar')) ?>" class="form-card">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="titulo-<?= $id ?>">Nombre visible</label>
                        <input class="form-control" type="text" id="titulo-<?= $id ?>" name="titulo" maxlength="200"
                               value="<?= e((string) $tabla['titulo']) ?>" required>
                    </div>
                    <button type="submit" class="btn btn-secondary btn-sm">Renombrar</button>
                </form>

                <form method="post" action="<?= e(url('admin/tablas-referencia/' . $id . '/reemplazar')) ?>"
                      enctype="multipart/form-data" class="form-card">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="archivo-<?= $id ?>">Reemplazar archivo (.xlsx, .xls o .csv)</label>
                        <input type="file" id="archivo-<?= $id ?>" name="archivo" accept=".xlsx,.xls,.csv" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Reemplazar</button>
                </form>

                <form method="post" action="<?= e(url('admin/tablas-referencia/' . $id . '/eliminar')) ?>"
                      onsubmit="return confirm('¿Eliminar definitivamente «<?= e(addslashes((string) $tabla['titulo'])) ?>»? Esta acción no se puede deshacer.');">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-danger btn-sm">Eliminar</button>
                </form>
            </article>
        <?php endforeach; ?>

        <?php if ($tablas === []): ?>
            <p class="helper-text">Todavía no se ha cargado ninguna tabla de referencia.</p>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
