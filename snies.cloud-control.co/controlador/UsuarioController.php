<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\ImpersonacionService;
use Servicio\SolicitudRegistroService;

class UsuarioController extends Controller
{
    /**
     * Corrección puntual "Unificación de longitud mínima de contraseña":
     * mínimo unificado en 8 caracteres en los 4 procesos de creación/
     * modificación/recuperación de contraseña del proyecto — ver el
     * mismo comentario en PerfilController.php para el porqué. Nunca se
     * tocan contraseñas ya existentes ni se fuerza un restablecimiento
     * masivo.
     */
    private const PASSWORD_MIN = 8;

    /**
     * Gestión de usuarios (Sprint "Gestión integral de usuarios..."):
     * listado con búsqueda (nombre/correo) y filtros (estado, rol) vía
     * querystring — mismo patrón ya usado por ActividadController::index().
     * No se inventan columnas nuevas: `total_modulos` es un conteo real
     * sobre `usuario_modulo` (Sprint 4P), ya existente.
     */
    public function index(): void
    {
        require_permission('usuarios.ver');

        $q = trim((string) ($_GET['q'] ?? ''));
        $estadoFiltro = (string) ($_GET['estado'] ?? '');
        $rolFiltro = ((string) ($_GET['rol'] ?? '')) === '' ? null : (int) $_GET['rol'];

        $condiciones = [];
        $parametros = [];

        if ($q !== '') {
            // PDO::ATTR_EMULATE_PREPARES está en false (Nucleo\Database): el
            // protocolo nativo de MySQL no permite reutilizar el mismo
            // marcador con nombre dos veces en una misma consulta — exige un
            // marcador distinto por cada aparición, aunque el valor sea el
            // mismo (mismo patrón ya usado en ParticipanteController, que
            // usa :q1/:q2/:q3/:q4 para sus propias condiciones repetidas).
            // Antes de este fix, reutilizar ":q" dos veces lanzaba
            // SQLSTATE[HY093] "Invalid parameter number" en cada búsqueda.
            $condiciones[] = '(u.nombre LIKE :q1 OR u.email LIKE :q2)';
            $parametros['q1'] = '%' . $q . '%';
            $parametros['q2'] = '%' . $q . '%';
        }

        if ($estadoFiltro === '1' || $estadoFiltro === '0') {
            $condiciones[] = 'u.activo = :estado';
            $parametros['estado'] = (int) $estadoFiltro;
        }

        if ($rolFiltro !== null) {
            $condiciones[] = 'u.id IN (SELECT user_id FROM usuario_rol WHERE rol_id = :rol_id)';
            $parametros['rol_id'] = $rolFiltro;
        }

        $where = $condiciones === [] ? '' : ('WHERE ' . implode(' AND ', $condiciones));

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            "SELECT u.id, u.nombre, u.email, u.activo, u.created_at,
                    i.nombre AS institucion_nombre, d.nombre AS dependencia_nombre,
                    GROUP_CONCAT(DISTINCT r.nombre ORDER BY r.nombre SEPARATOR ', ') AS roles_nombres,
                    (SELECT COUNT(*) FROM usuario_modulo um WHERE um.user_id = u.id) AS total_modulos
             FROM users u
             LEFT JOIN instituciones i ON i.id = u.institucion_id
             LEFT JOIN dependencias d ON d.id = u.dependencia_id
             LEFT JOIN usuario_rol ur ON ur.user_id = u.id
             LEFT JOIN roles r ON r.id = ur.rol_id
             {$where}
             GROUP BY u.id, u.nombre, u.email, u.activo, u.created_at, i.nombre, d.nombre
             ORDER BY u.nombre ASC"
        );
        $stmt->execute($parametros);
        $usuarios = $stmt->fetchAll();

        $authz = new AuthorizationService();
        $idsAdmin = array_flip($authz->idsConRol('admin'));

        $usuarioActual = (new AuthService())->user();
        $esAdminActual = $usuarioActual !== null && $authz->hasRole((int) $usuarioActual['id'], 'admin');
        $idUsuarioActual = $usuarioActual !== null ? (int) $usuarioActual['id'] : null;

