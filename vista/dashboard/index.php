<?php
/** @var array{id:int,nombre:string,email:string} $user */
/** @var array<int,array{nombre:string,slug:string}> $roles */
/** @var array{total_modulos_activos:int,total_plantillas:int,plantillas_con_version_activa:int,plantillas_pendientes:int} $estadisticas */
/** @var array{usuarios:int,usuarios_activos:int,cargas:int,prevalidaciones:int} $metricasSistema */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Panel — Prevalidador SNIES/HECAA</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<?php require base_path('vista/partials/nav.php'); ?>

<main class="container">
    <h1 class="page-title">Panel</h1>
    <p class="page-subtitle">
        <?= e($user['nombre']) ?> &middot; <?= e($user['email']) ?> &middot;
        <?= $roles === [] ? 'sin roles asignados' : e(implode(', ', array_column($roles, 'nombre'))) ?>
    </p>

    <h2 class="section-title">Estado del catálogo de plantillas</h2>
    <div class="stat-grid">
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $estadisticas['total_modulos_activos'] ?></div>
            <div class="stat-card__label">Módulos activos</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $estadisticas['total_plantillas'] ?></div>
            <div class="stat-card__label">Plantillas registradas</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $estadisticas['plantillas_con_version_activa'] ?></div>
            <div class="stat-card__label">Con versión publicada</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $estadisticas['plantillas_pendientes'] ?></div>
            <div class="stat-card__label">Pendientes de cargar</div>
        </div>
    </div>
    <p class="helper-text">
        El sistema está preparado para las 52 plantillas oficiales SNIES/HECAA; estos valores
        reflejan únicamente las plantillas realmente registradas hasta ahora.
    </p>

    <h2 class="section-title">Sistema</h2>
    <div class="stat-grid">
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $metricasSistema['usuarios'] ?></div>
            <div class="stat-card__label">Usuarios</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $metricasSistema['usuarios_activos'] ?></div>
            <div class="stat-card__label">Usuarios activos</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $metricasSistema['cargas'] ?></div>
            <div class="stat-card__label">Cargas</div>
        </div>
        <div class="stat-card">
            <div class="stat-card__value"><?= (int) $metricasSistema['prevalidaciones'] ?></div>
            <div class="stat-card__label">Prevalidaciones</div>
        </div>
    </div>

    <h2 class="section-title">Accesos</h2>
    <div class="card-grid">
        <article class="card">
            <h3 class="card__title">Plantillas oficiales</h3>
            <p class="card__meta">Consultar y descargar las plantillas publicadas.</p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" href="<?= e(url('plantillas')) ?>">Ver plantillas</a>
            </div>
        </article>
        <article class="card">
            <h3 class="card__title">Mis cargas</h3>
            <p class="card__meta">Subir un Excel diligenciado y ejecutar la prevalidación.</p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" href="<?= e(url('cargas')) ?>">Ver mis cargas</a>
            </div>
        </article>
    </div>

    <form method="post" action="logout" style="margin-top:32px">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-secondary">Cerrar sesión</button>
    </form>
</main>
</body>
</html>
