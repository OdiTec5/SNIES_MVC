<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\CargaService;
use Servicio\FileStorageService;
use Servicio\HorarioService;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\PruebaLoggerService;

/**
 * Espacio de trabajo por módulo (Sprint 4P): a diferencia de
 * `ModuloController`/`PlantillaController` (administración, gated por
 * `modulos.gestionar`/`plantillas.gestionar`), este controlador es el uso
 * OPERATIVO del día a día — consultar las plantillas oficiales de un
 * módulo, cargar un archivo diligenciado, y ver el historial compartido
 * de ese módulo.
 *
 * El acceso a un módulo concreto se decide con
 * `AuthorizationService::estaAutorizadoParaModulo()` (tabla
 * `usuario_modulo`, Sprint 4P) — SIEMPRE además de, nunca en vez de, el
 * permiso global correspondiente (`cargas.ver`, `cargas.crear`,
 * `plantillas.ver`) que ya exige cada acción equivalente en el resto del
 * proyecto. Un administrador (rol `admin`) está autorizado para
 * cualquier módulo automáticamente — mismo patrón que el resto del
 * proyecto (horario, acceso a cargas ajenas, etc.).
 */
class MiModuloController extends Controller
{
    public function index(): void
    {
        require_permission('cargas.ver');

        $user = (new AuthService())->user();
        $authz = new AuthorizationService();
        $esAdmin = $authz->hasRole((int) $user['id'], 'admin');

        $pdo = Database::getConnection();

        if ($esAdmin) {
            $modulos = $pdo->query(
                'SELECT id, nombre, descripcion, icono, activo FROM modulos WHERE activo = 1 ORDER BY orden ASC, nombre ASC'
            )->fetchAll();
        } else {
            $idsAutorizados = $authz->modulosAutorizados((int) $user['id']);

            if ($idsAutorizados === []) {
                $modulos = [];
            } else {
                $marcadores = implode(',', array_fill(0, count($idsAutorizados), '?'));
                $stmt = $pdo->prepare(
                    "SELECT id, nombre, descripcion, icono, activo FROM modulos
                     WHERE activo = 1 AND id IN ({$marcadores}) ORDER BY orden ASC, nombre ASC"
                );
                $stmt->execute($idsAutorizados);
                $modulos = $stmt->fetchAll();
            }
        }

        $this->view('mi_modulo.index', ['modulos' => $modulos]);
    }

    /**
     * Sprint "Simplificación de plantillas...": la pantalla intermedia de
     * estadísticas + 3 botones genéricos (resumen.php, ya eliminada) se
     * retira — entrar a un módulo lleva DIRECTAMENTE a las tarjetas de sus
     * plantillas oficiales, que ahora incluyen sus propias acciones de
     * carga/historial por plantilla. `mostrar()` delega en `plantillas()`
     * en vez de duplicar su consulta — misma ruta/permiso de siempre
     * (`/mis-modulos/{id}`), solo cambia qué vista renderiza.
     */
    public function mostrar(string $id): void
    {
        $this->plantillas($id);
    }

