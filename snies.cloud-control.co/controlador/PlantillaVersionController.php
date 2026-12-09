<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\FileStorageService;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\ExcelReadException;
use Servicio\Prevalidacion\Excel\ExcelReader;

class PlantillaVersionController extends Controller
{
    public function indexByPlantilla(string $plantillaId): void
    {
        require_permission('plantillas_versiones.ver');

        $plantilla = $this->buscarPlantilla((int) $plantillaId);

        if ($plantilla === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        $this->view('plantilla_versiones.index', [
            'plantilla' => $plantilla,
            'versiones' => $this->versionesDePlantilla((int) $plantilla['id']),
            'errorEliminacion' => null,
            // Sprint "Unificación del flujo de administración": aviso de
            // confirmación cuando se llega aquí justo después de crear la
            // plantilla (ver PlantillaController::store()) — puramente
            // informativo, no se persiste ni se repite en visitas futuras.
            'mensajeCreacion' => isset($_GET['creada'])
                ? 'Plantilla creada correctamente. Ya puede subir su archivo oficial.'
                : null,
        ]);
    }

    public function create(string $plantillaId): void
    {
        require_permission('plantillas_versiones.gestionar');

        $plantilla = $this->buscarPlantilla((int) $plantillaId);

        if ($plantilla === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        $this->view('plantilla_versiones.form', [
            'plantilla' => $plantilla,
            'version' => null,
            'errores' => [],
        ]);
    }

    public function store(string $plantillaId): void
    {
        require_permission('plantillas_versiones.gestionar');
        $this->verifyCsrfOrFail();

        $plantilla = $this->buscarPlantilla((int) $plantillaId);

        if ($plantilla === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        $errores = [];
        $versionTexto = trim((string) ($_POST['version'] ?? ''));
        $fechaPublicacion = trim((string) ($_POST['fecha_publicacion'] ?? ''));
        $notas = trim((string) ($_POST['notas'] ?? ''));
        $activa = isset($_POST['activa']) ? 1 : 0;

        if ($versionTexto === '' || mb_strlen($versionTexto) > 20) {
            $errores['version'] = 'La versión es obligatoria (máx. 20 caracteres).';
        }

        if ($fechaPublicacion !== '' && !$this->esFechaValida($fechaPublicacion)) {
            $errores['fecha_publicacion'] = 'La fecha de publicación no es válida.';
        }

        $storage = new FileStorageService();
        $archivoMeta = null;

        if ($errores === []) {
            try {
                $archivoMeta = $storage->store($_FILES['archivo'] ?? []);
            } catch (\RuntimeException $e) {
                $errores['archivo'] = $e->getMessage();
            }
        }

        if ($errores === [] && $archivoMeta !== null) {
            $duplicado = $this->buscarPorHash((int) $plantilla['id'], $archivoMeta['hash']);

            if ($duplicado !== null) {
                $storage->delete($archivoMeta['archivo_path']);
                $errores['archivo'] = 'Este archivo ya fue cargado como la versión "'
                    . $duplicado['version'] . '" de esta plantilla.';
            }
        }

        if ($errores === [] && $archivoMeta !== null) {
            $problema = $this->problemaDeArchivoOficial($archivoMeta['archivo_path'], $plantilla);

            if ($problema !== null) {
                $storage->delete($archivoMeta['archivo_path']);
                $errores['archivo'] = $problema;
            }
        }

        if ($errores !== []) {
            if ($archivoMeta !== null && !isset($errores['archivo'])) {
                $storage->delete($archivoMeta['archivo_path']);
            }

            $this->view('plantilla_versiones.form', [
                'plantilla' => $plantilla,
                'version' => $_POST,
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            // Coherencia: si la nueva versión nace activa, es la única
            // publicada — se desactivan las demás de esta plantilla.
            if ($activa === 1) {
                $pdo->prepare('UPDATE plantilla_versiones SET activa = 0 WHERE plantilla_id = :plantilla_id')
                    ->execute(['plantilla_id' => $plantilla['id']]);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO plantilla_versiones
                    (plantilla_id, version, nombre_archivo_original, archivo_path,
                     mime_type, tamano_bytes, hash, fecha_publicacion, activa, notas)
                 VALUES
                    (:plantilla_id, :version, :nombre_archivo_original, :archivo_path,
                     :mime_type, :tamano_bytes, :hash, :fecha_publicacion, :activa, :notas)'
            );
            $stmt->execute([
                'plantilla_id' => $plantilla['id'],
                'version' => $versionTexto,
                'nombre_archivo_original' => $archivoMeta['nombre_archivo_original'],
                'archivo_path' => $archivoMeta['archivo_path'],
                'mime_type' => $archivoMeta['mime_type'],
                'tamano_bytes' => $archivoMeta['tamano_bytes'],
                'hash' => $archivoMeta['hash'],
                'fecha_publicacion' => $fechaPublicacion === '' ? null : $fechaPublicacion,
                'activa' => $activa,
                'notas' => $notas === '' ? null : $notas,
            ]);

            $versionId = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            $storage->delete($archivoMeta['archivo_path']);

            if (Database::isDuplicateEntry($e)) {
                $this->view('plantilla_versiones.form', [
                    'plantilla' => $plantilla,
                    'version' => $_POST,
                    'errores' => ['version' => 'Ya existe esa versión para esta plantilla.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('template_version_create', $versionId);

        redirect('/plantillas/' . $plantilla['id'] . '/versiones');
    }

    public function edit(string $id): void
    {
        require_permission('plantillas_versiones.gestionar');

        $version = $this->buscar((int) $id);

        if ($version === null) {
            $this->notFound('Versión no encontrada.');

            return;
        }

        $this->view('plantilla_versiones.form', [
            'plantilla' => $this->buscarPlantilla((int) $version['plantilla_id']),
            'version' => $version,
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('plantillas_versiones.gestionar');
        $this->verifyCsrfOrFail();

        $versionId = (int) $id;
        $version = $this->buscar($versionId);

        if ($version === null) {
            $this->notFound('Versión no encontrada.');

            return;
        }

        $plantilla = $this->buscarPlantilla((int) $version['plantilla_id']);

        $errores = [];
        $fechaPublicacion = trim((string) ($_POST['fecha_publicacion'] ?? ''));
        $notas = trim((string) ($_POST['notas'] ?? ''));
        $activa = isset($_POST['activa']) ? 1 : 0;

        if ($fechaPublicacion !== '' && !$this->esFechaValida($fechaPublicacion)) {
            $errores['fecha_publicacion'] = 'La fecha de publicación no es válida.';
        }

        // INC-001: publicar (activar) exige que el archivo sea de esta plantilla.
        $problema = $activa === 1 && (int) $version['activa'] !== 1 && $version['archivo_path'] !== null
            ? $this->problemaDeArchivoOficial($version['archivo_path'], $plantilla)
            : null;

        if ($problema !== null) {
            $this->mostrarProblemaDePublicacion($plantilla, $version, $problema);

            return;
        }

        if ($errores !== []) {
            $this->view('plantilla_versiones.form', [
                'plantilla' => $plantilla,
                'version' => $_POST + ['id' => $versionId, 'version' => $version['version']],
                'errores' => $errores,
            ]);

            return;
        }

        // El archivo y el número de versión son datos históricos: la
        // edición solo ajusta notas, fecha de publicación y activa/inactiva.
        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            // Coherencia: si esta edición deja la versión activa, es la
            // única publicada — se desactivan las demás de la plantilla.
            if ($activa === 1) {
                $pdo->prepare('UPDATE plantilla_versiones SET activa = 0 WHERE plantilla_id = :plantilla_id AND id != :id')
                    ->execute(['plantilla_id' => $version['plantilla_id'], 'id' => $versionId]);
            }

            $pdo->prepare(
                'UPDATE plantilla_versiones
                 SET fecha_publicacion = :fecha_publicacion, notas = :notas, activa = :activa
                 WHERE id = :id'
            )->execute([
                'fecha_publicacion' => $fechaPublicacion === '' ? null : $fechaPublicacion,
                'notas' => $notas === '' ? null : $notas,
                'activa' => $activa,
                'id' => $versionId,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        $accionCambioEstado = (int) $version['activa'] !== $activa
            ? ($activa === 1 ? 'template_version_activate' : 'template_version_deactivate')
            : 'plantilla_version_actualizada';
        $this->registrar($accionCambioEstado, $versionId);

        redirect('/plantillas/' . $version['plantilla_id'] . '/versiones');
    }

    /**
     * Activar/desactivar una versión. Al ACTIVAR, primero se desactivan
     * las demás versiones de la misma plantilla dentro de una
     * transacción: la arquitectura actual solo permite una versión
     * publicada a la vez por plantilla. Desactivar nunca borra filas —
     * las versiones históricas permanecen intactas, solo cambia su flag.
     */
    public function toggleActivo(string $id): void
    {
        require_permission('plantillas_versiones.gestionar');
        $this->verifyCsrfOrFail();

        $versionId = (int) $id;
        $version = $this->buscar($versionId);

        if ($version === null) {
            $this->notFound('Versión no encontrada.');

            return;
        }

        $activarla = (int) $version['activa'] !== 1;

        // INC-001: publicar (activar) exige que el archivo sea de esta plantilla.
        if ($activarla && $version['archivo_path'] !== null) {
            $plantilla = $this->buscarPlantilla((int) $version['plantilla_id']);
            $problema = $this->problemaDeArchivoOficial($version['archivo_path'], $plantilla);

            if ($problema !== null) {
                $this->mostrarProblemaDePublicacion($plantilla, $version, $problema);

                return;
            }
        }

        $pdo = Database::getConnection();

        $pdo->beginTransaction();

        try {
            if ($activarla) {
                $pdo->prepare('UPDATE plantilla_versiones SET activa = 0 WHERE plantilla_id = :plantilla_id')
                    ->execute(['plantilla_id' => $version['plantilla_id']]);
            }

            $pdo->prepare('UPDATE plantilla_versiones SET activa = :activa WHERE id = :id')
                ->execute(['activa' => $activarla ? 1 : 0, 'id' => $versionId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        $this->registrar($activarla ? 'template_version_activate' : 'template_version_deactivate', $versionId);

        redirect('/plantillas/' . $version['plantilla_id'] . '/versiones');
    }

    /**
     * POST /plantillas/versiones/{id}/eliminar — elimina DEFINITIVAMENTE
     * una versión concreta (fila de `plantilla_versiones` + su archivo
     * físico), nunca la plantilla completa ni el módulo.
     *
     * Operación admitida según el modelo real (ver informe del sprint):
     * `cargas.plantilla_version_id` tiene `ON DELETE RESTRICT` hacia
     * `plantilla_versiones` (database/schema.sql) — MariaDB ya rechaza en
     * seco cualquier intento de borrar una versión referenciada por
     * cargas reales. Esta acción comprueba lo mismo a nivel de aplicación
     * ANTES de intentar el DELETE (para dar un mensaje claro en vez de un
     * error técnico de base de datos), pero el `catch` de abajo sigue
     * existiendo como segunda línea de defensa real contra una carga
     * insertada en la ventana entre la comprobación y el DELETE.
     *
     * Si hay cargas asociadas, NO se elimina nada: se reutiliza la acción
     * ya existente "Desactivar" (toggleActivo) como alternativa segura de
     * retirada lógica — no se inventa un estado nuevo.
     */
    public function destroy(string $id): void
    {
        require_permission('plantillas_versiones.gestionar');
        $this->verifyCsrfOrFail();

        $versionId = (int) $id;
        $version = $this->buscar($versionId);

        if ($version === null) {
            $this->notFound('Versión no encontrada.');

            return;
        }

        $plantilla = $this->buscarPlantilla((int) $version['plantilla_id']);

        if ($this->tieneCargasAsociadas($versionId)) {
            $this->view('plantilla_versiones.index', [
                'plantilla' => $plantilla,
                'versiones' => $this->versionesDePlantilla((int) $version['plantilla_id']),
                'errorEliminacion' => 'No es posible eliminar la versión "' . $version['version'] . '": tiene '
                    . 'cargas de usuarios asociadas que deben conservarse para la trazabilidad histórica. '
                    . 'Puede desactivarla en su lugar con el botón "Desactivar".',
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $pdo->prepare('DELETE FROM plantilla_versiones WHERE id = :id')->execute(['id' => $versionId]);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();

            $this->view('plantilla_versiones.index', [
                'plantilla' => $plantilla,
                'versiones' => $this->versionesDePlantilla((int) $version['plantilla_id']),
                'errorEliminacion' => 'No es posible eliminar la versión "' . $version['version'] . '": tiene '
                    . 'referencias asociadas que deben conservarse. Puede desactivarla en su lugar con el '
                    . 'botón "Desactivar".',
            ]);

            return;
        }

        // El archivo físico solo se borra DESPUÉS de confirmar el commit:
        // si algo falla antes, nunca queda una fila apuntando a un
        // archivo ya borrado.
        if ($version['archivo_path'] !== null) {
            (new FileStorageService())->delete($version['archivo_path']);
        }

        $this->registrar('template_version_delete', $versionId);

        redirect('/plantillas/' . $version['plantilla_id'] . '/versiones');
    }

    public function download(string $id): void
    {
        // 'plantillas.ver' (no 'plantillas_versiones.ver'): esta acción también
        // se enlaza desde el catálogo público (vista/plantillas_catalogo/publico.php),
        // que solo exige 'plantillas.ver' — exigir el permiso más específico aquí
        // dejaba el botón "Descargar" visible pero inoperante para cualquier
        // usuario sin 'plantillas_versiones.ver' (p. ej. el rol operador).
        require_permission('plantillas.ver');

        $version = $this->buscar((int) $id);

        if ($version === null) {
            $this->notFound('Versión no encontrada.');

            return;
        }

        // Sprint 4P.2: quien puede GESTIONAR versiones de plantilla
        // (típicamente el admin) conserva acceso a cualquier módulo —
        // es la pantalla administrativa de versiones la que enlaza aquí
        // para cualquier plantilla que gestione, sin relación con
        // usuario_modulo. Para cualquier otro usuario (p. ej. operador,
        // que solo tiene el permiso global 'plantillas.ver' y llega aquí
        // desde el catálogo público o el espacio de módulo), se exige
        // además estar autorizado para la PLANTILLA dueña de esta versión
        // (AuthorizationService::estaAutorizadoParaPlantilla(), que ya
        // exige el módulo y, Ajuste 4 del sprint correctivo "Ajustes
        // funcionales...", respeta cualquier restricción por dependencia
        // de la plantilla concreta, p. ej. "Empresas de la IES" solo para
        // Admisiones) — evita descargar la plantilla oficial de un módulo
        // ajeno, o de una plantilla restringida, manipulando el {id} de
        // la URL.
        $user = (new AuthService())->user();
        $authz = new AuthorizationService();

        if (!$authz->hasPermission((int) $user['id'], 'plantillas_versiones.gestionar')
            && !$authz->estaAutorizadoParaPlantilla((int) $user['id'], (int) $version['plantilla_id'])) {
            http_response_code(403);
            echo 'No tiene autorización para descargar esta plantilla.';

            return;
        }

        $storage = new FileStorageService();

        if ($version['archivo_path'] === null || !$storage->exists($version['archivo_path'])) {
            http_response_code(404);
            echo 'El archivo de esta versión no está disponible.';

            return;
        }

        $absolutePath = $storage->absolutePath($version['archivo_path']);

        $this->registrar('template_download', (int) $version['id']);

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . ($version['mime_type'] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($absolutePath));
        header(
            'Content-Disposition: attachment; filename="'
            . $this->nombreDescargaSeguro((string) $version['nombre_archivo_original']) . '"'
        );
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        readfile($absolutePath);
        exit;
    }

    /**
     * INC-001: mismo criterio que usa la prevalidación para aceptar un
     * archivo oficial (`EstructuraOficialDefinicion`), antes de registrarlo o
     * publicarlo. Devuelve el mensaje para el administrador, o null si es válido.
     *
     * @param array<string,mixed> $plantilla
     */
    private function problemaDeArchivoOficial(string $archivoPath, array $plantilla): ?string
    {
        try {
            $hojasCrudas = (new ExcelReader())->read((new FileStorageService())->absolutePath($archivoPath));
        } catch (ExcelReadException) {
            return 'No fue posible leer el archivo Excel oficial.';
        }

        $motivo = EstructuraOficialDefinicion::motivoOficialInvalido(
            $hojasCrudas,
            (string) $plantilla['nombre'],
            $plantilla['slug'] ?? null
        );
        $identidad = EstructuraOficialDefinicion::identidad($hojasCrudas);

        return match ($motivo) {
            null => null,
            EstructuraOficialDefinicion::MOTIVO_INFO => 'El archivo no conserva la hoja INFO oficial con el nombre y '
                . 'el código de la plantilla.',
            EstructuraOficialDefinicion::MOTIVO_IDENTIDAD => 'El archivo corresponde a la plantilla "'
                . $identidad['nombre'] . '" (código ' . $identidad['codigo'] . ') y no a "' . $plantilla['nombre'] . '".',
            default => 'El archivo no tiene hojas de datos, o alguna no tiene encabezados en su primera fila.',
        };
    }

    /**
     * @param array<string,mixed> $plantilla
     * @param array<string,mixed> $version
     */
    private function mostrarProblemaDePublicacion(array $plantilla, array $version, string $problema): void
    {
        $this->view('plantilla_versiones.index', [
            'plantilla' => $plantilla,
            'versiones' => $this->versionesDePlantilla((int) $version['plantilla_id']),
            'errorEliminacion' => 'No es posible publicar la versión "' . $version['version'] . '". ' . $problema,
        ]);
    }

    private function nombreDescargaSeguro(string $nombre): string
    {
        $nombre = basename($nombre);
        $seguro = preg_replace('/[^A-Za-z0-9._-]/', '_', $nombre);

        return $seguro !== null && $seguro !== '' ? $seguro : 'archivo.xlsx';
    }

    private function esFechaValida(string $fecha): bool
    {
        $partes = \DateTime::createFromFormat('Y-m-d', $fecha);

        return $partes !== false && $partes->format('Y-m-d') === $fecha;
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM plantilla_versiones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $version = $stmt->fetch();

        return $version === false ? null : $version;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function versionesDePlantilla(int $plantillaId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, version, nombre_archivo_original, archivo_path, mime_type,
                    tamano_bytes, hash, fecha_publicacion, activa, notas, created_at
             FROM plantilla_versiones
             WHERE plantilla_id = :plantilla_id
             ORDER BY created_at DESC'
        );
        $stmt->execute(['plantilla_id' => $plantillaId]);

        return $stmt->fetchAll();
    }

    /** ON DELETE RESTRICT en `cargas.plantilla_version_id` ya lo garantiza a nivel de BD; esto es la comprobación de aplicación previa. */
    private function tieneCargasAsociadas(int $versionId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM cargas WHERE plantilla_version_id = :id'
        );
        $stmt->execute(['id' => $versionId]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    private function buscarPorHash(int $plantillaId, string $hash): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, version FROM plantilla_versiones
             WHERE plantilla_id = :plantilla_id AND hash = :hash
             LIMIT 1'
        );
        $stmt->execute(['plantilla_id' => $plantillaId, 'hash' => $hash]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    private function buscarPlantilla(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM plantillas WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $plantilla = $stmt->fetch();

        return $plantilla === false ? null : $plantilla;
    }

    private function registrar(string $accion, int $versionId): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'plantilla_versiones', $versionId);
    }

    private function notFound(string $mensaje): void
    {
        http_response_code(404);
        echo e($mensaje);
    }
}
