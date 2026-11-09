<?php

declare(strict_types=1);

use Controlador\ActividadController;
use Controlador\AuthController;
use Controlador\CargaController;
use Controlador\ConfiguracionController;
use Controlador\DashboardAdminController;
use Controlador\DashboardController;
use Controlador\DependenciaController;
use Controlador\ImpersonacionController;
use Controlador\InstitucionController;
use Controlador\ManualAdminController;
use Controlador\ManualController;
use Controlador\MensajeController;
use Controlador\MiModuloController;
use Controlador\ModuloController;
use Controlador\ParticipanteController;
use Controlador\PeriodoController;
use Controlador\PerfilController;
use Controlador\PlantillaCatalogoController;
use Controlador\PlantillaController;
use Controlador\PlantillaVersionController;
use Controlador\PrevalidacionController;
use Controlador\RolController;
use Controlador\SolicitudRegistroController;
use Controlador\TablaReferenciaAdminController;
use Controlador\TablaReferenciaController;
use Controlador\UsuarioController;
use Nucleo\Router;

/**
 * Definición de rutas de la aplicación. Se mantiene separada del front
 * controller para que public/index.php quede reducido al arranque.
 */
return function (Router $router): void {
    // Sprint "Rediseño institucional del login...": la pantalla de
    // bienvenida intermedia (con el botón "Iniciar sesión") se eliminó —
    // la raíz del sitio ahora entrega directamente el login, reutilizando
    // el mismo controlador/método que ya decidía correctamente si redirigir
    // a /dashboard cuando ya hay sesión activa.
    $router->get('/', [AuthController::class, 'showLogin']);

    $router->get('/login', [AuthController::class, 'showLogin']);
    $router->post('/login', [AuthController::class, 'login']);
    $router->post('/logout', [AuthController::class, 'logout']);

    // Recuperación de contraseña (Funcionalidad C del sprint "Rediseño
    // institucional del login..."): ver docblock de PasswordResetService.
    $router->get('/login/recuperar', [AuthController::class, 'recuperarForm']);
    $router->post('/login/recuperar', [AuthController::class, 'recuperarEnviar']);
    $router->get('/login/restablecer', [AuthController::class, 'restablecerForm']);
    $router->post('/login/restablecer', [AuthController::class, 'restablecerGuardar']);

    // Registro público con aprobación (Sprint "Consolidación de gestión
    // de usuarios"): únicas rutas de administración de cuentas
    // accesibles SIN sesión, porque quien solicita todavía no tiene una.
    $router->get('/registro', [SolicitudRegistroController::class, 'crear']);
    $router->post('/registro', [SolicitudRegistroController::class, 'store']);

    $router->get('/dashboard', [DashboardController::class, 'index']);

    // Manuales: descarga directa, sin permisos administrativos
    // adicionales — ver docblock de ManualController. La administración
    // (cargar/reemplazar) vive aparte, bajo /admin/manuales.
    $router->get('/manuales/prevalidador', [ManualController::class, 'descargarPrevalidador']);
    $router->get('/manuales/validacion/descargar', [ManualController::class, 'descargarValidacion']);
    $router->get('/manuales/conceptos/descargar', [ManualController::class, 'descargarConceptos']);

    // Normatividad (Ajuste 5, sprint correctivo "Ajustes funcionales..."):
    // mismo patrón exacto que los 2 manuales de arriba.
    $router->get('/normatividad/resolucion-1/descargar', [ManualController::class, 'descargarResolucion1']);
    $router->get('/normatividad/resolucion-2/descargar', [ManualController::class, 'descargarResolucion2']);
    $router->get('/normatividad/resolucion-3/descargar', [ManualController::class, 'descargarResolucion3']);

    // Administración — Manuales SNIES (sprint "Gestión administrativa de
    // los dos manuales SNIES"): cargar/reemplazar, gated por
    // 'configuraciones.ver'/'configuraciones.gestionar' — ver docblock de
    // ManualAdminController.
    $router->get('/admin/manuales', [ManualAdminController::class, 'index']);
    $router->post('/admin/manuales/{tipo}/subir', [ManualAdminController::class, 'subir']);
    // Fase 3 (sprint "Tablas de referencia..."): nombre visible editable,
    // hoy solo para las 3 Resoluciones — ver DocumentoAyudaService::esNombreEditable().
    $router->post('/admin/manuales/{tipo}/renombrar', [ManualAdminController::class, 'renombrar']);

    // Tablas de referencia (Fase 2, mismo sprint): descarga pública por
    // id (número variable de documentos, a diferencia de los manuales/
    // Resoluciones de slot fijo) y administración separada, mismo
    // patrón Manual/ManualAdmin.
    $router->get('/tablas-referencia/{id}/descargar', [TablaReferenciaController::class, 'descargar']);
    $router->get('/admin/tablas-referencia', [TablaReferenciaAdminController::class, 'index']);
    $router->post('/admin/tablas-referencia/crear', [TablaReferenciaAdminController::class, 'crear']);
    $router->post('/admin/tablas-referencia/{id}/renombrar', [TablaReferenciaAdminController::class, 'renombrar']);
    $router->post('/admin/tablas-referencia/{id}/reemplazar', [TablaReferenciaAdminController::class, 'reemplazar']);
    $router->post('/admin/tablas-referencia/{id}/eliminar', [TablaReferenciaAdminController::class, 'eliminar']);

    // Fase 5 (mismo sprint): única acción administrativa de escritura
    // sobre el punto de corte del progreso — ver docblock de
    // DashboardAdminController.
    $router->post('/admin/dashboard/reiniciar-progreso', [DashboardAdminController::class, 'reiniciarProgreso']);

    // Espacio de trabajo por módulo (Sprint 4P) — uso operativo del día a
    // día, distinto de /modulos y /admin/plantillas (administración).
    $router->get('/mis-modulos', [MiModuloController::class, 'index']);
    $router->get('/mis-modulos/{id}', [MiModuloController::class, 'mostrar']);
    $router->get('/mis-modulos/{id}/plantillas', [MiModuloController::class, 'plantillas']);
    $router->get('/mis-modulos/{id}/cargar', [MiModuloController::class, 'cargarForm']);
    $router->post('/mis-modulos/{id}/cargar', [MiModuloController::class, 'cargar']);
    $router->get('/mis-modulos/{id}/cargas', [MiModuloController::class, 'cargas']);

    // Catálogo de plantillas (agregado, de solo lectura + enlaces de gestión)
    $router->get('/admin/plantillas', [PlantillaCatalogoController::class, 'admin']);
    $router->get('/plantillas', [PlantillaCatalogoController::class, 'publico']);

    // Módulos
    $router->get('/modulos', [ModuloController::class, 'index']);
    $router->get('/modulos/crear', [ModuloController::class, 'create']);
    $router->post('/modulos', [ModuloController::class, 'store']);
    $router->get('/modulos/{id}/editar', [ModuloController::class, 'edit']);
    $router->post('/modulos/{id}', [ModuloController::class, 'update']);
    $router->post('/modulos/{id}/estado', [ModuloController::class, 'toggleActivo']);
    $router->get('/modulos/{id}/usuarios', [ModuloController::class, 'usuarios']);
    $router->post('/modulos/{id}/usuarios', [ModuloController::class, 'asignarUsuarios']);

    // Plantillas
    $router->get('/modulos/{modulo}/plantillas', [PlantillaController::class, 'indexByModulo']);
    $router->get('/plantillas/crear', [PlantillaController::class, 'create']);
    $router->post('/plantillas', [PlantillaController::class, 'store']);
    $router->get('/plantillas/{id}/editar', [PlantillaController::class, 'edit']);
    $router->post('/plantillas/{id}', [PlantillaController::class, 'update']);
    $router->post('/plantillas/{id}/estado', [PlantillaController::class, 'toggleActivo']);

    // Versiones de plantilla
    $router->get('/plantillas/{id}/versiones', [PlantillaVersionController::class, 'indexByPlantilla']);
    $router->get('/plantillas/{id}/versiones/crear', [PlantillaVersionController::class, 'create']);
    $router->post('/plantillas/{id}/versiones', [PlantillaVersionController::class, 'store']);
    $router->get('/plantillas/versiones/{id}/editar', [PlantillaVersionController::class, 'edit']);
    $router->post('/plantillas/versiones/{id}', [PlantillaVersionController::class, 'update']);
    $router->post('/plantillas/versiones/{id}/estado', [PlantillaVersionController::class, 'toggleActivo']);
    $router->get('/plantillas/versiones/{id}/descargar', [PlantillaVersionController::class, 'download']);
    $router->post('/plantillas/versiones/{id}/eliminar', [PlantillaVersionController::class, 'destroy']);

    // Cargas
    $router->get('/cargas', [CargaController::class, 'index']);
    $router->get('/cargas/todas', [CargaController::class, 'todas']);
    $router->get('/cargas/crear', [CargaController::class, 'create']);
    $router->post('/cargas', [CargaController::class, 'store']);
    $router->get('/cargas/{id}/descargar', [CargaController::class, 'download']);

    // Prevalidación
    $router->post('/cargas/{id}/prevalidar', [PrevalidacionController::class, 'ejecutar']);
    $router->get('/cargas/{id}/prevalidacion', [PrevalidacionController::class, 'verResultado']);
    $router->get('/cargas/{id}/prevalidaciones', [PrevalidacionController::class, 'historial']);
    $router->get('/cargas/{id}/prevalidaciones/{prevalidacionId}', [PrevalidacionController::class, 'verResultado']);
    $router->get('/cargas/{id}/prevalidacion/descargar', [PrevalidacionController::class, 'descargarAnotado']);
    $router->get('/cargas/{id}/prevalidaciones/{prevalidacionId}/descargar', [PrevalidacionController::class, 'descargarAnotado']);

    // Administración — Usuarios
    $router->get('/admin/usuarios', [UsuarioController::class, 'index']);
    $router->get('/admin/usuarios/crear', [UsuarioController::class, 'create']);
    $router->post('/admin/usuarios', [UsuarioController::class, 'store']);
    $router->get('/admin/usuarios/{id}/editar', [UsuarioController::class, 'edit']);
    $router->post('/admin/usuarios/{id}', [UsuarioController::class, 'update']);
    $router->post('/admin/usuarios/{id}/activar', [UsuarioController::class, 'activar']);
    $router->post('/admin/usuarios/{id}/desactivar', [UsuarioController::class, 'desactivar']);
    $router->post('/admin/usuarios/{id}/restablecer-password', [UsuarioController::class, 'restablecerPassword']);
    $router->post('/admin/usuarios/{id}/modulos', [UsuarioController::class, 'sincronizarModulos']);
    $router->post('/admin/usuarios/{id}/eliminar', [UsuarioController::class, 'eliminar']);

    // Administración — Solicitudes de registro
    $router->get('/admin/solicitudes-registro', [SolicitudRegistroController::class, 'index']);
    $router->post('/admin/solicitudes-registro/{id}/aprobar', [SolicitudRegistroController::class, 'aprobar']);
    $router->post('/admin/solicitudes-registro/{id}/rechazar', [SolicitudRegistroController::class, 'rechazar']);

    // Impersonación (Sprint "Gestión integral de usuarios..."): solo el
    // rol admin puede iniciarla; finalizarla está disponible para
    // cualquier sesión autenticada porque, durante la impersonación, la
    // sesión activa ES la del usuario objetivo (ver ImpersonacionController).
    $router->post('/admin/usuarios/{id}/impersonar', [ImpersonacionController::class, 'iniciar']);
    $router->post('/impersonacion/finalizar', [ImpersonacionController::class, 'finalizar']);

    // Administración — Roles y permisos
    $router->get('/admin/roles', [RolController::class, 'index']);
    $router->get('/admin/roles/crear', [RolController::class, 'create']);
    $router->post('/admin/roles', [RolController::class, 'store']);
    $router->get('/admin/roles/{id}/editar', [RolController::class, 'edit']);
    $router->post('/admin/roles/{id}', [RolController::class, 'update']);

    // Administración — Instituciones
    $router->get('/admin/instituciones', [InstitucionController::class, 'index']);
    $router->get('/admin/instituciones/crear', [InstitucionController::class, 'create']);
    $router->post('/admin/instituciones', [InstitucionController::class, 'store']);
    $router->get('/admin/instituciones/{id}/editar', [InstitucionController::class, 'edit']);
    $router->post('/admin/instituciones/{id}', [InstitucionController::class, 'update']);
    $router->post('/admin/instituciones/{id}/estado', [InstitucionController::class, 'toggleActivo']);

    // Administración — Dependencias
    $router->get('/admin/dependencias', [DependenciaController::class, 'index']);
    $router->get('/admin/dependencias/crear', [DependenciaController::class, 'create']);
    $router->post('/admin/dependencias', [DependenciaController::class, 'store']);
    $router->get('/admin/dependencias/{id}/editar', [DependenciaController::class, 'edit']);
    $router->post('/admin/dependencias/{id}', [DependenciaController::class, 'update']);
    $router->post('/admin/dependencias/{id}/estado', [DependenciaController::class, 'toggleActivo']);

    // Administración — Periodos
    $router->get('/admin/periodos', [PeriodoController::class, 'index']);
    $router->get('/admin/periodos/crear', [PeriodoController::class, 'create']);
    $router->post('/admin/periodos', [PeriodoController::class, 'store']);
    $router->get('/admin/periodos/{id}/editar', [PeriodoController::class, 'edit']);
    $router->post('/admin/periodos/{id}', [PeriodoController::class, 'update']);
    $router->post('/admin/periodos/{id}/estado', [PeriodoController::class, 'toggleActivo']);

    // Administración — Configuración general
    $router->get('/admin/configuracion', [ConfiguracionController::class, 'index']);
    $router->get('/admin/configuracion/crear', [ConfiguracionController::class, 'create']);
    $router->post('/admin/configuracion', [ConfiguracionController::class, 'store']);
    $router->post('/admin/configuracion/horario', [ConfiguracionController::class, 'horarioActualizar']);
    $router->get('/admin/configuracion/{id}/editar', [ConfiguracionController::class, 'edit']);
    $router->post('/admin/configuracion/{id}', [ConfiguracionController::class, 'update']);

    // Administración — Actividad
    $router->get('/admin/actividad', [ActividadController::class, 'index']);

    // Mensajería
    $router->get('/mensajeria', [MensajeController::class, 'recibidos']);
    $router->get('/mensajeria/enviados', [MensajeController::class, 'enviados']);
    $router->get('/mensajeria/crear', [MensajeController::class, 'create']);
    $router->post('/mensajeria', [MensajeController::class, 'store']);
    $router->get('/mensajeria/{id}', [MensajeController::class, 'show']);

    // Mi perfil
    $router->get('/perfil', [PerfilController::class, 'mostrar']);
    $router->post('/perfil/password', [PerfilController::class, 'actualizarPassword']);

    // Participantes (sprint "...acceso universal a participantes"):
    // consulta/creación/actualización directa del maestro — accesible para
    // cualquier usuario autenticado con el permiso 'participantes.ver'/
    // 'participantes.gestionar', asignado a todos los roles existentes.
    $router->get('/participantes', [ParticipanteController::class, 'index']);
    // Fase 5 (sprint "Preparación de rama PRUEBA..."): descarga de solo
    // lectura del maestro completo — ruta exacta, nunca colisiona con el
    // patrón dinámico {id}/editar de abajo (ver Nucleo\Router::addRoute()).
    $router->get('/participantes/maestro/descargar', [ParticipanteController::class, 'descargarMaestro']);
    $router->get('/participantes/crear', [ParticipanteController::class, 'create']);
    $router->post('/participantes', [ParticipanteController::class, 'store']);
    $router->get('/participantes/{id}/editar', [ParticipanteController::class, 'edit']);
    $router->post('/participantes/{id}', [ParticipanteController::class, 'update']);
};
