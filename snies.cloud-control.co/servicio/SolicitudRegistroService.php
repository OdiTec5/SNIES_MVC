<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Registro público con aprobación (Sprint "Consolidación de gestión de
 * usuarios"). Una solicitud NUNCA es una cuenta: vive únicamente en
 * `solicitudes_registro` hasta que un administrador la aprueba, momento
 * en el que se crea la fila real en `users` con el rol predeterminado
 * `operador` (Sprint 2) y SIN módulos — los módulos, y cualquier cambio
 * de rol, se asignan después en un paso separado (ver UsuarioController)
 * — y queda enlazada vía `usuario_creado_id`.
 *
 * La contraseña se hashea en el momento de la solicitud (nunca se
 * guarda en texto plano) para no tener que volver a pedirla al aprobar.
 */
class SolicitudRegistroService
{
    public const ESTADO_PENDIENTE = 'pendiente';
    public const ESTADO_APROBADA = 'aprobada';
    public const ESTADO_RECHAZADA = 'rechazada';

    /**
     * Sprint 2: rol asignado automáticamente a toda cuenta creada al
     * aprobar una solicitud. Se busca por slug (UNIQUE en `roles`),
     * nunca por un id fijo que puede variar entre entornos.
     */
    public const ROL_PREDETERMINADO = 'operador';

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
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>} [valores, errores]
     */
    public function validar(array $input): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $institucionId = ((string) ($input['institucion_id'] ?? '')) === '' ? null : (int) $input['institucion_id'];
        $dependenciaId = ((string) ($input['dependencia_id'] ?? '')) === '' ? null : (int) $input['dependencia_id'];
        $mensaje = trim((string) ($input['mensaje'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $confirmacion = (string) ($input['password_confirmacion'] ?? '');

        if ($nombre === '' || mb_strlen($nombre) > 150) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 150 caracteres).';
        }

        if ($email === '' || mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errores['email'] = 'Ingrese un correo electrónico válido.';
        }

        if ($institucionId === null || $this->buscarInstitucion($institucionId) === null) {
            $errores['institucion_id'] = 'Seleccione una institución válida.';
        }

        if ($dependenciaId !== null
            && ($institucionId === null || !$this->dependenciaPerteneceAInstitucion($dependenciaId, $institucionId))) {
            $errores['dependencia_id'] = 'Seleccione una dependencia válida de la institución elegida.';
        }

        if (mb_strlen($password) < self::PASSWORD_MIN) {
            $errores['password'] = 'La contraseña debe tener al menos ' . self::PASSWORD_MIN . ' caracteres.';
        } elseif ($password !== $confirmacion) {
            $errores['password'] = 'Las contraseñas no coinciden.';
        }

        if (mb_strlen($mensaje) > 1000) {
            $errores['mensaje'] = 'El mensaje es demasiado largo (máx. 1000 caracteres).';
        }

        return [
            [
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'nombre' => $nombre,
                'email' => $email,
                'password' => $password,
                'mensaje' => $mensaje === '' ? null : $mensaje,
            ],
            $errores,
        ];
    }

    /**
     * Política explícita de duplicados: no se crea una solicitud nueva si
     * el correo ya tiene una cuenta real (activa o no) o ya tiene una
     * solicitud pendiente sin resolver. Una solicitud previa rechazada sí
     * permite volver a solicitar. El llamador debe mostrar el MISMO
     * mensaje de éxito en todos los casos (no revelar cuál aplicó).
     */
    public function existeCuentaOSolicitudPendiente(string $email): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);

        if ($stmt->fetchColumn() !== false) {
            return true;
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM solicitudes_registro WHERE email = :email AND estado = :pendiente LIMIT 1'
        );
        $stmt->execute(['email' => $email, 'pendiente' => self::ESTADO_PENDIENTE]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string,mixed> $valores Resultado de validar().
     */
    public function crear(array $valores): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO solicitudes_registro (institucion_id, dependencia_id, nombre, email, password, mensaje, estado)
             VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, :mensaje, :estado)'
        )->execute([
            'institucion_id' => $valores['institucion_id'],
            'dependencia_id' => $valores['dependencia_id'],
            'nombre' => $valores['nombre'],
            'email' => $valores['email'],
            'password' => password_hash($valores['password'], PASSWORD_DEFAULT),
            'mensaje' => $valores['mensaje'],
            'estado' => self::ESTADO_PENDIENTE,
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listar(): array
    {
        return Database::getConnection()->query(
            "SELECT s.id, s.nombre, s.email, s.mensaje, s.estado, s.motivo_rechazo, s.created_at,
                    s.revisado_at, s.usuario_creado_id,
                    i.nombre AS institucion_nombre, d.nombre AS dependencia_nombre,
                    ru.nombre AS revisor_nombre
             FROM solicitudes_registro s
             LEFT JOIN instituciones i ON i.id = s.institucion_id
             LEFT JOIN dependencias d ON d.id = s.dependencia_id
             LEFT JOIN users ru ON ru.id = s.revisado_por
             ORDER BY (s.estado = 'pendiente') DESC, s.created_at DESC"
        )->fetchAll();
    }

    public function contarPendientes(): int
    {
        return (int) Database::getConnection()
            ->query("SELECT COUNT(*) FROM solicitudes_registro WHERE estado = 'pendiente'")
            ->fetchColumn();
    }

    public function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM solicitudes_registro WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $solicitud = $stmt->fetch();

        return $solicitud === false ? null : $solicitud;
    }

    /**
     * Aprueba una solicitud pendiente: crea la cuenta (activa, con el rol
     * ROL_PREDETERMINADO y SIN módulos — los módulos siguen siendo un
     * paso aparte y explícito del administrador) y enlaza la solicitud
     * con el nuevo usuario. Todo ocurre en UNA transacción: cuenta, rol
     * y estado de la solicitud se confirman juntos o no se confirma nada.
     * Devuelve el id del usuario creado, o null si la solicitud no
     * existe o ya fue resuelta (no se puede aprobar dos veces).
     *
     * @param array<string,mixed> $admin
     * @throws \DomainException si no existe el rol ROL_PREDETERMINADO —
     *         la transacción se revierte y la solicitud sigue pendiente.
     */
    public function aprobar(int $solicitudId, array $admin): ?int
    {
        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT * FROM solicitudes_registro WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $solicitudId]);
            $solicitud = $stmt->fetch();

            if ($solicitud === false || $solicitud['estado'] !== self::ESTADO_PENDIENTE) {
                $pdo->rollBack();

                return null;
            }

            $stmt = $pdo->prepare('SELECT id FROM roles WHERE slug = :slug');
            $stmt->execute(['slug' => self::ROL_PREDETERMINADO]);
            $rolId = $stmt->fetchColumn();

            if ($rolId === false) {
                // El catch de abajo revierte la transacción y relanza.
                throw new \DomainException(
                    'No se puede aprobar la solicitud: no existe el rol "' . self::ROL_PREDETERMINADO
                    . '" en el sistema. Contacte al administrador del sistema.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO users (institucion_id, dependencia_id, nombre, email, password, activo)
                 VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, 1)'
            );
            $stmt->execute([
                'institucion_id' => $solicitud['institucion_id'],
                'dependencia_id' => $solicitud['dependencia_id'],
                'nombre' => $solicitud['nombre'],
                'email' => $solicitud['email'],
                'password' => $solicitud['password'],
            ]);
            $usuarioId = (int) $pdo->lastInsertId();

            $pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
                ->execute(['user_id' => $usuarioId, 'rol_id' => (int) $rolId]);

            $pdo->prepare(
                'UPDATE solicitudes_registro
                 SET estado = :estado, revisado_por = :revisado_por, revisado_at = NOW(), usuario_creado_id = :usuario_creado_id
                 WHERE id = :id'
            )->execute([
                'estado' => self::ESTADO_APROBADA,
                'revisado_por' => (int) $admin['id'],
                'usuario_creado_id' => $usuarioId,
                'id' => $solicitudId,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        ActivityLogger::log(
            (int) $admin['id'],
            'solicitud_registro_aprobada',
            'users',
            $usuarioId,
            'Solicitud de registro #' . $solicitudId . ' aprobada; cuenta creada para "' . $solicitud['nombre'] . '" con rol "'
                . self::ROL_PREDETERMINADO . '".'
        );

        return $usuarioId;
    }

    /**
     * @param array<string,mixed> $admin
     */
    public function rechazar(int $solicitudId, array $admin, ?string $motivo): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT estado FROM solicitudes_registro WHERE id = :id');
        $stmt->execute(['id' => $solicitudId]);
        $estadoActual = $stmt->fetchColumn();

        if ($estadoActual !== self::ESTADO_PENDIENTE) {
            return false;
        }

        $pdo->prepare(
            'UPDATE solicitudes_registro
             SET estado = :estado, revisado_por = :revisado_por, revisado_at = NOW(), motivo_rechazo = :motivo
             WHERE id = :id'
        )->execute([
            'estado' => self::ESTADO_RECHAZADA,
            'revisado_por' => (int) $admin['id'],
            'motivo' => $motivo,
            'id' => $solicitudId,
        ]);

        ActivityLogger::log(
            (int) $admin['id'],
            'solicitud_registro_rechazada',
            'solicitudes_registro',
            $solicitudId,
            $motivo === null ? null : ('Motivo: ' . $motivo)
        );

        return true;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function instituciones(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre FROM instituciones WHERE activo = 1 ORDER BY nombre ASC')
            ->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function dependencias(): array
    {
        return Database::getConnection()->query(
            "SELECT d.id, d.institucion_id, d.nombre, i.nombre AS institucion_nombre
             FROM dependencias d
             INNER JOIN instituciones i ON i.id = d.institucion_id
             WHERE d.activo = 1
             ORDER BY i.nombre ASC, d.nombre ASC"
        )->fetchAll();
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
}
