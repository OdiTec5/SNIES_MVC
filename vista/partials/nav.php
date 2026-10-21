<?php
/**
 * Menú lateral (sidebar) compartido. Resuelve el usuario autenticado y
 * sus permisos por sí mismo (no depende de variables pasadas por el
 * controlador) para poder incluirse desde cualquier vista con:
 *   require base_path('vista/partials/nav.php');
 * Esto es solo una conveniencia visual — cada ruta ya exige el permiso
 * real con require_permission(), independientemente de qué enlaces se
 * muestren aquí. La estrella ★ es igualmente solo un indicador visual
 * (deriva de hasRole('admin')), nunca un mecanismo de autorización.
 *
 * Se renderiza como <aside class="app-sidebar"> seguido de
 * <header class="app-header"> (campanita + menú de usuario), ambos
 * inmediatamente antes de <main class="container"> en cada vista; el
 * layout completo (sidebar fijo a la izquierda + cabecera fija arriba +
 * contenido desplazado) se resuelve en CSS mediante el selector de
 * hermano general `.app-sidebar ~ .container` — así no hace falta
 * envolver cada vista en un contenedor adicional.
 */
$navUsuario = (new \Servicio\AuthService())->user();
$navPermisos = [];
$navEsAdministrador = false;
$navMensajesRecientes = [];
$navMensajesNoLeidos = 0;

if ($navUsuario !== null) {
    $navAuthz = new \Servicio\AuthorizationService();
    $navPermisos = $navAuthz->permissionSlugsFor((int) $navUsuario['id']);
    $navEsAdministrador = $navAuthz->hasRole((int) $navUsuario['id'], 'admin');

    $navMensajeService = new \Servicio\MensajeService();
    $navMensajesRecientes = $navMensajeService->recientes((int) $navUsuario['id'], 5);
    $navMensajesNoLeidos = $navMensajeService->contarNoLeidos((int) $navUsuario['id']);
}

$navTiene = static fn (string $slug): bool => in_array($slug, $navPermisos, true);

$navRutaActual = current_path();

// $exacta = true compara con igualdad estricta; si no, también coincide
// con cualquier sub-ruta ("/admin/usuarios/5/editar" activa "/admin/usuarios").
$navEsActivo = static function (string $ruta, bool $exacta = false) use ($navRutaActual): bool {
    if ($exacta) {
        return $navRutaActual === $ruta;
    }

    return $navRutaActual === $ruta || str_starts_with($navRutaActual, $ruta . '/');
};

// "Gestión de plantillas" cubre tanto /admin/plantillas como las rutas de
// edición/versionado bajo /plantillas/{id}/... — distinto del catálogo
// público, que solo vive en la ruta exacta /plantillas.
$navPlantillasAdminActiva = $navEsActivo('/admin/plantillas')
    || str_starts_with($navRutaActual, '/plantillas/');
$navModulosActiva = $navEsActivo('/modulos');

$navItemsConfiguracion = [
    ['usuarios.ver', 'admin/usuarios', 'Usuarios'],
    ['roles.ver', 'admin/roles', 'Roles y permisos'],
    ['instituciones.ver', 'admin/instituciones', 'Institución'],
    ['dependencias.ver', 'admin/dependencias', 'Dependencias'],
    ['periodos.ver', 'admin/periodos', 'Periodos'],
    ['configuraciones.ver', 'admin/configuracion', 'Configuración del sistema'],
    ['actividad.ver', 'admin/actividad', 'Actividad'],
];
$navMostrarConfiguracion = false;
$navConfiguracionActiva = $navPlantillasAdminActiva || $navModulosActiva;
foreach ($navItemsConfiguracion as [$navSlug, $navRutaItem, ]) {
    if ($navTiene($navSlug)) {
        $navMostrarConfiguracion = true;

        if ($navEsActivo('/' . $navRutaItem)) {
            $navConfiguracionActiva = true;
        }
    }
}

// "Gestión de plantillas"/"Módulos" también exigen `plantillas_versiones.gestionar`
// (igual que antes, Sprint 4O solo los movió dentro del grupo Configuración
// — no cambia qué permiso los controla).
if ($navTiene('plantillas_versiones.gestionar')) {
    $navMostrarConfiguracion = true;
}

// Mensajería es un grupo desplegable con dos pestañas (Recibidos/Enviados),
// igual que "Configuración": se abre automáticamente en cualquier sub-ruta
// (incluye /mensajeria/{id} y /mensajeria/crear), y cada sub-ítem se marca
// activo solo en su ruta exacta.
$navMensajeriaActiva = $navEsActivo('/mensajeria');

