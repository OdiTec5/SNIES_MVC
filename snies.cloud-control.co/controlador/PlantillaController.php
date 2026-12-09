<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;

class PlantillaController extends Controller
{
    public function indexByModulo(string $moduloId): void
    {
        require_permission('plantillas.ver');

        $modulo = $this->buscarModulo((int) $moduloId);

        if ($modulo === null) {
            $this->notFound('Módulo no encontrado.');

            return;
        }

        // Sprint "Unificación del flujo de administración": se agrega
        // versión/nombre de archivo de la versión ACTIVA (va) junto al
        // conteo ya existente (v) — mismas columnas reales de
        // `plantilla_versiones`, sin tocar el esquema. El JOIN con `va` no
        // altera COUNT(v.id)/SUM(...) porque solo puede matchear como
        // máximo una fila por plantilla (una sola versión activa a la vez).
        $stmt = Database::getConnection()->prepare(
            "SELECT p.id, p.nombre, p.slug, p.descripcion, p.activa,
                    COUNT(v.id) AS total_versiones,
                    SUM(CASE WHEN v.activa = 1 AND v.archivo_path IS NOT NULL THEN 1 ELSE 0 END) AS versiones_activas_con_archivo,
                    va.version AS version_activa,
                    va.nombre_archivo_original AS archivo_activo_nombre
             FROM plantillas p
             LEFT JOIN plantilla_versiones v ON v.plantilla_id = p.id
             LEFT JOIN plantilla_versiones va
                    ON va.plantilla_id = p.id AND va.activa = 1 AND va.archivo_path IS NOT NULL
             WHERE p.modulo_id = :modulo_id
             GROUP BY p.id, p.nombre, p.slug, p.descripcion, p.activa, va.version, va.nombre_archivo_original
             ORDER BY p.nombre ASC"
        );
        $stmt->execute(['modulo_id' => $modulo['id']]);
        $plantillas = $stmt->fetchAll();

        // Sprint 4O: "identificar plantillas que todavía no tienen un
        // archivo o definición válida" — dos cosas distintas: (1) si
        // existe una versión activa con archivo, ya calculado arriba vía
        // SQL; (2) si el motor de prevalidación tiene una definición
        // CURADA a mano para el slug (DefinicionesPorPlantilla::paraSlug(),
        // pura y sin E/S — deliberadamente NO se usa aquí
        // resolverParaPrevalidar(), que abre el archivo Excel real: hacerlo
        // en un listado de varias filas en cada carga de página sería
        // costoso innecesariamente, ver docblock de ese método).
        //
        // Tarea "Completar la preparación de las 52 plantillas": una
        // plantilla CON archivo pero SIN definición curada ya NO se
        // presenta como "sin preparar" — ahora puede ejecutar la
        // validación general derivada de su propio archivo oficial (ver
        // AutoDefinicionService), así que la vista la marca como
        // "Validación general" en vez de "Sin definición".
        //
        // Sprint "Corrección de estado visual de validación transversal":
        // el indicador de "Participantes" ya NO se infiere de
        // `paraSlug() !== null` (eso solo confirma que existe definición
        // curada, no que declare ni conserve los tres campos tras el
        // saneador) — se usa `tieneValidacionTransversalActiva()`, la
        // misma fuente de verdad que `MiModuloController::plantillas()`,
        // también pura y sin E/S.
        foreach ($plantillas as &$plantilla) {
            $plantilla['tiene_archivo_activo'] = ((int) $plantilla['versiones_activas_con_archivo']) > 0;
            $plantilla['tiene_validacion_transversal_activa'] = DefinicionesPorPlantilla::tieneValidacionTransversalActiva($plantilla['slug'], $plantilla['nombre']);
        }
        unset($plantilla);

        $this->view('plantillas.index', [
            'modulo' => $modulo,
            'plantillas' => $plantillas,
        ]);
    }

