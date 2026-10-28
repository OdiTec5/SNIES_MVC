<?php
/** @var array{id:int,nombre:string,email:string} $user */
/** @var array<int,array{nombre:string,slug:string}> $roles */
/** @var array{total_modulos_activos:int,total_plantillas:int,plantillas_con_version_activa:int,plantillas_pendientes:int} $estadisticas */
/** @var array{usuarios:int,usuarios_activos:int,cargas:int,prevalidaciones:int} $metricasSistema */
/** @var bool $manualValidacionDisponible */
/** @var bool $manualConceptosDisponible */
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
        El catálogo está preparado para incorporar las 52 plantillas oficiales SNIES/HECAA.
        Los indicadores muestran únicamente las plantillas actualmente registradas.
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
            <h3 class="card__title">Mis módulos</h3>
            <p class="card__meta">
                Consultar las plantillas oficiales, cargar un archivo diligenciado y revisar el
                historial de cada módulo al que tiene acceso autorizado.
            </p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" href="<?= e(url('mis-modulos')) ?>">Entrar a mis módulos</a>
            </div>
        </article>
    </div>

    <h2 class="section-title">Manuales</h2>
    <div class="card-grid">
        <article class="card">
            <h3 class="card__title">Manual de usuario del Prevalidador</h3>
            <p class="card__meta">
                <span class="badge badge-success">Disponible</span>
            </p>
            <p class="card__meta">
                Guía de uso de esta aplicación: acceso, módulos, carga de archivos, prevalidación,
                participantes y mensajería.
            </p>
            <div class="card__actions">
                <a class="btn btn-primary btn-sm" href="<?= e(url('manuales/prevalidador')) ?>">Descargar</a>
            </div>
        </article>

        <article class="card">
            <h3 class="card__title">Manual de validación SNIES</h3>
            <?php if ($manualValidacionDisponible): ?>
                <p class="card__meta"><span class="badge badge-success">Disponible</span></p>
                <div class="card__actions">
                    <a class="btn btn-primary btn-sm" href="<?= e(url('manuales/validacion/descargar')) ?>">Descargar</a>
                </div>
            <?php else: ?>
                <p class="card__meta"><span class="badge badge-muted">No disponible</span></p>
                <p class="helper-text">Todavía no se ha cargado este documento.</p>
            <?php endif; ?>
        </article>

        <article class="card">
            <h3 class="card__title">Manual de conceptos SNIES</h3>
            <?php if ($manualConceptosDisponible): ?>
                <p class="card__meta"><span class="badge badge-success">Disponible</span></p>
                <div class="card__actions">
                    <a class="btn btn-primary btn-sm" href="<?= e(url('manuales/conceptos/descargar')) ?>">Descargar</a>
                </div>
            <?php else: ?>
                <p class="card__meta"><span class="badge badge-muted">No disponible</span></p>
                <p class="helper-text">Todavía no se ha cargado este documento.</p>
            <?php endif; ?>
        </article>
    </div>
</main>
</body>
</html>