    public function plantillas(string $id): void
    {
        require_permission('plantillas.ver');

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $stmt = Database::getConnection()->prepare(
            'SELECT p.id, p.nombre, p.slug, p.descripcion, p.activa,
                    v.id AS version_activa_id, v.version AS version_activa,
                    v.archivo_path AS version_activa_archivo
             FROM plantillas p
             LEFT JOIN plantilla_versiones v ON v.plantilla_id = p.id AND v.activa = 1
             WHERE p.modulo_id = :modulo_id AND p.activa = 1
             ORDER BY p.nombre ASC'
        );
        $stmt->execute(['modulo_id' => $modulo['id']]);
        $plantillas = $stmt->fetchAll();

        // Ajuste 4 (sprint correctivo "Ajustes funcionales..."): dentro de
        // un módulo por lo demás compartido, una plantilla puede estar
        // restringida a una dependencia concreta (p. ej. "Empresas de la
        // IES" solo para Admisiones) — se quita la tarjeta del listado
        // para quien no califica, sin ocultar el módulo ni las demás
        // plantillas. Mismo mecanismo centralizado que protege el resto
        // de los puntos de acceso (descarga, carga, prevalidación).
        $authz = new AuthorizationService();
        $userId = (int) (new AuthService())->user()['id'];
        $plantillas = array_values(array_filter(
            $plantillas,
            static fn (array $p): bool => $authz->estaAutorizadoParaPlantilla($userId, (int) $p['id'])
        ));

        // Mismo indicador y mismo mecanismo real que
        // PlantillaController::indexByModulo() (Sprint 4O/4P.2, actualizado
        // en la tarea "Completar la preparación de las 52 plantillas"): se
        // reutiliza DefinicionesPorPlantilla::paraSlug() (pura, sin E/S) solo
        // para distinguir "curada" de "no curada" en el listado — la
        // validación general real que SÍ puede ejecutarse sobre una
        // plantilla no curada (ver AutoDefinicionService) se resuelve en
        // PrevalidacionController::ejecutar(), nunca aquí.
        //
        // Sprint "Corrección de estado visual de validación transversal":
        // el indicador de "Participantes" ya NO se infiere de
        // `paraSlug() !== null` — se usa
        // `DefinicionesPorPlantilla::tieneValidacionTransversalActiva()`
        // (misma fuente de verdad que `PlantillaController`, también pura
        // y sin E/S), que refleja el estado real tras el saneador.
        foreach ($plantillas as &$plantilla) {
            $plantilla['tiene_archivo_activo'] = $plantilla['version_activa_id'] !== null && $plantilla['version_activa_archivo'] !== null;
            $plantilla['tiene_validacion_transversal_activa'] = DefinicionesPorPlantilla::tieneValidacionTransversalActiva($plantilla['slug'], $plantilla['nombre']);
        }
        unset($plantilla);

        $this->view('mi_modulo.plantillas', [
            'modulo' => $modulo,
            'plantillas' => $plantillas,
        ]);
    }

    public function cargarForm(string $id): void
    {
        require_permission('cargas.crear');

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $usuario = $this->usuarioActual();

        if ($usuario['institucion_id'] === null || $usuario['dependencia_id'] === null) {
            $this->view('cargas.sin_institucion', []);

            return;
        }

        if ($this->fueraDeHorario((int) $usuario['id'])) {
            $this->view('cargas.fuera_de_horario', ['horario' => (new HorarioService())->obtener()]);

            return;
        }

        $cargaService = new CargaService();

        // Sprint "Simplificación de plantillas...": cuando el formulario se
        // abre desde la acción "Cargar archivo" de UNA tarjeta concreta
        // (?plantilla_id=), el <select> de plantilla/versión se acota a esa
        // plantilla — nunca a las demás del mismo módulo. Un plantilla_id
        // inválido o de otro módulo se ignora en silencio y se cae de
        // vuelta al formulario general del módulo (mismo comportamiento de
        // siempre), nunca se bloquea la carga por eso.
        [$plantilla, $versiones] = $this->resolverPlantillaFiltro($_GET['plantilla_id'] ?? null, $modulo['id'], (int) $usuario['id'], $cargaService);

        // Sin ?plantilla_id= (enlace general "Cargar archivo"), resolverPlantillaFiltro()
        // devuelve [] a propósito — aquí se completa con TODAS las versiones
        // disponibles del módulo, igual que ya hace cargar() en su
        // re-render de errores. Antes de este fix, el formulario general
        // quedaba siempre vacío aunque el módulo sí tuviera plantillas con
        // versión activa.
        //
        // Ajuste 4 (sprint correctivo "Ajustes funcionales..."): esta
        // lista general también se filtra por plantilla autorizada —
        // nunca debe ofrecer en el <select> una plantilla restringida a
        // otra dependencia, aunque pertenezca a este módulo compartido.
        if ($plantilla === null) {
            $versiones = $this->filtrarVersionesAutorizadas(
                $cargaService->versionesDisponiblesPorModulo($modulo['id']),
                (int) $usuario['id']
            );
        }

        $valores = [];

        if ($plantilla !== null && count($versiones) === 1) {
            $valores['plantilla_version_id'] = (string) $versiones[0]['id'];
        }

        $this->view('mi_modulo.cargar', [
            'modulo' => $modulo,
            'plantillaFiltro' => $plantilla,
            'versiones' => $versiones,
            'periodos' => $cargaService->periodosActivos(),
            'dependencias' => $cargaService->dependenciasDeInstitucion((int) $usuario['institucion_id']),
            'dependenciaUsuario' => (int) $usuario['dependencia_id'],
            'valores' => $valores,
            'errores' => [],
        ]);
    }