        $this->view('usuarios.index', [
            'usuarios' => $usuarios,
            'idsAdmin' => $idsAdmin,
            'roles' => $this->roles(),
            'filtros' => ['q' => $q, 'estado' => $estadoFiltro, 'rol' => $rolFiltro],
            'esAdminActual' => $esAdminActual,
            'idUsuarioActual' => $idUsuarioActual,
            'totalSolicitudesPendientes' => (new SolicitudRegistroService())->contarPendientes(),
            // Elegible para impersonación = activo y sin rol admin, mismo
            // criterio real que ImpersonacionService::elegible() — se
            // recalcula aquí solo para decidir qué botón mostrar; el
            // servidor vuelve a verificarlo de forma independiente en
            // ImpersonacionController::iniciar().
            'idsElegiblesImpersonar' => array_flip(array_map(
                static fn (array $u): int => (int) $u['id'],
                array_filter(
                    $usuarios,
                    static fn (array $u): bool => ((int) $u['activo']) === 1 && !isset($idsAdmin[(int) $u['id']])
                )
            )),
            // Elegible para eliminación física = no es la propia cuenta y
            // no tiene rol admin (ver eliminar() — el servidor vuelve a
            // comprobar ambas cosas de forma independiente; esto solo
            // decide qué botón mostrar).
            'idsEliminables' => array_flip(array_map(
                static fn (array $u): int => (int) $u['id'],
                array_filter(
                    $usuarios,
                    static fn (array $u): bool => (int) $u['id'] !== $idUsuarioActual && !isset($idsAdmin[(int) $u['id']])
                )
            )),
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

        if ($this->bloquearSiImpersonando()) {
            return;
        }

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
            // Fase 4 del sprint: desde la misma ficha se consultan los
            // permisos EFECTIVOS reales (derivados de los roles guardados,
            // vía AuthorizationService — nunca una lista aparte que se
            // pueda desincronizar) y se administran los módulos
            // autorizados (usuario_modulo), sin salir a otra pantalla.
            'permisosEfectivos' => (new AuthorizationService())->permissionSlugsFor((int) $usuario['id']),
            'modulosDisponibles' => $this->modulos(),
            'modulosUsuario' => $this->modulosDeUsuario((int) $usuario['id']),
            'mensajeAprobado' => isset($_GET['aprobado']),
        ]);
    }

    public function update(string $id): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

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

        if ($this->bloquearSiImpersonando()) {
            return;
        }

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

        // SEC-003: todas las sesiones del usuario afectado quedan invalidadas
        // (su huella cambió). Si el administrador restablece su PROPIA
        // contraseña, conserva la sesión actual, igual que desde "Mi perfil".
        $auth = new AuthService();

        if ((int) (($auth->user() ?? [])['id'] ?? 0) === $usuarioId) {
            $auth->renovarSesionTrasCambioDeContrasena();
        }

        // Nunca se registra la contraseña — solo el hecho de que ocurrió.
        $this->registrar('user_password_reset', $usuarioId, 'Contraseña restablecida por un administrador.');

        redirect('/admin/usuarios');
    }

    /**
     * Módulos autorizados (usuario_modulo) desde la ficha del usuario —
     * misma tabla y mismo patrón "borrar todo e insertar lo marcado" que
     * ya usa ModuloController::asignarUsuarios() para la dirección
     * inversa (desde el módulo, qué usuarios). Esto NUNCA otorga
     * permisos globales: solo habilita el espacio de trabajo operativo
     * del módulo (ver AuthorizationService::estaAutorizadoParaModulo()).
     */
    public function sincronizarModulos(string $id): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        $usuarioId = (int) $id;

        if ($this->buscar($usuarioId) === null) {
            $this->notFound();

            return;
        }

        $modulosSeleccionados = array_map('intval', $_POST['modulos'] ?? []);

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $pdo->prepare('DELETE FROM usuario_modulo WHERE user_id = :user_id')
                ->execute(['user_id' => $usuarioId]);

            if ($modulosSeleccionados !== []) {
                $stmt = $pdo->prepare(
                    'INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)'
                );

                foreach (array_unique($modulosSeleccionados) as $moduloId) {
                    $stmt->execute(['user_id' => $usuarioId, 'modulo_id' => $moduloId]);
                }
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        $this->registrar('user_modulos_actualizados', $usuarioId, count($modulosSeleccionados) . ' módulo(s) autorizado(s).');

        redirect('/admin/usuarios/' . $usuarioId . '/editar');
    }

    /**
     * Eliminación física (Fase 3 del sprint). Solo procede cuando es
     * realmente segura: ni es la propia cuenta, ni tiene rol admin
     * (única jerarquía de privilegio real del proyecto — ver
     * ImpersonacionService), y no existen referencias históricas reales
     * (cargas, mensajes) que se perderían como efecto colateral. Cuando
     * alguna de esas referencias existe, se informa el motivo y NO se
     * ejecuta ningún borrado parcial ni se recurre a CASCADE para
     * forzarlo: la alternativa es desactivar la cuenta (acción ya
     * existente, claramente distinta de esta).
     */
    public function eliminar(string $id): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

        $this->verifyCsrfOrFail();

        $usuarioId = (int) $id;
        $usuario = $this->buscar($usuarioId);

        if ($usuario === null) {
            $this->notFound();

            return;
        }

        $actual = (new AuthService())->user();

        if ($actual !== null && (int) $actual['id'] === $usuarioId) {
            http_response_code(403);
            echo 'No puede eliminar su propia cuenta.';

            return;
        }

        if ((new AuthorizationService())->hasRole($usuarioId, 'admin')) {
            http_response_code(403);
            echo 'No se puede eliminar una cuenta con rol administrador.';

            return;
        }

        $pdo = Database::getConnection();

        // Única razón real que impide eliminar: `cargas.user_id` tiene
        // ON DELETE RESTRICT (ver database/schema.sql) — borrar perdería
        // la trazabilidad de reportes SNIES ya presentados, así que el
        // DELETE de abajo fallaría de todas formas. Se comprueba antes
        // para dar un mensaje claro en vez de un error técnico de BD.
        $stmtCargas = $pdo->prepare('SELECT COUNT(*) FROM cargas WHERE user_id = :id');
        $stmtCargas->execute(['id' => $usuarioId]);
        $totalCargas = (int) $stmtCargas->fetchColumn();

        if ($totalCargas > 0) {
            http_response_code(409);
            echo 'No se puede eliminar: tiene ' . $totalCargas . ' carga(s) asociada(s) que deben '
                . 'conservarse para la trazabilidad de reportes SNIES. Use "Desactivar" en su lugar.';

            return;
        }

        // Los mensajes YA NO bloquean la eliminación: a diferencia de
        // `cargas`, `mensajes` no tiene ON DELETE RESTRICT — el esquema
        // ya define qué hacer con ellos (fk_mensajes_destinatario: ON
        // DELETE CASCADE; fk_mensajes_remitente: ON DELETE SET NULL), así
        // que eliminar al usuario es una operación segura y reversible
        // solo mediante el respaldo, no un error de integridad. Solo se
        // cuentan aquí (ANTES del DELETE) para informar en el registro de
        // actividad cuántos se vieron afectados.
        $stmtMensajes = $pdo->prepare(
            'SELECT COUNT(*) FROM mensajes WHERE remitente_id = :id1 OR destinatario_id = :id2'
        );
        $stmtMensajes->execute(['id1' => $usuarioId, 'id2' => $usuarioId]);
        $totalMensajes = (int) $stmtMensajes->fetchColumn();

        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $usuarioId]);

        $this->registrar(
            'user_deleted',
            $usuarioId,
            'Usuario "' . $usuario['nombre'] . '" (' . $usuario['email'] . ') eliminado permanentemente.'
                . ($totalMensajes > 0
                    ? ' ' . $totalMensajes . ' mensaje(s) asociado(s) se vieron afectados (eliminados o sin remitente) por cascada de la base de datos.'
                    : '')
        );

        redirect('/admin/usuarios');
    }

    private function cambiarEstado(string $id, int $activo, string $accion): void
    {
        require_permission('usuarios.gestionar');

        if ($this->bloquearSiImpersonando()) {
            return;
        }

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

    /**
     * @return list<array<string,mixed>>
     */
    private function modulos(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre, activo FROM modulos ORDER BY orden ASC, nombre ASC')
            ->fetchAll();
    }

    /**
     * @return list<int>
     */
    private function modulosDeUsuario(int $usuarioId): array
    {
        $stmt = Database::getConnection()->prepare('SELECT modulo_id FROM usuario_modulo WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $usuarioId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function registrar(string $accion, int $usuarioId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'users', $usuarioId, $descripcion);
    }

    /**
     * Guarda de seguridad explícita (sprint de impersonación, sección 4.4):
     * una sesión impersonada nunca debe poder crear/editar cuentas,
     * cambiar roles o restablecer contraseñas — ni siquiera si el rol real
     * del usuario objetivo tuviera por error el permiso
     * 'usuarios.gestionar'. No se confía solo en el permiso del objetivo.
     */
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
        echo 'Usuario no encontrado.';
    }
}
