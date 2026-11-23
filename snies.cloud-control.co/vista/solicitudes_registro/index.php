<?php
/** @var array<int,array<string,mixed>> $solicitudes */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Solicitudes de registro — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <div class="tabs">
        <a class="tabs__item" href="<?= e(url('admin/usuarios')) ?>">Usuarios</a>
        <a class="tabs__item" href="<?= e(url('admin/roles')) ?>">Roles y permisos</a>
        <a class="tabs__item is-active" href="<?= e(url('admin/solicitudes-registro')) ?>">Solicitudes de registro</a>
    </div>
    <h1 class="page-title">Solicitudes de registro</h1>
    <p class="page-subtitle">
        Personas que solicitaron acceso desde el enlace de registro público. Aprobar crea la
        cuenta sin privilegios; los roles y módulos se asignan después, desde la ficha del usuario.
    </p>

    <div class="table-wrap">
        <table class="table">
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Correo</th>
                <th>Institución</th>
                <th>Dependencia</th>
                <th>Mensaje</th>
                <th>Estado</th>
                <th>Solicitada</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($solicitudes as $solicitud): ?>
                <tr>
                    <td><?= e($solicitud['nombre']) ?></td>
                    <td><?= e($solicitud['email']) ?></td>
                    <td><?= e((string) ($solicitud['institucion_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($solicitud['dependencia_nombre'] ?? '—')) ?></td>
                    <td><?= e((string) ($solicitud['mensaje'] ?? '—')) ?></td>
                    <td>
                        <?php if ($solicitud['estado'] === 'pendiente'): ?>
                            <span class="badge badge-warning">Pendiente</span>
                        <?php elseif ($solicitud['estado'] === 'aprobada'): ?>
                            <span class="badge badge-success">Aprobada</span>
                        <?php else: ?>
                            <span class="badge badge-danger">Rechazada</span>
                            <?php if (!empty($solicitud['motivo_rechazo'])): ?>
                                <br><small><?= e($solicitud['motivo_rechazo']) ?></small>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($solicitud['revisor_nombre'] !== null): ?>
                            <br><small>por <?= e($solicitud['revisor_nombre']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= e((string) $solicitud['created_at']) ?></td>
                    <td>
                        <?php if ($solicitud['estado'] === 'pendiente'): ?>
                            <div class="icon-btn-group" style="flex-direction:column;align-items:stretch;gap:6px">
                                <form method="post" action="<?= e(url('admin/solicitudes-registro/' . (int) $solicitud['id'] . '/aprobar')) ?>" class="btn-form"
                                      onsubmit="return confirm('¿Aprobar la solicitud de <?= e(addslashes($solicitud['nombre'])) ?>? Se creará su cuenta sin roles ni módulos asignados.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-primary btn-sm">Aprobar</button>
                                </form>
                                <form method="post" action="<?= e(url('admin/solicitudes-registro/' . (int) $solicitud['id'] . '/rechazar')) ?>" class="btn-form"
                                      onsubmit="var motivo = prompt('Motivo del rechazo (opcional) para <?= e(addslashes($solicitud['nombre'])) ?>:', ''); if (motivo === null) { return false; } this.querySelector('[name=motivo_rechazo]').value = motivo; return true;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="motivo_rechazo" value="">
                                    <button type="submit" class="btn btn-secondary btn-sm">Rechazar</button>
                                </form>
                            </div>
                        <?php elseif ($solicitud['usuario_creado_id'] !== null): ?>
                            <a class="btn btn-secondary btn-sm"
                               href="<?= e(url('admin/usuarios/' . (int) $solicitud['usuario_creado_id'] . '/editar')) ?>">Ver cuenta</a>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($solicitudes === []): ?>
                <tr><td colspan="8">No hay solicitudes de registro.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>
</body>
</html>