    public function cargar(string $id): void
    {
        require_permission('cargas.crear');
        $this->verifyCsrfOrFail();

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $usuario = $this->usuarioActual();

        if ($usuario['institucion_id'] === null || $usuario['dependencia_id'] === null) {
            $this->view('cargas.sin_institucion', []);

            return;
        }

        if ($this->fueraDeHorario((int) $usuario['id'])) {
            $this->view('cargas.fuera_de_horario', ['horario' => (new HorarioService())->obtener()]);

            return;
        }

        $cargaService = new CargaService();

        $authz = new AuthorizationService();
        [$plantillaFiltro, $versionesFiltro] = $this->resolverPlantillaFiltro($_POST['plantilla_id'] ?? null, $modulo['id'], (int) $usuario['id'], $cargaService);

        $errores = [];
        $plantillaVersionId = (int) ($_POST['plantilla_version_id'] ?? 0);
        $periodoId = (int) ($_POST['periodo_id'] ?? 0);
        $dependenciaId = (int) ($_POST['dependencia_id'] ?? 0);

        // Exige además que la versión pertenezca a ESTE módulo — evita que
        // alguien envíe, manipulando el formulario, el ID de una versión
        // de otro módulo (Sprint 4P, independencia entre módulos).
        $versionValida = $cargaService->buscarVersionDisponibleEnModulo($plantillaVersionId, $modulo['id']);

        if ($versionValida === null) {
            $errores['plantilla_version_id'] = 'Seleccione una plantilla y versión válidas de este módulo.';
        } elseif (!$authz->estaAutorizadoParaPlantilla((int) $usuario['id'], (int) $versionValida['plantilla_id'])) {
            // Ajuste 4 (sprint correctivo "Ajustes funcionales..."): la
            // versión pertenece al módulo, pero la plantilla concreta
            // está restringida a otra dependencia (p. ej. "Empresas de la
            // IES" para quien no es de Admisiones) — mismo mensaje
            // genérico que el caso anterior, nunca se revela por qué.
            $errores['plantilla_version_id'] = 'Seleccione una plantilla y versión válidas de este módulo.';
        }

        if ($cargaService->buscarPeriodoActivo($periodoId) === null) {
            $errores['periodo_id'] = 'Seleccione un período válido.';
        }

        if (!$cargaService->dependenciaPerteneceAInstitucion($dependenciaId, (int) $usuario['institucion_id'])) {
            $errores['dependencia_id'] = 'Seleccione una dependencia válida de su institución.';
        }

        $storage = new FileStorageService(storage_path('uploads'));
        $archivoMeta = null;

        if ($errores === []) {
            try {
                $archivoMeta = $storage->store($_FILES['archivo'] ?? []);
            } catch (\RuntimeException $e) {
                $errores['archivo'] = $e->getMessage();
            }
        }

        if ($errores !== []) {
            if ($archivoMeta !== null) {
                $storage->delete($archivoMeta['archivo_path']);
            }

            $this->view('mi_modulo.cargar', [
                'modulo' => $modulo,
                'plantillaFiltro' => $plantillaFiltro,
                'versiones' => $versionesFiltro !== []
                    ? $versionesFiltro
                    : $this->filtrarVersionesAutorizadas($cargaService->versionesDisponiblesPorModulo($modulo['id']), (int) $usuario['id']),
                'periodos' => $cargaService->periodosActivos(),
                'dependencias' => $cargaService->dependenciasDeInstitucion((int) $usuario['institucion_id']),
                'dependenciaUsuario' => (int) $usuario['dependencia_id'],
                'valores' => $_POST,
                'errores' => $errores,
            ]);

            return;
        }

        $estadoPendiente = $cargaService->buscarEstadoPorNombre('Pendiente');

        if ($estadoPendiente === null) {
            $storage->delete($archivoMeta['archivo_path']);
            http_response_code(500);
            echo 'El catálogo de estados no está configurado (falta "Pendiente").';

            return;
        }

        $cargaId = $cargaService->crear([
            'plantilla_version_id' => $plantillaVersionId,
            'periodo_id' => $periodoId,
            'user_id' => $usuario['id'],
            'institucion_id' => $usuario['institucion_id'],
            'dependencia_id' => $dependenciaId,
            'estado_id' => $estadoPendiente['id'],
            'nombre_archivo_original' => $archivoMeta['nombre_archivo_original'],
            'archivo_path' => $archivoMeta['archivo_path'],
            'mime_type' => $archivoMeta['mime_type'],
            'tamano_bytes' => $archivoMeta['tamano_bytes'],
            'hash' => $archivoMeta['hash'],
        ]);

        ActivityLogger::log((int) $usuario['id'], 'carga_creada', 'cargas', $cargaId);
        PruebaLoggerService::info('cargas', 'carga.creada', [
            'carga_id' => $cargaId,
            'usuario_id' => (int) $usuario['id'],
            'modulo_id' => (int) $modulo['id'],
            'plantilla_version_id' => $plantillaVersionId,
        ]);

        $destino = '/mis-modulos/' . $modulo['id'] . '/cargas';
        redirect($plantillaFiltro !== null ? $destino . '?plantilla_id=' . $plantillaFiltro['id'] : $destino);
    }

