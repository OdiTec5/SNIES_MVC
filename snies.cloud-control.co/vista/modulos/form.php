<?php
/** @var array<string,mixed>|null $modulo */
/** @var array<string,string> $errores */
/** @var int|null $institucionSeleccionada */
/** @var array<int,array<string,mixed>> $instituciones */
/** @var array<int,array<string,mixed>> $dependencias */
$esEdicion = $modulo !== null && isset($modulo['id']);
$accion = $esEdicion ? url('modulos/' . (int) $modulo['id']) : url('modulos');
$dependenciaSeleccionada = ((string) ($modulo['dependencia_id'] ?? '')) === '' ? null : (int) $modulo['dependencia_id'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('modulos')) ?>">&larr; Módulos</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar módulo' : 'Nuevo módulo' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="100" required
                   value="<?= e((string) ($modulo['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="slug">Slug</label>
            <input class="form-control" type="text" id="slug" name="slug" maxlength="100" required
                   value="<?= e((string) ($modulo['slug'] ?? '')) ?>">
            <?php if (isset($errores['slug'])): ?>
                <span class="field-error"><?= e($errores['slug']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($modulo['descripcion'] ?? '')) ?></textarea>
        </div>

        <div class="form-group">
            <label for="icono">Icono</label>
            <input class="form-control" type="text" id="icono" name="icono" maxlength="50"
                   value="<?= e((string) ($modulo['icono'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="orden">Orden</label>
            <input class="form-control" type="number" id="orden" name="orden" value="<?= (int) ($modulo['orden'] ?? 0) ?>">
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (!isset($modulo['activo']) || (int) $modulo['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activo</label>
        </div>

        <div class="form-group">
            <label for="institucion_id">Institución (para filtrar la dependencia)</label>
            <select class="form-control" id="institucion_id" name="institucion_id">
                <option value="">-- Sin dependencia asociada --</option>
                <?php foreach ($instituciones as $institucion): ?>
                    <option value="<?= (int) $institucion['id'] ?>"
                        <?= ($institucionSeleccionada === (int) $institucion['id']) ? 'selected' : '' ?>>
                        <?= e($institucion['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p class="helper-text">
                Solo se usa para filtrar la lista de dependencias de abajo — el módulo sigue
                siendo un catálogo global, no queda restringido a esta institución.
            </p>
        </div>

        <div class="form-group">
            <label for="dependencia_id">Dependencia asociada</label>
            <select class="form-control" id="dependencia_id" name="dependencia_id">
                <option value="">-- Sin dependencia --</option>
                <?php foreach ($dependencias as $dependencia): ?>
                    <option value="<?= (int) $dependencia['id'] ?>" data-institucion="<?= (int) $dependencia['institucion_id'] ?>"
                        <?= ($dependenciaSeleccionada === (int) $dependencia['id']) ? 'selected' : '' ?>>
                        <?= e($dependencia['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p class="helper-text">
                Etiqueta administrativa opcional (p. ej. la oficina que coordina este módulo).
                No otorga ni restringe acceso — eso sigue dependiendo únicamente de "Usuarios
                autorizados" del módulo.
            </p>
            <?php if (isset($errores['dependencia_id'])): ?>
                <span class="field-error"><?= e($errores['dependencia_id']) ?></span>
            <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>

    <script>
    (function () {
        var institucionSelect = document.getElementById('institucion_id');
        var dependenciaSelect = document.getElementById('dependencia_id');
        if (!institucionSelect || !dependenciaSelect) { return; }

        var opciones = Array.prototype.slice.call(dependenciaSelect.options);

        function filtrar(preservarSeleccion) {
            var institucionId = institucionSelect.value;
            var valorPrevio = dependenciaSelect.value;

            opciones.forEach(function (opcion) {
                if (opcion.value === '') {
                    opcion.hidden = false;
                    return;
                }
                opcion.hidden = institucionId === '' || opcion.getAttribute('data-institucion') !== institucionId;
            });

            if (!preservarSeleccion || institucionId === '') {
                dependenciaSelect.value = '';
                return;
            }

            var siguePresente = opciones.some(function (opcion) {
                return opcion.value === valorPrevio && !opcion.hidden;
            });
            dependenciaSelect.value = siguePresente ? valorPrevio : '';
        }

        filtrar(true);
        institucionSelect.addEventListener('change', function () { filtrar(false); });
    })();
    </script>
</main>
</body>
</html>
