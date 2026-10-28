<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Autorización basada exclusivamente en:
 * users -> usuario_rol -> roles -> rol_permiso -> permisos.
 */
class AuthorizationService
{
    public function hasRole(int $userId, string $roleSlug): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM usuario_rol ur
             INNER JOIN roles r ON r.id = ur.rol_id
             WHERE ur.user_id = :user_id AND r.slug = :slug
             LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'slug' => $roleSlug]);

        return $stmt->fetchColumn() !== false;
    }

    public function hasPermission(int $userId, string $permissionSlug): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT 1
             FROM usuario_rol ur
             INNER JOIN rol_permiso rp ON rp.rol_id = ur.rol_id
             INNER JOIN permisos p ON p.id = rp.permiso_id
             WHERE ur.user_id = :user_id AND p.slug = :slug
             LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'slug' => $permissionSlug]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Roles del usuario, para mostrar en pantalla (p. ej. el dashboard).
     *
     * @return array<int,array{nombre:string,slug:string}>
     */
    public function rolesFor(int $userId): array
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT r.nombre, r.slug
             FROM usuario_rol ur
             INNER JOIN roles r ON r.id = ur.rol_id
             WHERE ur.user_id = :user_id
             ORDER BY r.nombre'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    /**
     * Todos los slugs de permisos del usuario, en una sola consulta —
     * pensado para pantallas que necesitan comprobar varios permisos a
     * la vez (p. ej. la barra de navegación) sin repetir hasPermission()
     * una vez por cada uno.
     *
     * @return list<string>
     */
    public function permissionSlugsFor(int $userId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT DISTINCT p.slug
             FROM usuario_rol ur
             INNER JOIN rol_permiso rp ON rp.rol_id = ur.rol_id
             INNER JOIN permisos p ON p.id = rp.permiso_id
             WHERE ur.user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * IDs de los módulos que el usuario tiene autorizados en el espacio de
     * trabajo operativo: los asignados explícitamente (Sprint 4P — tabla
     * `usuario_modulo`) MÁS los declarados universales (ver
     * MODULOS_UNIVERSALES) — sin esto, "Participante" no aparecería
     * listado en "Mis módulos" para quien no tenga una fila propia, aunque
     * `estaAutorizadoParaModulo()` ya le permitiera entrar por URL directa.
     * El rol admin NO se resuelve aquí: un administrador ve todos los
     * módulos por regla aparte (ver `estaAutorizadoParaModulo()`), no
     * porque tenga filas en esta tabla — así se evita mezclar "para qué
     * módulos tengo una asignación operativa" con "qué puedo hacer por ser
     * admin".
     *
     * @return list<int>
     */
    public function modulosAutorizados(int $userId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT modulo_id FROM usuario_modulo WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        $propios = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        return array_values(array_unique(array_merge($propios, $this->idsModulosUniversales())));
    }

    /**
     * @return list<int>
     */
    private function idsModulosUniversales(): array
    {
        if (self::MODULOS_UNIVERSALES === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count(self::MODULOS_UNIVERSALES), '?'));
        $stmt = Database::getConnection()->prepare("SELECT id FROM modulos WHERE slug IN ({$marcadores})");
        $stmt->execute(self::MODULOS_UNIVERSALES);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Slugs de módulo accesibles por CUALQUIER usuario autenticado, sin
     * necesitar una fila en `usuario_modulo` — Sprint "Simplificación de
     * plantillas, documentación y acceso universal a participantes",
     * sección C: el módulo "Participante" (slug real `participante`) deja
     * de requerir autorización explícita por módulo, igual que ya ocurre
     * para el rol admin. Deliberadamente una lista explícita de UN solo
     * slug, no una regla general para "todos los módulos": los demás
     * módulos siguen exigiendo `usuario_modulo` sin ningún cambio.
     */
    private const MODULOS_UNIVERSALES = ['participante'];

    /**
     * ¿Puede este usuario usar el espacio de trabajo del módulo indicado?
     * Verdadero si tiene el rol admin (los administradores pueden operar
     * cualquier módulo, igual que ya pueden saltarse el horario o acceder
     * a cualquier carga — mismo patrón ya establecido en el proyecto), si
     * el módulo es uno de los declarados universales (ver
     * MODULOS_UNIVERSALES), o si tiene una fila en `usuario_modulo` para
     * ese módulo específico.
     *
     * Esto es INDEPENDIENTE de los permisos globales existentes
     * (modulos.ver, plantillas.ver, etc.): esta comprobación NO sustituye
     * a `require_permission()`, se usa ADEMÁS de ella.
     */
    public function estaAutorizadoParaModulo(int $userId, int $moduloId): bool
    {
        if ($this->hasRole($userId, 'admin')) {
            return true;
        }

        if ($this->esModuloUniversal($moduloId)) {
            return true;
        }

        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM usuario_modulo WHERE user_id = :user_id AND modulo_id = :modulo_id LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'modulo_id' => $moduloId]);

        return $stmt->fetchColumn() !== false;
    }

    private function esModuloUniversal(int $moduloId): bool
    {
        $stmt = Database::getConnection()->prepare('SELECT slug FROM modulos WHERE id = :id');
        $stmt->execute(['id' => $moduloId]);
        $slug = $stmt->fetchColumn();

        return $slug !== false && in_array($slug, self::MODULOS_UNIVERSALES, true);
    }

    /**
     * IDs de usuario que tienen el rol indicado — para marcar visualmente
     * (p. ej. la estrella ⭐) en listados sin consultar fila por fila.
     * Uso EXCLUSIVAMENTE visual: nunca debe emplearse para autorizar una
     * acción (para eso siempre hasPermission()/hasRole()).
     *
     * @return list<int>
     */
    public function idsConRol(string $roleSlug): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT ur.user_id
             FROM usuario_rol ur
             INNER JOIN roles r ON r.id = ur.rol_id
             WHERE r.slug = :slug'
        );
        $stmt->execute(['slug' => $roleSlug]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