    public function cargas(string $id): void
    {
        require_permission('cargas.ver');

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $cargaService = new CargaService();

        // Igual criterio que cargarForm(): ?plantilla_id= acota el
        // historial a UNA tarjeta concreta; inválido, de otro módulo, o
        // (Ajuste 4) restringido a otra dependencia, se ignora y se cae
        // de vuelta al historial completo del módulo.
        $userId = (int) (new AuthService())->user()['id'];
        [$plantilla, ] = $this->resolverPlantillaFiltro($_GET['plantilla_id'] ?? null, $modulo['id'], $userId, $cargaService);

        // Sprint de seguridad "...", fase correctiva (IDOR de metadatos):
        // el historial COMPARTIDO (porModulo()/porPlantilla()) se acota
        // SIEMPRE a la institución del usuario actual — el acceso
        // universal a un módulo como "participante" (su MAESTRO
        // compartido, ver ParticipanteController) nunca debe traducirse
        // en ver el historial de cargas DILIGENCIADAS de otra
        // institución, ni siquiera como fila sin enlace. El administrador
        // (único rol que ya tenía, antes de este sprint, acceso a "todas
        // las cargas" vía CargaController::todas()) sigue viendo las de
        // cualquier institución, pasando explícitamente `null`.
        $authz = new AuthorizationService();
        $esAdmin = $authz->hasRole($userId, 'admin');
        $institucionFiltro = $esAdmin ? null : (int) ($this->usuarioActual()['institucion_id'] ?? 0);

        // Ajuste 4: el historial COMPARTIDO de todo el módulo
        // (porModulo(), caso sin filtro) puede incluir cargas de una
        // plantilla restringida a otra dependencia (p. ej. "Empresas de
        // la IES") — se filtran igual que las tarjetas del listado. El
        // caso YA acotado a una plantilla (porPlantilla()) es seguro por
        // construcción: resolverPlantillaFiltro() ya habría devuelto
        // null si esta plantilla no estuviera autorizada.
        $cargas = $plantilla !== null
            ? $cargaService->porPlantilla($plantilla['id'], $institucionFiltro)
            : array_values(array_filter(
                $cargaService->porModulo($modulo['id'], $institucionFiltro),
                static fn (array $c): bool => $authz->estaAutorizadoParaPlantilla($userId, (int) $c['plantilla_id'])
            ));

        $this->view('mi_modulo.cargas', [
            'modulo' => $modulo,
            'plantillaFiltro' => $plantilla,
            'cargas' => $cargas,
        ]);
    }

