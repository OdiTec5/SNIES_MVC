<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;
use Servicio\ImpersonacionService;

/**
 * Nota: la tabla `roles` no tiene columna `activo` en el esquema actual,
 * por lo que esta pantalla no ofrece activar/desactivar roles (la fase
 * lo condiciona explícitamente a "si la estructura actual lo permite").
 * Tampoco se implementa eliminación: los roles solo se crean/editan.
 */
class RolController extends Controller
{
    public function index(): void
    {
        require_permission('roles.ver');

        $roles = Database::getConnection()->query(
            "SELECT r.id, r.nombre, r.slug, r.descripcion,
                    (SELECT COUNT(*) FROM usuario_rol ur WHERE ur.rol_id = r.id) AS total_usuarios,
                    (SELECT COUNT(*) FROM rol_permiso rp WHERE rp.rol_id = r.id) AS total_permisos
             FROM roles r
             ORDER BY r.nombre ASC"
        )->fetchAll();

        $this->view('roles.index', ['roles' => $roles]);
    }

    public function create(): void
    {
        require_permission('roles.gestionar');

        $this->view('roles.form', [
            'rol' => null,
            'permisosRol' => [],
            'gruposPermisos' => $this->permisosPorGrupo(),
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('roles.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        [$valores, $permisosSeleccionados, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('roles.form', [
                'rol' => $_POST,
                'permisosRol' => $permisosSeleccionados,
                'gruposPermisos' => $this->permisosPorGrupo(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO roles (nombre, slug, descripcion) VALUES (:nombre, :slug, :descripcion)'
            );
            $stmt->execute($valores);
            $rolId = (int) $pdo->lastInsertId();

            $this->sincronizarPermisos($pdo, $rolId, $permisosSeleccionados);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();

            if (Database::isDuplicateEntry($e)) {
                $this->view('roles.form', [
                    'rol' => $_POST,
                    'permisosRol' => $permisosSeleccionados,
                    'gruposPermisos' => $this->permisosPorGrupo(),
                    'errores' => ['nombre' => 'Ya existe un rol con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('role_created', $rolId, 'Rol "' . $valores['nombre'] . '" creado.');
        $this->registrar('role_permissions_updated', $rolId, count($permisosSeleccionados) . ' permiso(s) asignado(s).');

        redirect('/admin/roles');
    }

    public function edit(string $id): void
    {
        require_permission('roles.gestionar');

        $rol = $this->buscar((int) $id);

        if ($rol === null) {
            $this->notFound();

            return;
        }

        $this->view('roles.form', [
            'rol' => $rol,
            'permisosRol' => $this->permisosDeRol((int) $rol['id']),
            'gruposPermisos' => $this->permisosPorGrupo(),
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('roles.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        $rolId = (int) $id;

        if ($this->buscar($rolId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $permisosSeleccionados, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('roles.form', [
                'rol' => $_POST + ['id' => $rolId],
                'permisosRol' => $permisosSeleccionados,
                'gruposPermisos' => $this->permisosPorGrupo(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'UPDATE roles SET nombre = :nombre, slug = :slug, descripcion = :descripcion WHERE id = :id'
            );
            $stmt->execute($valores + ['id' => $rolId]);

            $this->sincronizarPermisos($pdo, $rolId, $permisosSeleccionados);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();

            if (Database::isDuplicateEntry($e)) {
                $this->view('roles.form', [
                    'rol' => $_POST + ['id' => $rolId],
                    'permisosRol' => $permisosSeleccionados,
                    'gruposPermisos' => $this->permisosPorGrupo(),
                    'errores' => ['nombre' => 'Ya existe un rol con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('role_updated', $rolId, 'Rol "' . $valores['nombre'] . '" actualizado.');
        $this->registrar('role_permissions_updated', $rolId, count($permisosSeleccionados) . ' permiso(s) asignado(s).');

        redirect('/admin/roles');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:list<int>,2:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $permisosSeleccionados = array_map('intval', (array) ($input['permisos'] ?? []));

        if ($nombre === '' || mb_strlen($nombre) > 50) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 50 caracteres).';
        }

        if ($slug === '' || mb_strlen($slug) > 50 || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            $errores['slug'] = 'El slug es obligatorio: minúsculas, números y guiones únicamente.';
        }

        $permisosValidos = array_column($this->permisos(), 'id');

        foreach ($permisosSeleccionados as $permisoId) {
            if (!in_array($permisoId, $permisosValidos, true)) {
                $errores['permisos'] = 'Seleccione permisos válidos.';

                break;
            }
        }

        return [
            [
                'nombre' => $nombre,
                'slug' => $slug,
                'descripcion' => $descripcion === '' ? null : $descripcion,
            ],
            $permisosSeleccionados,
            $errores,
        ];
    }

    /**
     * @param list<int> $permisosSeleccionados
     */
    private function sincronizarPermisos(\PDO $pdo, int $rolId, array $permisosSeleccionados): void
    {
        $pdo->prepare('DELETE FROM rol_permiso WHERE rol_id = :rol_id')->execute(['rol_id' => $rolId]);

        if ($permisosSeleccionados === []) {
            return;
        }

        $stmt = $pdo->prepare('INSERT INTO rol_permiso (rol_id, permiso_id) VALUES (:rol_id, :permiso_id)');

        foreach (array_unique($permisosSeleccionados) as $permisoId) {
            $stmt->execute(['rol_id' => $rolId, 'permiso_id' => $permisoId]);
        }
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM roles WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $rol = $stmt->fetch();

        return $rol === false ? null : $rol;
    }

    /**
     * @return list<int>
     */
    private function permisosDeRol(int $rolId): array
    {
        $stmt = Database::getConnection()->prepare('SELECT permiso_id FROM rol_permiso WHERE rol_id = :rol_id');
        $stmt->execute(['rol_id' => $rolId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function permisos(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre, slug, grupo FROM permisos ORDER BY grupo ASC, nombre ASC')
            ->fetchAll();
    }

    /**
     * Permisos agrupados por `grupo`, para pintar la matriz de checkboxes.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function permisosPorGrupo(): array
    {
        $grupos = [];

        foreach ($this->permisos() as $permiso) {
            $grupo = (string) ($permiso['grupo'] ?? 'General');
            $grupos[$grupo][] = $permiso;
        }

        ksort($grupos);

        return $grupos;
    }

    private function registrar(string $accion, int $rolId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'roles', $rolId, $descripcion);
    }

    /** Ver UsuarioController::bloquearSiImpersonando() — misma garantía, aplicada a roles/permisos. */
    private function bloquearSiImpersonando(): bool
    {
        if (!(new ImpersonacionService())->activa()) {
            return false;
        }

        http_response_code(403);
        echo 'Esta acción no está disponible durante una sesión de impersonación.';

        return true;
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Rol no encontrado.';
    }
}
