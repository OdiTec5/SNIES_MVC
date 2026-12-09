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
$navImpersonacion = new \Servicio\ImpersonacionService();
$navImpersonando = $navImpersonacion->activa();
$navObjetivoImpersonado = $navImpersonando ? $navImpersonacion->objetivoActual() : null;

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

// Sprint 1 "Navegación de Configuración" (opción A): el recorrido
// Módulo → Plantillas del módulo → Versiones vive bajo "Módulos", que es
// adonde apuntan sus enlaces de regreso; así un mismo recorrido nunca
// alterna el resaltado entre dos ítems. "Gestión de plantillas" queda
// solo para el catálogo /admin/plantillas. El catálogo público (ruta
// exacta /plantillas) no coincide con '/plantillas/' y no se ve afectado.
$navPlantillasAdminActiva = $navEsActivo('/admin/plantillas');
$navModulosActiva = $navEsActivo('/modulos')
    || str_starts_with($navRutaActual, '/plantillas/');
$navManualesAdminActiva = $navEsActivo('/admin/manuales');
$navTablasReferenciaAdminActiva = $navEsActivo('/admin/tablas-referencia');

// "AJUSTE ADMINISTRATIVO — Simplificar navegación": Solicitudes de
// registro y Roles y permisos dejan de ser enlaces independientes del
// menú — siguen existiendo como rutas y permisos propios sin ningún
// cambio (RolController/SolicitudRegistroController, 'roles.ver'/
// 'usuarios.ver'), pero ahora solo se llega a ellos desde las pestañas
// de "Gestión de usuarios" (ver vista/usuarios/index.php).
// Quitarlos de aquí es puramente visual: ocultar un enlace nunca
// sustituye la autorización real de cada ruta.
$navItemsConfiguracion = [
    ['usuarios.ver', 'admin/usuarios', 'Usuarios'],
    ['instituciones.ver', 'admin/instituciones', 'Institución'],
    ['dependencias.ver', 'admin/dependencias', 'Dependencias'],
    ['periodos.ver', 'admin/periodos', 'Periodos'],
    ['configuraciones.ver', 'admin/configuracion', 'Configuración del sistema'],
    ['configuraciones.ver', 'admin/manuales', 'Manuales SNIES'],
    ['configuraciones.ver', 'admin/tablas-referencia', 'Tablas de referencia'],
    ['actividad.ver', 'admin/actividad', 'Actividad'],
];
$navMostrarConfiguracion = false;
$navConfiguracionActiva = $navPlantillasAdminActiva || $navModulosActiva || $navManualesAdminActiva || $navTablasReferenciaAdminActiva;
foreach ($navItemsConfiguracion as [$navSlug, $navRutaItem, ]) {
    if ($navTiene($navSlug)) {
        $navMostrarConfiguracion = true;

        if ($navEsActivo('/' . $navRutaItem)) {
            $navConfiguracionActiva = true;
        }
    }
}

// "Usuarios" (etiqueta visible "Gestión de usuarios") también se marca
// activo en /admin/roles y /admin/solicitudes-registro: aunque ya no
// tienen su propio enlace en el menú, siguen siendo, conceptualmente,
// parte de la gestión de usuarios — se accede a ellos desde sus pestañas.
$navUsuariosAdminActiva = $navEsActivo('/admin/usuarios')
    || $navEsActivo('/admin/roles')
    || $navEsActivo('/admin/solicitudes-registro');