    /**
     * Resuelve de forma segura el parámetro opcional plantilla_id (GET o
     * POST, según la acción) contra el módulo ya autorizado: nunca confía
     * en el valor crudo. Un valor ausente, no numérico, de una plantilla
     * que no pertenece a este módulo, o (Ajuste 4, sprint correctivo
     * "Ajustes funcionales...") de una plantilla restringida a otra
     * dependencia que este usuario no cumple, se trata igual — "sin
     * filtro" — en vez de bloquear la pantalla.
     *
     * @return array{0: ?array<string,mixed>, 1: list<array<string,mixed>>}
     */
    private function resolverPlantillaFiltro(mixed $plantillaIdCrudo, int $moduloId, int $userId, CargaService $cargaService): array
    {
        $plantillaId = $plantillaIdCrudo === null || $plantillaIdCrudo === '' ? null : (int) $plantillaIdCrudo;

        if ($plantillaId === null) {
            return [null, []];
        }

        $plantilla = $this->plantillaDelModulo($plantillaId, $moduloId);

        if ($plantilla === null) {
            return [null, []];
        }

        if (!(new AuthorizationService())->estaAutorizadoParaPlantilla($userId, $plantillaId)) {
            return [null, []];
        }

        return [$plantilla, $cargaService->versionesDisponiblesPorPlantilla($plantillaId)];
    }

    /**
     * Quita, de una lista de versiones (que ya trae `plantilla_id`, ver
     * CargaService), las que pertenezcan a una plantilla restringida que
     * este usuario no cumple (Ajuste 4) — usado en los dos puntos donde
     * se ofrece la lista COMPLETA del módulo (sin plantilla_id= en la
     * URL), nunca en la lista ya acotada a una sola plantilla (esa ya se
     * protege en resolverPlantillaFiltro()).
     *
     * @param list<array<string,mixed>> $versiones
     * @return list<array<string,mixed>>
     */
    private function filtrarVersionesAutorizadas(array $versiones, int $userId): array
    {
        $authz = new AuthorizationService();

        return array_values(array_filter(
            $versiones,
            static fn (array $v): bool => $authz->estaAutorizadoParaPlantilla($userId, (int) $v['plantilla_id'])
        ));
    }

    /**
     * @return array<string,mixed>|null
     */
    private function plantillaDelModulo(int $plantillaId, int $moduloId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, nombre FROM plantillas WHERE id = :id AND modulo_id = :modulo_id'
        );
        $stmt->execute(['id' => $plantillaId, 'modulo_id' => $moduloId]);
        $plantilla = $stmt->fetch();

        return $plantilla === false ? null : $plantilla;
    }

    /**
     * Resuelve el módulo y comprueba, en el SERVIDOR, que el usuario
     * actual está autorizado para él — nunca solo ocultando el enlace en
     * la vista. Si no existe o no está autorizado, ya responde 404/403 y
     * devuelve null para que el método que llama simplemente retorne.
     */
    private function moduloAutorizado(int $moduloId): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM modulos WHERE id = :id');
        $stmt->execute(['id' => $moduloId]);
        $modulo = $stmt->fetch();

        if ($modulo === false) {
            http_response_code(404);
            echo 'Módulo no encontrado.';

            return null;
        }

        $user = (new AuthService())->user();

        if (!(new AuthorizationService())->estaAutorizadoParaModulo((int) $user['id'], $moduloId)) {
            http_response_code(403);
            echo 'No tiene autorización para este módulo.';

            return null;
        }

        return $modulo;
    }

    /**
     * true si el usuario NO es admin y la hora actual está fuera del
     * horario configurado — mismo criterio que CargaController.
     */
    private function fueraDeHorario(int $userId): bool
    {
        if ((new AuthorizationService())->hasRole($userId, 'admin')) {
            return false;
        }

        return !(new HorarioService())->dentroDeHorario();
    }

    /**
     * @return array<string,mixed>
     */
    private function usuarioActual(): array
    {
        $user = (new AuthService())->user();

        $stmt = Database::getConnection()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $user['id']]);

        return $stmt->fetch();
    }
}
