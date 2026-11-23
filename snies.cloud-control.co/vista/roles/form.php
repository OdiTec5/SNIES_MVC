<?php
/** @var array<string,mixed>|null $rol */
/** @var list<int> $permisosRol */
/** @var array<string,list<array<string,mixed>>> $gruposPermisos */
/** @var array<string,string> $errores */
$esEdicion = $rol !== null && isset($rol['id']);
$accion = $esEdicion ? url('admin/roles/' . (int) $rol['id']) : url('admin/roles');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar rol' : 'Nuevo rol' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/roles')) ?>">&larr; Roles y permisos</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar rol' : 'Nuevo rol' ?></h1>

    <form method="post" action="<?= e($accion) ?>" class="form-card" style="max-width:720px">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="50" required
                   value="<?= e((string) ($rol['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="slug">Slug</label>
            <input class="form-control" type="text" id="slug" name="slug" maxlength="50" required
                   value="<?= e((string) ($rol['slug'] ?? '')) ?>">
            <?php if (isset($errores['slug'])): ?>
                <span class="field-error"><?= e($errores['slug']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="descripcion">Descripción</label>
            <textarea class="form-control" id="descripcion" name="descripcion"><?= e((string) ($rol['descripcion'] ?? '')) ?></textarea>
        </div>

        <div class="form-group">
            <label>Permisos</label>
            <?php if (isset($errores['permisos'])): ?>
                <span class="field-error"><?= e($errores['permisos']) ?></span>
            <?php endif; ?>

            <?php foreach ($gruposPermisos as $grupo => $permisos): ?>
                <h3 class="section-title" style="margin-top:16px;font-size:0.95rem"><?= e(ucfirst($grupo)) ?></h3>
                <?php foreach ($permisos as $permiso): ?>
                    <div class="form-check">
                        <input type="checkbox" id="permiso_<?= (int) $permiso['id'] ?>" name="permisos[]"
                               value="<?= (int) $permiso['id'] ?>"
                            <?= in_array((int) $permiso['id'], $permisosRol, true) ? 'checked' : '' ?>>
                        <label for="permiso_<?= (int) $permiso['id'] ?>"><?= e($permiso['nombre']) ?> (<?= e($permiso['slug']) ?>)</label>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>

        <button type="submit" class="btn btn-primary" style="margin-top:12px">Guardar</button>
    </form>
</main>
</body>
</html>