// Sprint 4P: "Mis módulos" reemplaza a "Plantillas"/"Cargas" como destino
// principal del trabajo cotidiano — esas dos rutas siguen existiendo
// (compatibilidad, catálogo público, vista admin "todas las cargas") pero
// ya no son enlaces de primer nivel del menú.
$navMisModulosActiva = $navEsActivo('/mis-modulos');
?>
<?php if ($navUsuario !== null): ?>
    <aside class="app-sidebar">
        <div class="app-sidebar__brand">
            <a href="<?= e(url('dashboard')) ?>">Prevalidador SNIES/HECAA</a>
        </div>

        <nav class="app-sidebar__nav">
            <a class="<?= $navEsActivo('/dashboard') ? 'is-active' : '' ?>" href="<?= e(url('dashboard')) ?>">Dashboard</a>
            <a class="<?= $navMisModulosActiva ? 'is-active' : '' ?>" href="<?= e(url('mis-modulos')) ?>">Mis módulos</a>

            <details class="app-sidebar__group" <?= $navMensajeriaActiva ? 'open' : '' ?>>
                <summary>Mensajería</summary>
                <div class="app-sidebar__subnav">
                    <a class="<?= $navEsActivo('/mensajeria', true) ? 'is-active' : '' ?>" href="<?= e(url('mensajeria')) ?>">Recibidos</a>
                    <a class="<?= $navEsActivo('/mensajeria/enviados', true) ? 'is-active' : '' ?>" href="<?= e(url('mensajeria/enviados')) ?>">Enviados</a>
                </div>
            </details>

            <?php if ($navMostrarConfiguracion): ?>
                <details class="app-sidebar__group" <?= $navConfiguracionActiva ? 'open' : '' ?>>
                    <summary>Configuración</summary>
                    <div class="app-sidebar__subnav">
                        <?php if ($navTiene('plantillas_versiones.gestionar')): ?>
                            <a class="<?= $navPlantillasAdminActiva ? 'is-active' : '' ?>" href="<?= e(url('admin/plantillas')) ?>">Gestión de plantillas</a>
                            <a class="<?= $navModulosActiva ? 'is-active' : '' ?>" href="<?= e(url('modulos')) ?>">Módulos</a>
                        <?php endif; ?>
                        <?php foreach ($navItemsConfiguracion as [$navSlug, $navRutaItem, $navEtiqueta]): ?>
                            <?php if ($navTiene($navSlug)): ?>
                                <a class="<?= $navEsActivo('/' . $navRutaItem) ? 'is-active' : '' ?>" href="<?= e(url($navRutaItem)) ?>"><?= e($navEtiqueta) ?></a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        </nav>
    </aside>

    <header class="app-header">
        <details class="app-header__bell">
            <summary aria-label="Notificaciones">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <?php if ($navMensajesNoLeidos > 0): ?>
                    <span class="app-header__bell-badge"><?= $navMensajesNoLeidos > 9 ? '9+' : $navMensajesNoLeidos ?></span>
                <?php endif; ?>
            </summary>
            <div class="app-header__bell-dropdown">
                <?php if ($navMensajesRecientes === []): ?>
                    <p class="app-header__bell-empty">Sin notificaciones.</p>
                <?php else: ?>
                    <?php foreach ($navMensajesRecientes as $navMensaje): ?>
                        <a class="app-header__bell-item <?= (int) $navMensaje['leido'] === 0 ? 'is-unread' : '' ?>"
                           href="<?= e(url('mensajeria/' . (int) $navMensaje['id'])) ?>">
                            <span class="app-header__bell-item-remitente"><?= e((string) ($navMensaje['remitente_nombre'] ?? 'Sistema')) ?></span>
                            <span class="app-header__bell-item-asunto"><?= e((string) $navMensaje['asunto']) ?></span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
                <a class="app-header__bell-viewall" href="<?= e(url('mensajeria')) ?>">Ver toda la mensajería</a>
            </div>
        </details>

        <details class="app-header__theme">
            <summary aria-label="Tema">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="4"></circle>
                    <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path>
                </svg>
            </summary>
            <div class="app-header__theme-dropdown" role="group" aria-label="Tema">
                <button type="button" class="app-header__theme-option" data-theme-choice="light">Claro</button>
                <button type="button" class="app-header__theme-option" data-theme-choice="dark">Oscuro</button>
                <button type="button" class="app-header__theme-option" data-theme-choice="auto">Automático</button>
            </div>
        </details>

        <details class="app-header__user">
            <summary>
                <?php if ($navEsAdministrador): ?><span class="star-admin" title="Rol administrativo">&#9733;</span><?php endif; ?>
                <?= e($navUsuario['nombre']) ?>
                <span class="app-header__chevron">&#9662;</span>
            </summary>
            <div class="app-header__user-dropdown">
                <a href="<?= e(url('perfil')) ?>">Mi perfil</a>
                <form method="post" action="<?= e(url('logout')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit">Cerrar sesión</button>
                </form>
            </div>
        </details>
    </header>
    <script src="<?= e(url('assets/js/theme.js')) ?>"></script>
<?php endif; ?>
