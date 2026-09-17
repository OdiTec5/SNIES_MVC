<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;

class UsuarioController extends Controller
{
    private const PASSWORD_MIN = 8;

    public function index(): void
    {
        require_permission('usuarios.ver');

        $pdo = Database::getConnection();
        $usuarios = $pdo->query(
            "SELECT u.id, u.nombre, u.email, u.activo, u.created_at,
                    i.nombre AS institucion_nombre, d.nombre AS dependencia_nombre,
                    GROUP_CONCAT(r.nombre ORDER BY r.nombre SEPARATOR ', ') AS roles_nombres
             FROM users u
             LEFT JOIN instituciones i ON i.id = u.institucion_id
             LEFT JOIN dependencias d ON d.id = u.dependencia_id
             LEFT JOIN usuario_rol ur ON ur.user_id = u.id
             LEFT JOIN roles r ON r.id = ur.rol_id
             GROUP BY u.id, u.nombre, u.email, u.activo, u.created_at, i.nombre, d.nombre
             ORDER BY u.nombre ASC"
        )->fetchAll();

        $idsAdmin = array_flip((new AuthorizationService())->idsConRol('admin'));

        $this->view('usuarios.index', [
            'usuarios' => $usuarios,
            'idsAdmin' => $idsAdmin,
        ]);
    }

