<?php
/**
 * @var array<int,array{tipo:string,etiqueta:string,registro:array<string,mixed>|null,renombrable:bool}> $documentos
 * @var array<string,string> $errores
 * @var string|null $tipoConError
 */

$manualesRutasDescarga = [
    \Servicio\DocumentoAyudaService::TIPO_VALIDACION => 'manuales/validacion/descargar',
    \Servicio\DocumentoAyudaService::TIPO_CONCEPTOS => 'manuales/conceptos/descargar',
    // Ajuste 5 (sprint correctivo "Ajustes funcionales..."): esta misma
    // pantalla administrativa, al iterar tiposValidos() de forma
    // genérica, ya muestra las 3 Resoluciones sin ningún otro cambio.
    \Servicio\DocumentoAyudaService::TIPO_RESOLUCION_1 => 'normatividad/resolucion-1/descargar',
    \Servicio\DocumentoAyudaService::TIPO_RESOLUCION_2 => 'normatividad/resolucion-2/descargar',
    \Servicio\DocumentoAyudaService::TIPO_RESOLUCION_3 => 'normatividad/resolucion-3/descargar',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manuales SNIES — Administración</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/configuracion')) ?>">&larr; Configuración</a>
    <h1 class="page-title">Manuales SNIES y Normatividad</h1>
    <p class="page-subtitle">
        Administre por separado el manual de validación, el manual de conceptos del SNIES y las 3
        Resoluciones de normatividad. Cada documento se gestiona de forma independiente: cargar uno
        nunca sustituye a los demás. El manual del prevalidador (guía de esta aplicación) se descarga
        desde el Panel principal y no se administra aquí.
    </p>

    <div class="card-grid">
        <?php foreach ($documentos as $documento): ?>
            <?php
            $registro = $documento['registro'];
            $disponible = $registro !== null && $registro['archivo_path'] !== null
                && is_file(base_path((string) $registro['archivo_path']));
            ?>
            <article class="card">
                <h3 class="card__title"><?= e($documento['etiqueta']) ?></h3>

                <p class="card__meta">
                    <?php if ($disponible): ?>
                        <span class="badge badge-success">Disponible</span>
                    <?php else: ?>
                        <span class="badge badge-muted">No disponible</span>
                    <?php endif; ?>
                </p>

                <?php if ($disponible): ?>
                    <p class="card__meta">
                        Archivo actual: <?= e((string) $registro['nombre_archivo_original']) ?><br>
                        Tamaño: <?= number_format((float) $registro['tamano_bytes'] / 1024, 1) ?> KB<br>
                        Última actualización: <?= e((string) $registro['fecha_publicacion']) ?>
                    </p>
                    <div class="card__actions">
                        <a class="btn btn-secondary btn-sm" data-descarga href="<?= e(url($manualesRutasDescarga[$documento['tipo']])) ?>">Descargar</a>
                    </div>
                <?php else: ?>
                    <p class="card__meta">Todavía no se ha cargado ningún documento.</p>
                <?php endif; ?>

                <?php if (isset($errores[$documento['tipo']])): ?>
                    <p class="alert alert-error"><?= e($errores[$documento['tipo']]) ?></p>
                <?php endif; ?>

                <?php if ($documento['renombrable']): ?>
                    <form method="post" action="<?= e(url('admin/manuales/' . $documento['tipo'] . '/renombrar')) ?>" class="form-card">
                        <?= csrf_field() ?>
                        <div class="form-group">
                            <label for="titulo-<?= e($documento['tipo']) ?>">Nombre visible</label>
                            <input class="form-control" type="text" id="titulo-<?= e($documento['tipo']) ?>" name="titulo"
                                   maxlength="200" value="<?= e($documento['etiqueta']) ?>" required>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Renombrar</button>
                    </form>
                <?php endif; ?>

                <form method="post" action="<?= e(url('admin/manuales/' . $documento['tipo'] . '/subir')) ?>"
                      enctype="multipart/form-data" class="form-card">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="archivo-<?= e($documento['tipo']) ?>">
                            <?= $disponible ? 'Reemplazar documento (.pdf, .docx, .odt)' : 'Cargar documento (.pdf, .docx, .odt)' ?>
                        </label>
                        <input type="file" id="archivo-<?= e($documento['tipo']) ?>" name="archivo" accept=".pdf,.docx,.odt" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <?= $disponible ? 'Reemplazar' : 'Cargar' ?>
                    </button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
