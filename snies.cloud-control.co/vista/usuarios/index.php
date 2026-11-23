<?php
/** @var array<int,array<string,mixed>> $usuarios */
/** @var array<int,bool> $idsAdmin */
/** @var array<int,array<string,mixed>> $roles */
/** @var array{q:string,estado:string,rol:int|null} $filtros */
/** @var bool $esAdminActual */
/** @var int|null $idUsuarioActual */
/** @var array<int,bool> $idsElegiblesImpersonar */
/** @var array<int,bool> $idsEliminables */
/** @var int $totalSolicitudesPendientes */
$enlaceRegistro = rtrim((string) config('app.url'), '/') . '/registro';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestión de usuarios — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <div class="tabs">
        <a class="tabs__item is-active" href="<?= e(url('admin/usuarios')) ?>">Usuarios</a>
        <a class="tabs__item" href="<?= e(url('admin/roles')) ?>">Roles y permisos</a>
        <a class="tabs__item" href="<?= e(url('admin/solicitudes-registro')) ?>">
            Solicitudes de registro
            <?php if ($totalSolicitudesPendientes > 0): ?>
                <span class="badge badge-warning"><?= $totalSolicitudesPendientes ?></span>
            <?php endif; ?>
        </a>
    </div>
    <h1 class="page-title">Gestión de usuarios</h1>
    <p class="page-subtitle">Centro único de administración de cuentas, roles, permisos y acceso a módulos.</p>

    <p>
        <a class="btn btn-primary" href="<?= e(url('admin/usuarios/crear')) ?>">+ Nuevo usuario</a>
    </p>

    <div class="form-card" style="max-width:100%">
        <label for="enlace-registro">Registro público</label>
        <p class="helper-text">Comparta este enlace con quien deba solicitar una cuenta. No requiere sesión.</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <input class="form-control" id="enlace-registro" type="text" readonly
                   style="flex:1;min-width:240px" value="<?= e($enlaceRegistro) ?>"
                   onclick="this.select()">
            <a class="btn btn-secondary btn-sm" href="<?= e($enlaceRegistro) ?>" target="_blank" rel="noopener">Abrir</a>
            <button type="button" class="btn btn-secondary btn-sm" id="copiar-enlace-registro">Copiar</button>
        </div>
    </div>
    <script>
    (function () {
        var boton = document.getElementById('copiar-enlace-registro');
        var campo = document.getElementById('enlace-registro');
        if (!boton || !campo) { return; }
        boton.addEventListener('click', function () {
            campo.select();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(campo.value).catch(function () { document.execCommand('copy'); });
            } else {
                document.execCommand('copy');
            }
            var textoOriginal = boton.textContent;
            boton.textContent = 'Copiado';
            setTimeout(function () { boton.textContent = textoOriginal; }, 1500);
        });
    })();
    </script>

    <form method="get" action="<?= e(url('admin/usuarios')) ?>" class="form-card" style="max-width:100%">
        <div class="card-grid" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr));padding:0">
            <div class="form-group">
                <label for="q">Buscar</label>
                <input class="form-control" type="text" id="q" name="q" placeholder="Nombre o correo"
                       value="<?= e($filtros['q']) ?>">
            </div>
            <div class="form-group">
                <label for="estado">Estado</label>
                <select class="form-control" id="estado" name="estado">
                    <option value="">-- Todos --</option>
                    <option value="1" <?= $filtros['estado'] === '1' ? 'selected' : '' ?>>Activo</option>
                    <option value="0" <?= $filtros['estado'] === '0' ? 'selected' : '' ?>>Inactivo</option>
                </select>
            </div>
            <div class="form-group">
                <label for="rol">Rol</label>
                <select class="form-control" id="rol" name="rol">
                    <option value="">-- Todos --</option>
                    <?php foreach ($roles as $rol): ?>
                        <option value="<?= (int) $rol['id'] ?>" <?= $filtros['rol'] === (int) $rol['id'] ? 'selected' : '' ?>>
                            <?= e($rol['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Filtrar</button>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/usuarios')) ?>">Limpiar</a>
    </form>

    <div class="table-wrap" style="margin-top:16px">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Correo</th>
                <th>Institución</th>
                <th>Dependencia</th>
                <th>Roles</th>
                <th>Módulos</th>
                <th>Estado</th>
                <th>Creado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($usuarios as $usuario): ?>
                <tr>
                    <td>
                        <?php if (isset($idsAdmin[(int) $usuario['id']])): ?>
                            <span class="star-admin" title="Rol administrativo">&#9733;</span>
                        <?php endif; ?>
                        <?= e($usuario['nombre']) ?>
                    </td>
                    <td><?= e($usuario['email']) ?></td>
                    <td><?= e((string) ($usuario['institucion_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($usuario['dependencia_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($usuario['roles_nombres'] ?? 'Sin roles')) ?></td>
                    <td>
                        <?php if ((int) $usuario['total_modulos'] > 0): ?>
                            <span class="badge badge-muted" title="Gestionar desde Módulos → Usuarios autorizados">
                                <?= (int) $usuario['total_modulos'] ?> módulo(s)
                            </span>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="post"
                              action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/' . (((int) $usuario['activo']) === 1 ? 'desactivar' : 'activar'))) ?>"
                              class="btn-form">
                            <?= csrf_field() ?>
                            <button type="submit"
                                    class="state-switch <?= ((int) $usuario['activo']) === 1 ? 'state-switch--on' : '' ?>"
                                    title="<?= ((int) $usuario['activo']) === 1 ? 'Activo — clic para desactivar' : 'Inactivo — clic para activar' ?>"
                                    aria-label="<?= ((int) $usuario['activo']) === 1 ? 'Desactivar usuario' : 'Activar usuario' ?>">
                                <span class="state-switch__knob"></span>
                            </button>
                        </form>
                    </td>
                    <td><?= e((string) $usuario['created_at']) ?></td>
                    <td>
                        <div class="icon-btn-group">
                            <a class="icon-btn icon-btn--edit" title="Editar"
                               href="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/editar')) ?>">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4Z"></path>
                                </svg>
                            </a>

                            <a class="icon-btn icon-btn--warning" title="Restablecer contraseña"
                               href="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/editar#restablecer-password')) ?>">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"></path>
                                    <circle cx="16.5" cy="7.5" r=".5" fill="currentColor"></circle>
                                </svg>
                            </a>

                            <?php if (isset($idsEliminables[(int) $usuario['id']])): ?>
                                <form method="post" action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/eliminar')) ?>" class="btn-form"
                                      onsubmit="return confirm('¿Eliminar definitivamente a <?= e(addslashes($usuario['nombre'])) ?>? Esta acción no se puede deshacer.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="icon-btn icon-btn--danger" title="Eliminar" aria-label="Eliminar usuario">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <polyline points="3 6 5 6 21 6"></polyline>
                                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path>
                                            <path d="M10 11v6"></path><path d="M14 11v6"></path>
                                            <path d="M9 6V4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"></path>
                                        </svg>
                                    </button>
                                </form>
                            <?php endif; ?>

                            <?php if ($esAdminActual && (int) $usuario['id'] !== $idUsuarioActual && isset($idsElegiblesImpersonar[(int) $usuario['id']])): ?>
                                <form method="post" action="<?= e(url('admin/usuarios/' . (int) $usuario['id'] . '/impersonar')) ?>" class="btn-form"
                                      onsubmit="return confirm('¿Ingresar como <?= e(addslashes($usuario['nombre'])) ?>? Podrá volver a su sesión de administrador en cualquier momento.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="icon-btn icon-btn--impersonate" title="Ingresar como usuario">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
                                            <polyline points="10 17 15 12 10 7"></polyline>
                                            <line x1="15" y1="12" x2="3" y2="12"></line>
                                        </svg>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($usuarios === []): ?>
                <tr><td colspan="9">No hay usuarios que coincidan con los filtros.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