    public function create(): void
    {
        require_permission('usuarios.gestionar');

        $this->view('usuarios.form', [
            'usuario' => null,
            'rolesUsuario' => [],
            'instituciones' => $this->instituciones(),
            'dependencias' => $this->dependencias(),
            'roles' => $this->roles(),
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('usuarios.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $rolesSeleccionados, $errores] = $this->validar($_POST, esCreacion: true);

        if ($errores !== []) {
            $this->view('usuarios.form', [
                'usuario' => $_POST,
                'rolesUsuario' => $rolesSeleccionados,
                'instituciones' => $this->instituciones(),
                'dependencias' => $this->dependencias(),
                'roles' => $this->roles(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (institucion_id, dependencia_id, nombre, email, password, activo)
                 VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, :activo)'
            );
            $stmt->execute([
                'institucion_id' => $valores['institucion_id'],
                'dependencia_id' => $valores['dependencia_id'],
                'nombre' => $valores['nombre'],
                'email' => $valores['email'],
                'password' => password_hash((string) $_POST['password'], PASSWORD_DEFAULT),
                'activo' => $valores['activo'],
            ]);
            $usuarioId = (int) $pdo->lastInsertId();

            $this->sincronizarRoles($pdo, $usuarioId, $rolesSeleccionados);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();

            if (Database::isDuplicateEntry($e)) {
                $this->view('usuarios.form', [
                    'usuario' => $_POST,
                    'rolesUsuario' => $rolesSeleccionados,
                    'instituciones' => $this->instituciones(),
                    'dependencias' => $this->dependencias(),
                    'roles' => $this->roles(),
                    'errores' => ['email' => 'Ya existe un usuario con ese correo.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('user_created', $usuarioId, 'Usuario "' . $valores['nombre'] . '" creado.');

        redirect('/admin/usuarios');
    }

    public function edit(string $id): void
    {
        require_permission('usuarios.gestionar');

        $usuario = $this->buscar((int) $id);

        if ($usuario === null) {
            $this->notFound();

            return;
        }

        $this->view('usuarios.form', [
            'usuario' => $usuario,
            'rolesUsuario' => $this->rolesDeUsuario((int) $usuario['id']),
            'instituciones' => $this->instituciones(),
            'dependencias' => $this->dependencias(),
            'roles' => $this->roles(),
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('usuarios.gestionar');
        $this->verifyCsrfOrFail();

        $usuarioId = (int) $id;
        $usuario = $this->buscar($usuarioId);

        if ($usuario === null) {
            $this->notFound();

            return;
        }

        [$valores, $rolesSeleccionados, $errores] = $this->validar($_POST, esCreacion: false);

        if ($errores !== []) {
            $this->view('usuarios.form', [
                'usuario' => $_POST + ['id' => $usuarioId],
                'rolesUsuario' => $rolesSeleccionados,
                'instituciones' => $this->instituciones(),
                'dependencias' => $this->dependencias(),
                'roles' => $this->roles(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'UPDATE users
                 SET institucion_id = :institucion_id, dependencia_id = :dependencia_id,
                     nombre = :nombre, email = :email, activo = :activo
                 WHERE id = :id'
            );
            $stmt->execute([
                'institucion_id' => $valores['institucion_id'],
                'dependencia_id' => $valores['dependencia_id'],
                'nombre' => $valores['nombre'],
                'email' => $valores['email'],
                'activo' => $valores['activo'],
                'id' => $usuarioId,
            ]);

            $this->sincronizarRoles($pdo, $usuarioId, $rolesSeleccionados);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();

            if (Database::isDuplicateEntry($e)) {
                $this->view('usuarios.form', [
                    'usuario' => $_POST + ['id' => $usuarioId],
                    'rolesUsuario' => $rolesSeleccionados,
                    'instituciones' => $this->instituciones(),
                    'dependencias' => $this->dependencias(),
                    'roles' => $this->roles(),
                    'errores' => ['email' => 'Ya existe un usuario con ese correo.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('user_updated', $usuarioId, 'Usuario "' . $valores['nombre'] . '" actualizado.');

        redirect('/admin/usuarios');
    }

    public function activar(string $id): void
    {
        $this->cambiarEstado($id, activo: 1, accion: 'user_activated');
    }

    public function desactivar(string $id): void
    {
        $this->cambiarEstado($id, activo: 0, accion: 'user_deactivated');
    }

    public function restablecerPassword(string $id): void
    {
        require_permission('usuarios.gestionar');
        $this->verifyCsrfOrFail();

        $usuarioId = (int) $id;
        $usuario = $this->buscar($usuarioId);

        if ($usuario === null) {
            $this->notFound();

            return;
        }

        $nueva = (string) ($_POST['password'] ?? '');
        $confirmacion = (string) ($_POST['password_confirmacion'] ?? '');

        $errores = [];

        if (mb_strlen($nueva) < self::PASSWORD_MIN) {
            $errores['password'] = 'La contraseña debe tener al menos ' . self::PASSWORD_MIN . ' caracteres.';
        } elseif ($nueva !== $confirmacion) {
            $errores['password'] = 'Las contraseñas no coinciden.';
        }

        if ($errores !== []) {
            $this->view('usuarios.form', [
                'usuario' => $usuario,
                'rolesUsuario' => $this->rolesDeUsuario($usuarioId),
                'instituciones' => $this->instituciones(),
                'dependencias' => $this->dependencias(),
                'roles' => $this->roles(),
                'errores' => [],
                'erroresPassword' => $errores,
            ]);

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE users SET password = :password WHERE id = :id')
            ->execute(['password' => password_hash($nueva, PASSWORD_DEFAULT), 'id' => $usuarioId]);

        // Nunca se registra la contraseña — solo el hecho de que ocurrió.
        $this->registrar('user_password_reset', $usuarioId, 'Contraseña restablecida por un administrador.');

        redirect('/admin/usuarios');
    }

    private function cambiarEstado(string $id, int $activo, string $accion): void
    {
        require_permission('usuarios.gestionar');
        $this->verifyCsrfOrFail();

        $usuarioId = (int) $id;
        $usuario = $this->buscar($usuarioId);

        if ($usuario === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE users SET activo = :activo WHERE id = :id')
            ->execute(['activo' => $activo, 'id' => $usuarioId]);

        $this->registrar($accion, $usuarioId, null);

        redirect('/admin/usuarios');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:list<int>,2:array<string,string>}
     */
    private function validar(array $input, bool $esCreacion): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $institucionId = ((string) ($input['institucion_id'] ?? '')) === '' ? null : (int) $input['institucion_id'];
        $dependenciaId = ((string) ($input['dependencia_id'] ?? '')) === '' ? null : (int) $input['dependencia_id'];
        $activo = isset($input['activo']) ? 1 : 0;
        $rolesSeleccionados = array_map('intval', (array) ($input['roles'] ?? []));

        if ($nombre === '' || mb_strlen($nombre) > 150) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 150 caracteres).';
        }

        if ($email === '' || mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errores['email'] = 'Ingrese un correo electrónico válido.';
        }

        if ($esCreacion) {
            $password = (string) ($input['password'] ?? '');

            if (mb_strlen($password) < self::PASSWORD_MIN) {
                $errores['password'] = 'La contraseña debe tener al menos ' . self::PASSWORD_MIN . ' caracteres.';
            }
        }

        if ($institucionId !== null && $this->buscarInstitucion($institucionId) === null) {
            $errores['institucion_id'] = 'Seleccione una institución válida.';
        }

        if ($dependenciaId !== null) {
            if ($institucionId === null || !$this->dependenciaPerteneceAInstitucion($dependenciaId, $institucionId)) {
                $errores['dependencia_id'] = 'Seleccione una dependencia válida de la institución elegida.';
            }
        }

        $rolesValidos = array_column($this->roles(), 'id');

        foreach ($rolesSeleccionados as $rolId) {
            if (!in_array($rolId, $rolesValidos, true)) {
                $errores['roles'] = 'Seleccione roles válidos.';

                break;
            }
        }

        return [
            [
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'nombre' => $nombre,
                'email' => $email,
                'activo' => $activo,
            ],
            $rolesSeleccionados,
            $errores,
        ];
    }

    /**
     * @param list<int> $rolesSeleccionados
     */
    private function sincronizarRoles(\PDO $pdo, int $usuarioId, array $rolesSeleccionados): void
    {
        $pdo->prepare('DELETE FROM usuario_rol WHERE user_id = :user_id')->execute(['user_id' => $usuarioId]);

        if ($rolesSeleccionados === []) {
            return;
        }

        $stmt = $pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)');

        foreach (array_unique($rolesSeleccionados) as $rolId) {
            $stmt->execute(['user_id' => $usuarioId, 'rol_id' => $rolId]);
        }
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $usuario = $stmt->fetch();

        return $usuario === false ? null : $usuario;
    }

    /**
     * @return list<int>
     */
    private function rolesDeUsuario(int $usuarioId): array
    {
        $stmt = Database::getConnection()->prepare('SELECT rol_id FROM usuario_rol WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $usuarioId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function buscarInstitucion(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM instituciones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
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
            "SELECT d.id, d.institucion_id, d.nombre, i.nombre AS institucion_nombre
             FROM dependencias d
             INNER JOIN instituciones i ON i.id = d.institucion_id
             ORDER BY i.nombre ASC, d.nombre ASC"
        )->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function roles(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre, slug FROM roles ORDER BY nombre ASC')
            ->fetchAll();
    }

    private function registrar(string $accion, int $usuarioId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'users', $usuarioId, $descripcion);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Usuario no encontrado.';
    }
}
