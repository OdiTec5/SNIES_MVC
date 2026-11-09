<?php
/** @var array<int,array<string,mixed>> $registros */
/** @var array<int,bool> $idsAdmin */
/** @var array<int,string> $accionesDisponibles */
/** @var array{usuario:string,accion:string,desde:string,hasta:string} $filtros */
/** @var int $pagina */
/** @var int $totalPaginas */
/** @var int $total */
$conFiltros = static function (array $extra) use ($filtros, $pagina): string {
    $params = array_filter(array_merge($filtros, $extra), static fn ($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Actividad — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= asset_version('assets/css/app.css') ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <a class="back-link" href="<?= e(url('dashboard')) ?>">&larr; Panel</a>
    <h1 class="page-title">Actividad</h1>
    <p class="page-subtitle"><?= (int) $total ?> registro(s) encontrados.</p>

    <form method="get" action="<?= e(url('admin/actividad')) ?>" class="form-card" style="max-width:100%">
        <div class="card-grid" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr));padding:0">
            <div class="form-group">
                <label for="usuario">Usuario</label>
                <input class="form-control" type="text" id="usuario" name="usuario" value="<?= e($filtros['usuario']) ?>">
            </div>
            <div class="form-group">
                <label for="accion">Acción</label>
                <select class="form-control" id="accion" name="accion">
                    <option value="">-- Todas --</option>
                    <?php foreach ($accionesDisponibles as $accionDisponible): ?>
                        <option value="<?= e($accionDisponible) ?>" <?= $filtros['accion'] === $accionDisponible ? 'selected' : '' ?>>
                            <?= e($accionDisponible) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="desde">Desde</label>
                <input class="form-control" type="date" id="desde" name="desde" value="<?= e($filtros['desde']) ?>">
            </div>
            <div class="form-group">
                <label for="hasta">Hasta</label>
                <input class="form-control" type="date" id="hasta" name="hasta" value="<?= e($filtros['hasta']) ?>">
            </div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Filtrar</button>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('admin/actividad')) ?>">Limpiar</a>
    </form>

    <div class="table-wrap" style="margin-top:16px">
        <table class="table">
            <thead>
            <tr>
                <th>Fecha</th>
                <th>Usuario</th>
                <th>Acción</th>
                <th>Recurso</th>
                <th>Descripción</th>
                <th>IP</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($registros as $registro): ?>
                <tr>
                    <td><?= e((string) $registro['created_at']) ?></td>
                    <td>
                        <?php if ($registro['user_id'] !== null && isset($idsAdmin[(int) $registro['user_id']])): ?>
                            <span class="star-admin" title="Rol administrativo">&#9733;</span>
                        <?php endif; ?>
                        <?= e((string) ($registro['usuario_nombre'] ?? 'Usuario eliminado')) ?>
                    </td>
                    <td><?= e($registro['accion']) ?></td>
                    <td>
                        <?php if ($registro['subject_type'] !== null): ?>
                            <?= e((string) $registro['subject_type']) ?>#<?= e((string) $registro['subject_id']) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= e((string) ($registro['descripcion'] ?? '')) ?></td>
                    <td><?= e((string) ($registro['ip'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($registros === []): ?>
                <tr><td colspan="6">No hay registros de actividad con estos filtros.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPaginas > 1): ?>
        <p style="margin-top:12px">
            <?php for ($p = 1; $p <= $totalPaginas; $p++): ?>
                <?php if ($p === $pagina): ?>
                    <strong><?= $p ?></strong>
                <?php else: ?>
                    <a href="<?= e(url('admin/actividad') . $conFiltros(['pagina' => (string) $p])) ?>"><?= $p ?></a>
                <?php endif; ?>
                &nbsp;
            <?php endfor; ?>
        </p>
    <?php endif; ?>
</main>
</body>
</html>