    public function create(): void
    {
        require_permission('plantillas.gestionar');

        $moduloPreseleccionado = isset($_GET['modulo_id']) ? (int) $_GET['modulo_id'] : null;

        $this->view('plantillas.form', [
            'plantilla' => $moduloPreseleccionado !== null ? ['modulo_id' => $moduloPreseleccionado] : null,
            'modulos' => $this->modulos(),
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('plantillas.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('plantillas.form', [
                'plantilla' => $_POST,
                'modulos' => $this->modulos(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO plantillas (modulo_id, nombre, slug, descripcion, activa)
                 VALUES (:modulo_id, :nombre, :slug, :descripcion, :activa)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('plantillas.form', [
                    'plantilla' => $_POST,
                    'modulos' => $this->modulos(),
                    'errores' => ['nombre' => 'Ya existe una plantilla con ese nombre en este módulo.'],
                ]);

                return;
            }

            throw $e;
        }

        $plantillaId = (int) $pdo->lastInsertId();
        $this->registrar('plantilla_creada', $plantillaId);

        // Sprint "Unificación del flujo de administración": tras crear la
        // plantilla, se dirige directamente a su gestión de versiones (no
        // de vuelta al listado del módulo) para que el usuario pueda
        // continuar con la carga del archivo oficial sin un paso
        // intermedio adicional. `creada=1` solo activa un aviso de
        // confirmación en esa pantalla.
        redirect('/plantillas/' . $plantillaId . '/versiones?creada=1');
    }

    public function edit(string $id): void
    {
        require_permission('plantillas.gestionar');

        $plantilla = $this->buscar((int) $id);

        if ($plantilla === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        $this->view('plantillas.form', [
            'plantilla' => $plantilla,
            'modulos' => $this->modulos(),
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('plantillas.gestionar');
        $this->verifyCsrfOrFail();

        $plantillaId = (int) $id;

        if ($this->buscar($plantillaId) === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('plantillas.form', [
                'plantilla' => $_POST + ['id' => $plantillaId],
                'modulos' => $this->modulos(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'UPDATE plantillas
                 SET modulo_id = :modulo_id, nombre = :nombre, slug = :slug,
                     descripcion = :descripcion, activa = :activa
                 WHERE id = :id'
            );
            $stmt->execute($valores + ['id' => $plantillaId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('plantillas.form', [
                    'plantilla' => $_POST + ['id' => $plantillaId],
                    'modulos' => $this->modulos(),
                    'errores' => ['nombre' => 'Ya existe una plantilla con ese nombre en este módulo.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('plantilla_actualizada', $plantillaId);

        redirect('/modulos/' . $valores['modulo_id'] . '/plantillas');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('plantillas.gestionar');
        $this->verifyCsrfOrFail();

        $plantillaId = (int) $id;
        $plantilla = $this->buscar($plantillaId);

        if ($plantilla === null) {
            $this->notFound('Plantilla no encontrada.');

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE plantillas SET activa = NOT activa WHERE id = :id')
            ->execute(['id' => $plantillaId]);

        $this->registrar('plantilla_actualizada', $plantillaId);

        redirect('/modulos/' . $plantilla['modulo_id'] . '/plantillas');
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM plantillas WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $plantilla = $stmt->fetch();

        return $plantilla === false ? null : $plantilla;
    }

    private function buscarModulo(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM modulos WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $modulo = $stmt->fetch();

        return $modulo === false ? null : $modulo;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function modulos(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre FROM modulos ORDER BY nombre ASC')
            ->fetchAll();
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $moduloId = (int) ($input['modulo_id'] ?? 0);
        $nombre = trim((string) ($input['nombre'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $activa = isset($input['activa']) ? 1 : 0;

        if ($moduloId <= 0 || $this->buscarModulo($moduloId) === null) {
            $errores['modulo_id'] = 'Seleccione un módulo válido.';
        }

        if ($nombre === '' || mb_strlen($nombre) > 150) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 150 caracteres).';
        }

        if ($slug !== '' && mb_strlen($slug) > 150) {
            $errores['slug'] = 'El slug no puede superar 150 caracteres.';
        }

        return [
            [
                'modulo_id' => $moduloId,
                'nombre' => $nombre,
                'slug' => $slug === '' ? null : $slug,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'activa' => $activa,
            ],
            $errores,
        ];
    }

    private function registrar(string $accion, int $plantillaId): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'plantillas', $plantillaId);
    }

    private function notFound(string $mensaje): void
    {
        http_response_code(404);
        echo e($mensaje);
    }
}