if ($navUsuariosAdminActiva && $navTiene('usuarios.ver')) {
    $navConfiguracionActiva = true;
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
    <?php if ($navImpersonando && $navObjetivoImpersonado !== null): ?>
        <div class="impersonation-banner">
            <span class="impersonation-banner__texto">
                Estás accediendo como <strong><?= e($navObjetivoImpersonado['nombre']) ?></strong>
                (<?= e($navObjetivoImpersonado['email']) ?>) mediante impersonación administrativa.
            </span>
            <form method="post" action="<?= e(url('impersonacion/finalizar')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm impersonation-banner__boton">Volver a mi sesión de administrador</button>
            </form>
        </div>
        <script>document.documentElement.classList.add('is-impersonating');</script>
    <?php endif; ?>

    <aside class="app-sidebar">
        <div class="app-sidebar__brand">
            <a class="app-sidebar__brand-link" href="<?= e(url('dashboard')) ?>">
                <img class="app-sidebar__brand-logo"
                     src="<?= e(url('assets/images/logo-universidad-atlantico.png')) ?>"
                     alt="Universidad del Atlántico">
                <span class="app-sidebar__brand-text">
                    <span class="app-sidebar__brand-sigla">PVS</span>
                    <span class="app-sidebar__brand-nombre">(Prevalidador SNIES)</span>
                </span>
            </a>
        </div>

        <nav class="app-sidebar__nav">
            <a class="<?= $navEsActivo('/dashboard') ? 'is-active' : '' ?>" href="<?= e(url('dashboard')) ?>" title="Dashboard">
                <span class="app-sidebar__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect>
                        <rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect>
                    </svg>
                </span>
                <span class="app-sidebar__label">Dashboard</span>
            </a>
            <a class="<?= $navMisModulosActiva ? 'is-active' : '' ?>" href="<?= e(url('mis-modulos')) ?>" title="Mis módulos">
                <span class="app-sidebar__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polygon points="12 2 2 7 12 12 22 7 12 2"></polygon>
                        <polyline points="2 17 12 22 22 17"></polyline><polyline points="2 12 12 17 22 12"></polyline>
                    </svg>
                </span>
                <span class="app-sidebar__label">Mis módulos</span>
            </a>

            <?php if ($navTiene('participantes.ver')): ?>
                <a class="<?= $navEsActivo('/participantes') ? 'is-active' : '' ?>" href="<?= e(url('participantes')) ?>" title="Participantes">
                    <span class="app-sidebar__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle>
                            <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </span>
                    <span class="app-sidebar__label">Participantes</span>
                </a>
            <?php endif; ?>

            <details class="app-sidebar__group" <?= $navMensajeriaActiva ? 'open' : '' ?>>
                <summary title="Mensajería">
                    <span class="app-sidebar__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="2" y="4" width="20" height="16" rx="2"></rect><path d="m22 7-10 5L2 7"></path>
                        </svg>
                    </span>
                    <span class="app-sidebar__label">Mensajería</span>
                </summary>
                <div class="app-sidebar__subnav">
                    <a class="<?= $navEsActivo('/mensajeria', true) ? 'is-active' : '' ?>" href="<?= e(url('mensajeria')) ?>">Recibidos</a>
                    <a class="<?= $navEsActivo('/mensajeria/enviados', true) ? 'is-active' : '' ?>" href="<?= e(url('mensajeria/enviados')) ?>">Enviados</a>
                </div>
            </details>

            <?php if ($navMostrarConfiguracion): ?>
                <details class="app-sidebar__group" <?= $navConfiguracionActiva ? 'open' : '' ?>>
                    <summary title="Configuración">
                        <span class="app-sidebar__icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="3"></circle>
                                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                            </svg>
                        </span>
                        <span class="app-sidebar__label">Configuración</span>
                    </summary>
                    <div class="app-sidebar__subnav">
                        <?php if ($navTiene('plantillas_versiones.gestionar')): ?>
                            <a class="<?= $navPlantillasAdminActiva ? 'is-active' : '' ?>" href="<?= e(url('admin/plantillas')) ?>">Gestión de plantillas</a>
                            <a class="<?= $navModulosActiva ? 'is-active' : '' ?>" href="<?= e(url('modulos')) ?>">Módulos</a>
                        <?php endif; ?>
                        <?php foreach ($navItemsConfiguracion as [$navSlug, $navRutaItem, $navEtiqueta]):
                            // "Usuarios" -> "Gestión de usuarios" (Sprint de impersonación):
                            // mismo permiso, misma ruta, solo cambia la etiqueta visible,
                            // ahora que /admin/usuarios centraliza roles, contraseñas e
                            // impersonación además del CRUD de cuentas.
                            $navEtiqueta = $navRutaItem === 'admin/usuarios' ? 'Gestión de usuarios' : $navEtiqueta;
                        ?>
                            <?php if ($navTiene($navSlug)): ?>
                                <a class="<?= ($navRutaItem === 'admin/usuarios' ? $navUsuariosAdminActiva : $navEsActivo('/' . $navRutaItem)) ? 'is-active' : '' ?>" href="<?= e(url($navRutaItem)) ?>">
                                    <?= e($navEtiqueta) ?>
                                    <?php if ($navRutaItem === 'admin/usuarios'):
                                        // La insignia de solicitudes pendientes (antes en su
                                        // propio enlace de menú, ya retirado) se conserva aquí
                                        // para no perder la señal de "algo requiere atención" —
                                        // el conteo real sigue viniendo de SolicitudRegistroService,
                                        // sin inventar ningún dato nuevo.
                                        $navSolicitudesPendientes = (new \Servicio\SolicitudRegistroService())->contarPendientes();
                                    ?>
                                        <?php if ($navSolicitudesPendientes > 0): ?>
                                            <span class="badge badge-warning"><?= $navSolicitudesPendientes ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        </nav>
    </aside>

    <header class="app-header">
        <button type="button" class="app-header__sidebar-toggle" data-sidebar-toggle aria-label="Contraer o expandir el menú" title="Contraer o expandir el menú">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>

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
    <script src="<?= e(url('assets/js/sidebar.js')) ?>"></script>
    <script src="<?= e(url('assets/js/descargas.js')) ?>?v=<?= asset_version('assets/js/descargas.js') ?>" defer></script>
<?php endif; ?>
