<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;

class ModuloController extends Controller
{
    public function index(): void
    {
        require_permission('modulos.ver');

        $modulos = Database::getConnection()->query(
            "SELECT m.id, m.nombre, m.slug, m.descripcion, m.icono, m.orden, m.activo,
                    COUNT(p.id) AS total_plantillas,
                    d.nombre AS dependencia_nombre, i.nombre AS institucion_nombre
             FROM modulos m
             LEFT JOIN plantillas p ON p.modulo_id = m.id
             LEFT JOIN dependencias d ON d.id = m.dependencia_id
             LEFT JOIN instituciones i ON i.id = d.institucion_id
             GROUP BY m.id, m.nombre, m.slug, m.descripcion, m.icono, m.orden, m.activo,
                      d.nombre, i.nombre
             ORDER BY m.orden ASC, m.nombre ASC"
        )->fetchAll();

        $this->view('modulos.index', ['modulos' => $modulos]);
    }

    public function create(): void
    {
        require_permission('modulos.gestionar');

        $this->view('modulos.form', [
            'modulo' => null,
            'institucionSeleccionada' => null,
            'instituciones' => $this->instituciones(),
            'dependencias' => $this->dependencias(),
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('modulos.form', [
                'modulo' => $_POST,
                'institucionSeleccionada' => $this->institucionSeleccionadaDesdeInput($_POST),
                'instituciones' => $this->instituciones(),
                'dependencias' => $this->dependencias(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO modulos (nombre, slug, descripcion, icono, orden, activo, dependencia_id)
                 VALUES (:nombre, :slug, :descripcion, :icono, :orden, :activo, :dependencia_id)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('modulos.form', [
                    'modulo' => $_POST,
                    'institucionSeleccionada' => $this->institucionSeleccionadaDesdeInput($_POST),
                    'instituciones' => $this->instituciones(),
                    'dependencias' => $this->dependencias(),
                    'errores' => ['nombre' => 'Ya existe un módulo con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $moduloId = (int) $pdo->lastInsertId();
        $this->registrar('modulo_creado', $moduloId);

        redirect('/modulos');
    }

    public function edit(string $id): void
    {
        require_permission('modulos.gestionar');

        $modulo = $this->buscar((int) $id);

        if ($modulo === null) {
            $this->notFound();

            return;
        }

        $this->view('modulos.form', [
            'modulo' => $modulo,
            'institucionSeleccionada' => $this->institucionDeDependencia($modulo['dependencia_id']),
            'instituciones' => $this->instituciones(),
            'dependencias' => $this->dependencias(),
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        $moduloId = (int) $id;

        if ($this->buscar($moduloId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('modulos.form', [
                'modulo' => $_POST + ['id' => $moduloId],
                'institucionSeleccionada' => $this->institucionSeleccionadaDesdeInput($_POST),
                'instituciones' => $this->instituciones(),
                'dependencias' => $this->dependencias(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'UPDATE modulos
                 SET nombre = :nombre, slug = :slug, descripcion = :descripcion,
                     icono = :icono, orden = :orden, activo = :activo, dependencia_id = :dependencia_id
                 WHERE id = :id'
            );
            $stmt->execute($valores + ['id' => $moduloId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('modulos.form', [
                    'modulo' => $_POST + ['id' => $moduloId],
                    'institucionSeleccionada' => $this->institucionSeleccionadaDesdeInput($_POST),
                    'instituciones' => $this->instituciones(),
                    'dependencias' => $this->dependencias(),
                    'errores' => ['nombre' => 'Ya existe un módulo con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('modulo_actualizado', $moduloId);

        redirect('/modulos');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        $moduloId = (int) $id;

        if ($this->buscar($moduloId) === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE modulos SET activo = NOT activo WHERE id = :id')
            ->execute(['id' => $moduloId]);

        $this->registrar('modulo_actualizado', $moduloId);

        redirect('/modulos');
    }

    /**
     * GET /modulos/{id}/usuarios — pantalla de asignación de usuarios
     * autorizados para el espacio de trabajo del módulo (Sprint 4P). Usa
     * el mismo permiso administrativo `modulos.gestionar` que ya gobierna
     * crear/editar un módulo — no se creó un permiso nuevo para esto.
     */
    public function usuarios(string $id): void
    {
        require_permission('modulos.gestionar');

        $modulo = $this->buscar((int) $id);

        if ($modulo === null) {
            $this->notFound();

            return;
        }

        $pdo = Database::getConnection();

        $usuarios = $pdo->query(
            'SELECT id, nombre, email, activo FROM users ORDER BY nombre ASC'
        )->fetchAll();

        $stmt = $pdo->prepare('SELECT user_id FROM usuario_modulo WHERE modulo_id = :modulo_id');
        $stmt->execute(['modulo_id' => $modulo['id']]);
        $asignados = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $this->view('modulos.usuarios', [
            'modulo' => $modulo,
            'usuarios' => $usuarios,
            'asignados' => $asignados,
        ]);
    }

    /**
     * POST /modulos/{id}/usuarios — reemplaza el conjunto completo de
     * usuarios autorizados para este módulo (mismo patrón "sincronizar"
     * de borrar-todo-y-reinsertar ya usado en
     * RolController::sincronizarPermisos() para rol_permiso). Enviar el
     * formulario sin ningún usuario marcado revoca a todos — es una
     * acción explícita del administrador, no una asignación automática.
     */
    public function asignarUsuarios(string $id): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        $moduloId = (int) $id;

        if ($this->buscar($moduloId) === null) {
            $this->notFound();

            return;
        }

        $usuariosSeleccionados = array_map('intval', $_POST['usuarios'] ?? []);

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $pdo->prepare('DELETE FROM usuario_modulo WHERE modulo_id = :modulo_id')
                ->execute(['modulo_id' => $moduloId]);

            if ($usuariosSeleccionados !== []) {
                $stmt = $pdo->prepare(
                    'INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)'
                );

                foreach (array_unique($usuariosSeleccionados) as $userId) {
                    $stmt->execute(['user_id' => $userId, 'modulo_id' => $moduloId]);
                }
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        $this->registrar('modulo_usuarios_actualizados', $moduloId);

        redirect('/modulos/' . $moduloId . '/usuarios');
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM modulos WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $modulo = $stmt->fetch();

        return $modulo === false ? null : $modulo;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $icono = trim((string) ($input['icono'] ?? ''));
        $orden = (int) ($input['orden'] ?? 0);
        $activo = isset($input['activo']) ? 1 : 0;

        if ($nombre === '' || mb_strlen($nombre) > 100) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 100 caracteres).';
        }

        if ($slug === '' || mb_strlen($slug) > 100 || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            $errores['slug'] = 'El slug es obligatorio: minúsculas, números y guiones únicamente.';
        }

        // "AJUSTE ADMINISTRATIVO — Asociar módulos con dependencias":
        // dependencia_id es OPCIONAL (un módulo puede no tener ninguna
        // dependencia administrativa asociada — nunca se obliga a elegir
        // una). institucion_id NO se persiste en `modulos` (el catálogo
        // sigue siendo global, sin vínculo institucional — ver schema.sql);
        // solo se usa aquí, igual que en el formulario, para comprobar en
        // el SERVIDOR que la dependencia enviada de verdad pertenece a la
        // institución que el formulario dice haber usado para filtrarla
        // (mismo criterio exacto que
        // UsuarioController::dependenciaPerteneceAInstitucion() — el
        // filtrado visual en el navegador nunca sustituye esta comprobación).
        $institucionId = ((string) ($input['institucion_id'] ?? '')) === '' ? null : (int) $input['institucion_id'];
        $dependenciaId = ((string) ($input['dependencia_id'] ?? '')) === '' ? null : (int) $input['dependencia_id'];

        if ($dependenciaId !== null) {
            if ($institucionId === null || !$this->dependenciaPerteneceAInstitucion($dependenciaId, $institucionId)) {
                $errores['dependencia_id'] = 'Seleccione una dependencia válida de la institución elegida.';
            }
        }

        return [
            [
                'nombre' => $nombre,
                'slug' => $slug,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'icono' => $icono === '' ? null : $icono,
                'orden' => $orden,
                'activo' => $activo,
                'dependencia_id' => $dependenciaId,
            ],
            $errores,
        ];
    }

    private function dependenciaPerteneceAInstitucion(int $dependenciaId, int $institucionId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM dependencias WHERE id = :id AND institucion_id = :institucion_id'
        );
        $stmt->execute(['id' => $dependenciaId, 'institucion_id' => $institucionId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Resuelve qué institución corresponde a la dependencia YA GUARDADA de
     * un módulo (p. ej. al abrir el formulario de edición), para preseleccionar
     * el filtro visual de institución — sin esto, el <select> de dependencia
     * se mostraría vacío de opciones hasta que el usuario tocara el de
     * institución, aunque el módulo ya tuviera una dependencia asignada.
     */
    private function institucionDeDependencia(?int $dependenciaId): ?int
    {
        if ($dependenciaId === null) {
            return null;
        }

        $stmt = Database::getConnection()->prepare('SELECT institucion_id FROM dependencias WHERE id = :id');
        $stmt->execute(['id' => $dependenciaId]);
        $institucionId = $stmt->fetchColumn();

        return $institucionId === false ? null : (int) $institucionId;
    }

    /**
     * @param array<string,mixed> $input
     */
    private function institucionSeleccionadaDesdeInput(array $input): ?int
    {
        $valor = (string) ($input['institucion_id'] ?? '');

        return $valor === '' ? null : (int) $valor;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function instituciones(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre FROM instituciones ORDER BY nombre ASC')
            ->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function dependencias(): array
    {
        return Database::getConnection()->query(
            'SELECT d.id, d.institucion_id, d.nombre
             FROM dependencias d
             ORDER BY d.institucion_id ASC, d.nombre ASC'
        )->fetchAll();
    }

    private function registrar(string $accion, int $moduloId): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'modulos', $moduloId);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Módulo no encontrado.';
    }
}
