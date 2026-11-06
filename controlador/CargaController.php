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
use Servicio\PruebaLoggerService;

class CargaController extends Controller
{
    public function index(): void
    {
        require_permission('cargas.ver');

        $user = (new AuthService())->user();
        $cargas = (new CargaService())->paraUsuario((int) $user['id']);
        $esAdmin = (new AuthorizationService())->hasRole((int) $user['id'], 'admin');

        $this->view('cargas.index', ['cargas' => $cargas, 'modo' => 'propias', 'esAdmin' => $esAdmin]);
    }

    /**
     * Vista exclusiva del administrador (estrella): cargas de todos los
     * usuarios, no solo las propias. Cada usuario normal siempre ve
     * únicamente lo que él mismo está trabajando (index()).
     */
    public function todas(): void
    {
        require_permission('cargas.ver');

        $user = (new AuthService())->user();

        if (!(new AuthorizationService())->hasRole((int) $user['id'], 'admin')) {
            http_response_code(403);
            echo 'Solo el administrador puede ver las cargas de todos los usuarios.';

            return;
        }

        $cargas = (new CargaService())->paraTodos();

        $this->view('cargas.index', ['cargas' => $cargas, 'modo' => 'todas', 'esAdmin' => true]);
    }

    public function create(): void
    {
        require_permission('cargas.crear');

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

        $this->view('cargas.form', [
            'versiones' => $this->versionesParaUsuario($cargaService, (int) $usuario['id']),
            'periodos' => $cargaService->periodosActivos(),
            'dependencias' => $cargaService->dependenciasDeInstitucion((int) $usuario['institucion_id']),
            'dependenciaUsuario' => (int) $usuario['dependencia_id'],
            'valores' => [],
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('cargas.crear');
        $this->verifyCsrfOrFail();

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
        $esAdmin = $authz->hasRole((int) $usuario['id'], 'admin');

        $errores = [];
        $plantillaVersionId = (int) ($_POST['plantilla_version_id'] ?? 0);
        $periodoId = (int) ($_POST['periodo_id'] ?? 0);
        $dependenciaId = (int) ($_POST['dependencia_id'] ?? 0);

        if ($cargaService->buscarVersionDisponible($plantillaVersionId) === null) {
            $errores['plantilla_version_id'] = 'Seleccione una plantilla y versión válidas.';
        } elseif (!$esAdmin) {
            // Sprint 4P.2: /cargas/crear no recibe el módulo explícitamente
            // (a diferencia de /mis-modulos/{id}/cargar) — se determina la
            // PLANTILLA a partir de la VERSIÓN ya validada en el servidor
            // (nunca del formulario) y se exige que el usuario esté
            // autorizado para ella (AuthorizationService::estaAutorizadoParaPlantilla(),
            // que ya exige el módulo Y, Ajuste 4, respeta cualquier
            // restricción por dependencia de la plantilla concreta, p. ej.
            // "Empresas de la IES"). No se confía en que el <select> del
            // formulario solo ofreciera opciones autorizadas: esta
            // comprobación se repite aquí aunque create() ya filtre la
            // lista, precisamente para que manipular el valor enviado no
            // sirva de nada.
            $plantillaId = $cargaService->plantillaDeVersion($plantillaVersionId);

            if ($plantillaId === null || !$authz->estaAutorizadoParaPlantilla((int) $usuario['id'], $plantillaId)) {
                $errores['plantilla_version_id'] = 'Seleccione una plantilla y versión válidas.';
            }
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

            $this->view('cargas.form', [
                'versiones' => $this->versionesParaUsuario($cargaService, (int) $usuario['id']),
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
            'plantilla_version_id' => $plantillaVersionId,
        ]);

        redirect('/cargas');
    }

    public function download(string $id): void
    {
        require_permission('cargas.descargar');

        $cargaId = (int) $id;
        $carga = (new CargaService())->encontrar($cargaId);

        if ($carga === null) {
            $this->notFound();

            return;
        }

        $user = (new AuthService())->user();

        if (!$this->puedeAcceder($carga, (int) $user['id'])) {
            http_response_code(403);
            echo 'No tiene permiso para descargar esta carga.';

            return;
        }

        $storage = new FileStorageService(storage_path('uploads'));

        if (!$storage->exists($carga['archivo_path'])) {
            http_response_code(404);
            echo 'El archivo de esta carga no está disponible.';

            return;
        }

        $absolutePath = $storage->absolutePath($carga['archivo_path']);

        ActivityLogger::log((int) $user['id'], 'carga_descargada', 'cargas', $cargaId);
        PruebaLoggerService::info('cargas', 'carga.descargada', [
            'carga_id' => $cargaId,
            'usuario_id' => (int) $user['id'],
        ]);

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . ($carga['mime_type'] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($absolutePath));
        header(
            'Content-Disposition: attachment; filename="'
            . $this->nombreDescargaSeguro((string) $carga['nombre_archivo_original']) . '"'
        );
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        readfile($absolutePath);
        exit;
    }

    /**
     * Versiones que /cargas/crear debe ofrecer en el <select> (Sprint
     * 4P.2): un administrador sigue viendo todas (mismo comportamiento de
     * siempre); un usuario ordinario solo ve las de los módulos que tiene
     * autorizados. Esto es solo la lista que se MUESTRA — la comprobación
     * real que impide guardar una carga no autorizada vive en store(), no
     * aquí, precisamente para no depender de que esta lista esté bien
     * filtrada.
     *
     * @return list<array<string,mixed>>
     */
    private function versionesParaUsuario(CargaService $cargaService, int $userId): array
    {
        $authz = new AuthorizationService();

        if ($authz->hasRole($userId, 'admin')) {
            return $cargaService->versionesDisponibles();
        }

        // Ajuste 4 (sprint correctivo "Ajustes funcionales..."): además de
        // acotar por módulos autorizados (ya existente), se quita
        // cualquier versión de una plantilla restringida a otra
        // dependencia (p. ej. "Empresas de la IES") — mismo mecanismo
        // centralizado que el resto de los puntos de acceso.
        $versiones = $cargaService->versionesDisponiblesEnModulos($authz->modulosAutorizados($userId));

        return array_values(array_filter(
            $versiones,
            static fn (array $v): bool => $authz->estaAutorizadoParaPlantilla($userId, (int) $v['plantilla_id'])
        ));
    }

    /**
     * true si el usuario NO es admin y la hora actual está fuera del
     * horario configurado (tarjeta "Reloj" en Configuración del sistema).
     * El administrador (estrella) puede ingresar información en cualquier
     * momento, incluso de forma extemporánea.
     */
    private function fueraDeHorario(int $userId): bool
    {
        if ((new AuthorizationService())->hasRole($userId, 'admin')) {
            return false;
        }

        return !(new HorarioService())->dentroDeHorario();
    }

    /**
     * Regla de acceso (Fase 5, ampliada en Sprint 4P, centralizada en el
     * sprint correctivo "Ajustes funcionales...", ajuste 4): delega en
     * `AuthorizationService::estaAutorizadoParaCarga()` — única fuente de
     * verdad compartida con `PrevalidacionController`, que además de
     * dueño/admin/módulo autorizado respeta cualquier restricción por
     * dependencia de la plantilla concreta de esa carga (p. ej. "Empresas
     * de la IES" solo para Admisiones).
     */
    private function puedeAcceder(array $carga, int $userId): bool
    {
        return (new AuthorizationService())->estaAutorizadoParaCarga($userId, $carga);
    }

    private function nombreDescargaSeguro(string $nombre): string
    {
        $nombre = basename($nombre);
        $seguro = preg_replace('/[^A-Za-z0-9._-]/', '_', $nombre);

        return $seguro !== null && $seguro !== '' ? $seguro : 'archivo.xlsx';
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

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Carga no encontrada.';
    }
}
