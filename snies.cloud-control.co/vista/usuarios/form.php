<?php
/** @var array<string,mixed>|null $usuario */
/** @var list<int> $rolesUsuario */
/** @var array<int,array<string,mixed>> $instituciones */
/** @var array<int,array<string,mixed>> $dependencias */
/** @var array<int,array<string,mixed>> $roles */
/** @var array<string,string> $errores */
/** @var list<string> $permisosEfectivos */
/** @var array<int,array<string,mixed>> $modulosDisponibles */
/** @var list<int> $modulosUsuario */
$erroresPassword ??= [];
$permisosEfectivos ??= [];
$modulosDisponibles ??= [];
$modulosUsuario ??= [];
$mensajeAprobado ??= false;
$esEdicion = $usuario !== null && isset($usuario['id']);
$accion = $esEdicion ? url('admin/usuarios/' . (int) $usuario['id']) : url('admin/usuarios');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esEdicion ? 'Editar usuario' : 'Nuevo usuario' ?> — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('admin/usuarios')) ?>">&larr; Gestión de usuarios</a>
    <h1 class="page-title"><?= $esEdicion ? 'Editar usuario' : 'Nuevo usuario' ?></h1>

    <?php if ($mensajeAprobado): ?>
        <p class="alert alert-success">
            Cuenta creada a partir de una solicitud de registro, sin roles ni módulos asignados.
            Asígnelos a continuación para activar su acceso.
        </p>
    <?php endif; ?>

    <form method="post" action="<?= e($accion) ?>" class="form-card">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="nombre">Nombre</label>
            <input class="form-control" type="text" id="nombre" name="nombre" maxlength="150" required
                   value="<?= e((string) ($usuario['nombre'] ?? '')) ?>">
            <?php if (isset($errores['nombre'])): ?>
                <span class="field-error"><?= e($errores['nombre']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="email">Correo electrónico</label>
            <input class="form-control" type="email" id="email" name="email" maxlength="150" required
                   value="<?= e((string) ($usuario['email'] ?? '')) ?>">
            <?php if (isset($errores['email'])): ?>
                <span class="field-error"><?= e($errores['email']) ?></span>
            <?php endif; ?>
        </div>

        <?php if (!$esEdicion): ?>
            <div class="form-group">
                <label for="password">Contraseña inicial</label>
                <input class="form-control" type="password" id="password" name="password" required>
                <p class="helper-text">Mínimo 8 caracteres.</p>
                <?php if (isset($errores['password'])): ?>
                    <span class="field-error"><?= e($errores['password']) ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="form-group">
            <label for="institucion_id">Institución</label>
            <select class="form-control" id="institucion_id" name="institucion_id">
                <option value="">-- Sin institución --</option>
                <?php foreach ($instituciones as $institucion): ?>
                    <option value="<?= (int) $institucion['id'] ?>"
                        <?= ((int) ($usuario['institucion_id'] ?? 0) === (int) $institucion['id']) ? 'selected' : '' ?>>
                        <?= e($institucion['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errores['institucion_id'])): ?>
                <span class="field-error"><?= e($errores['institucion_id']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="dependencia_id">Dependencia</label>
            <select class="form-control" id="dependencia_id" name="dependencia_id">
                <option value="">-- Sin dependencia --</option>
                <?php foreach ($dependencias as $dependencia): ?>
                    <option value="<?= (int) $dependencia['id'] ?>"
                        <?= ((int) ($usuario['dependencia_id'] ?? 0) === (int) $dependencia['id']) ? 'selected' : '' ?>>
                        <?= e($dependencia['institucion_nombre']) ?> — <?= e($dependencia['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p class="helper-text">Debe pertenecer a la institución seleccionada.</p>
            <?php if (isset($errores['dependencia_id'])): ?>
                <span class="field-error"><?= e($errores['dependencia_id']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label>Roles</label>
            <?php foreach ($roles as $rol): ?>
                <div class="form-check">
                    <input type="checkbox" id="rol_<?= (int) $rol['id'] ?>" name="roles[]" value="<?= (int) $rol['id'] ?>"
                        <?= in_array((int) $rol['id'], $rolesUsuario, true) ? 'checked' : '' ?>>
                    <label for="rol_<?= (int) $rol['id'] ?>"><?= e($rol['nombre']) ?></label>
                </div>
            <?php endforeach; ?>
            <?php if (isset($errores['roles'])): ?>
                <span class="field-error"><?= e($errores['roles']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group form-check">
            <input type="checkbox" id="activo" name="activo" value="1"
                   <?= (!isset($usuario['activo']) || (int) $usuario['activo'] === 1) ? 'checked' : '' ?>>
            <label for="activo">Activo</label>
        </div>

        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>

    <?php if ($esEdicion): ?>
        <h2 class="section-title">Permisos efectivos</h2>
        <p class="helper-text">
            Resultado real de los roles asignados arriba — no se editan aquí directamente;
            para cambiarlos, modifique los roles y guarde.
        </p>
        <p>
            <?php if ($permisosEfectivos === []): ?>
                <span class="badge badge-muted">Sin permisos</span>
            <?php else: ?>
                <?php foreach ($permisosEfectivos as $permisoSlug): ?>
                    <span class="badge badge-muted"><?= e($permisoSlug) ?></span>
                <?php endforeach; ?>
            <?php endif; ?>
        </p>

        <h2 class="section-title">Módulos autorizados</h2>
        <p class="helper-text">
            Habilita el espacio de trabajo operativo de cada módulo (plantillas, cargas,
            historial). No otorga permisos administrativos globales.
        </p>
        <form method="post" action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/modulos')) ?>" class="form-card">
            <?= csrf_field() ?>
            <?php if ($modulosDisponibles === []): ?>
                <p>No hay módulos registrados.</p>
            <?php else: ?>
                <?php foreach ($modulosDisponibles as $modulo): ?>
                    <div class="form-check">
                        <input type="checkbox" id="modulo_<?= (int) $modulo['id'] ?>" name="modulos[]"
                               value="<?= (int) $modulo['id'] ?>"
                            <?= in_array((int) $modulo['id'], $modulosUsuario, true) ? 'checked' : '' ?>>
                        <label for="modulo_<?= (int) $modulo['id'] ?>">
                            <?= e($modulo['nombre']) ?>
                            <?php if (((int) $modulo['activo']) !== 1): ?>
                                <span class="badge badge-muted">Inactivo</span>
                            <?php endif; ?>
                        </label>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <button type="submit" class="btn btn-secondary" style="margin-top:12px">Guardar módulos</button>
        </form>

        <h2 class="section-title" id="restablecer-password">Restablecer contraseña</h2>
        <form method="post" action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/restablecer-password')) ?>" class="form-card">
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="password">Nueva contraseña</label>
                <input class="form-control" type="password" id="password" name="password" required>
                <p class="helper-text">Mínimo 8 caracteres. El administrador la define directamente; nunca se muestra la contraseña actual.</p>
                <?php if (isset($erroresPassword['password'])): ?>
                    <span class="field-error"><?= e($erroresPassword['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="password_confirmacion">Confirmar contraseña</label>
                <input class="form-control" type="password" id="password_confirmacion" name="password_confirmacion" required>
            </div>

            <button type="submit" class="btn btn-secondary">Restablecer contraseña</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
