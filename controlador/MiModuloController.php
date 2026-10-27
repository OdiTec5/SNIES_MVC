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

    public function mostrar(string $id): void
    {
        require_permission('cargas.ver');

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $cargaService = new CargaService();
        $cargas = $cargaService->porModulo($modulo['id']);

        $this->view('mi_modulo.resumen', [
            'modulo' => $modulo,
            'totalPlantillas' => $this->contarPlantillasActivas($modulo['id']),
            'totalCargas' => count($cargas),
        ]);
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

        // Mismo indicador y mismo mecanismo real que
        // PlantillaController::indexByModulo() (Sprint 4O/4P.2, actualizado
        // en la tarea "Completar la preparación de las 52 plantillas"): se
        // reutiliza DefinicionesPorPlantilla::paraSlug() (pura, sin E/S) solo
        // para distinguir "curada" de "no curada" en el listado — la
        // validación general real que SÍ puede ejecutarse sobre una
        // plantilla no curada (ver AutoDefinicionService) se resuelve en
        // PrevalidacionController::ejecutar(), nunca aquí.
        foreach ($plantillas as &$plantilla) {
            $plantilla['tiene_archivo_activo'] = $plantilla['version_activa_id'] !== null && $plantilla['version_activa_archivo'] !== null;
            $plantilla['tiene_definicion_curada'] = DefinicionesPorPlantilla::paraSlug($plantilla['slug']) !== null;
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

        $this->view('mi_modulo.cargar', [
            'modulo' => $modulo,
            'versiones' => $cargaService->versionesDisponiblesPorModulo($modulo['id']),
            'periodos' => $cargaService->periodosActivos(),
            'dependencias' => $cargaService->dependenciasDeInstitucion((int) $usuario['institucion_id']),
            'dependenciaUsuario' => (int) $usuario['dependencia_id'],
            'valores' => [],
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

        $errores = [];
        $plantillaVersionId = (int) ($_POST['plantilla_version_id'] ?? 0);
        $periodoId = (int) ($_POST['periodo_id'] ?? 0);
        $dependenciaId = (int) ($_POST['dependencia_id'] ?? 0);

        // Exige además que la versión pertenezca a ESTE módulo — evita que
        // alguien envíe, manipulando el formulario, el ID de una versión
        // de otro módulo (Sprint 4P, independencia entre módulos).
        if ($cargaService->buscarVersionDisponibleEnModulo($plantillaVersionId, $modulo['id']) === null) {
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
                'versiones' => $cargaService->versionesDisponiblesPorModulo($modulo['id']),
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

        redirect('/mis-modulos/' . $modulo['id'] . '/cargas');
    }

    public function cargas(string $id): void
    {
        require_permission('cargas.ver');

        $modulo = $this->moduloAutorizado((int) $id);

        if ($modulo === null) {
            return;
        }

        $this->view('mi_modulo.cargas', [
            'modulo' => $modulo,
            'cargas' => (new CargaService())->porModulo($modulo['id']),
        ]);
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

    private function contarPlantillasActivas(int $moduloId): int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM plantillas WHERE modulo_id = :modulo_id AND activa = 1'
        );
        $stmt->execute(['modulo_id' => $moduloId]);

        return (int) $stmt->fetchColumn();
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
