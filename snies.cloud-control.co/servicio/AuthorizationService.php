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
     * Sprint correctivo "Ajustes funcionales..." (ajuste 4): plantillas
     * concretas restringidas a UNA dependencia específica, por nombre REAL
     * de dependencia (nunca un id fijo) — a diferencia de
     * MODULOS_UNIVERSALES (que restringe un MÓDULO completo), esto
     * restringe una PLANTILLA dentro de un módulo que por lo demás sigue
     * siendo de acceso compartido (p. ej. "Empresas de la IES", slug
     * `empresa`, pertenece al módulo universal `participante`: el módulo
     * sigue abierto para todos, pero esa plantilla concreta solo para
     * Admisiones). Lista explícita, aditiva — ninguna otra plantilla
     * existente se ve afectada.
     *
     * @var array<string,string> slug de plantilla => nombre de dependencia
     */
    private const PLANTILLAS_RESTRINGIDAS_POR_DEPENDENCIA = [
        'empresa' => 'Admisiones',
    ];

    /**
     * Sprint 2 "Roles, permisos y acceso a Participantes": lista CERRADA
     * de plantillas que un usuario NO administrador puede usar dentro de
     * ciertos módulos — slug de módulo => slugs de plantilla permitidos.
     * Se identifica por slugs (estables), nunca por nombres visibles ni
     * ids. Un módulo que no figura aquí no tiene esta restricción (el
     * acceso a los demás módulos queda exactamente igual). Dentro de un
     * módulo listado, cualquier plantilla no enumerada — incluida
     * `empresa` ("Empresas de la IES") o una plantilla nueva futura —
     * queda denegada hasta añadirla explícitamente (cierre seguro).
     * Los administradores nunca llegan a esta comprobación (ver el
     * atajo de rol admin al inicio de `estaAutorizadoParaPlantilla()`).
     * Se aplica ADEMÁS de PLANTILLAS_RESTRINGIDAS_POR_DEPENDENCIA, que
     * se conserva sin cambios.
     *
     * @var array<string,list<string>>
     */
    private const PLANTILLAS_PERMITIDAS_POR_MODULO = [
        'participante' => ['participante', 'actualizar'],
    ];

    /**
     * ¿La plantilla está permitida por la lista cerrada de su módulo
     * (PLANTILLAS_PERMITIDAS_POR_MODULO)? Pura, sin consultas ni
     * excepción de administrador: quien la llame decide antes si el
     * usuario es admin. Pública para que el catálogo de solo consulta
     * (`PlantillaCatalogoController::publico()`) oculte lo mismo que el
     * backend deniega, sin duplicar la lista.
     */
    public function plantillaPermitidaPorModulo(?string $moduloSlug, ?string $plantillaSlug): bool
    {
        $permitidas = self::PLANTILLAS_PERMITIDAS_POR_MODULO[(string) $moduloSlug] ?? null;

        if ($permitidas === null) {
            return true;
        }

        return $plantillaSlug !== null && in_array($plantillaSlug, $permitidas, true);
    }

    /**
     * ¿Puede este usuario usar la plantilla indicada (ver, descargar,
     * cargar, prevalidar)? Primero exige lo mismo de siempre —
     * `estaAutorizadoParaModulo()` para el módulo dueño de la plantilla —
     * y ADEMÁS, si esa plantilla concreta está en
     * PLANTILLAS_RESTRINGIDAS_POR_DEPENDENCIA, exige que el usuario
     * pertenezca a la dependencia real indicada (o sea administrador).
     * Única fuente de verdad reutilizada por todos los puntos de acceso
     * (listado, descarga de plantilla oficial, selección para carga,
     * endpoint de carga, prevalidación, consulta de resultados) — ver
     * `estaAutorizadoParaCarga()` para las acciones sobre una carga ya
     * creada.
     */
    public function estaAutorizadoParaPlantilla(int $userId, int $plantillaId): bool
    {
        if ($this->hasRole($userId, 'admin')) {
            return true;
        }

        $plantilla = $this->plantilla($plantillaId);

        if ($plantilla === null) {
            return false;
        }

        if (!$this->estaAutorizadoParaModulo($userId, (int) $plantilla['modulo_id'])) {
            return false;
        }

        // Sprint 2: lista cerrada por módulo (ver PLANTILLAS_PERMITIDAS_POR_MODULO).
        if (!$this->plantillaPermitidaPorModulo($plantilla['modulo_slug'], $plantilla['slug'])) {
            return false;
        }

        $dependenciaRequerida = self::PLANTILLAS_RESTRINGIDAS_POR_DEPENDENCIA[$plantilla['slug']] ?? null;

        if ($dependenciaRequerida === null) {
            return true;
        }

        return $this->usuarioPerteneceADependencia($userId, $dependenciaRequerida);
    }

    /**
     * ¿Puede este usuario acceder a una carga ya creada (ver, descargar
     * el archivo subido, prevalidar, consultar resultados)? Mismo
     * criterio de siempre (dueño, O administrador, O autorizado para el
     * módulo de la plantilla) — AMPLIADO para que, cuando la plantilla de
     * esa carga esté restringida por dependencia (ver
     * PLANTILLAS_RESTRINGIDAS_POR_DEPENDENCIA), el acceso "por módulo
     * compartido" también respete esa restricción. El dueño real de la
     * carga SIEMPRE puede verla (igual que antes): esto nunca le quita
     * acceso a quien ya la creó legítimamente, solo evita que OTRO
     * usuario del mismo módulo universal la vea sin pertenecer a la
     * dependencia exigida.
     *
     * Sprint de seguridad "Corrección de IDOR...", Hallazgo 1 — defecto
     * real encontrado y confirmado en vivo por el pentest (cargas 1831-
     * 1833, institución real id=1, leídas/descargadas por un usuario de
     * OTRA institución): `estaAutorizadoParaModulo()` concede acceso
     * universal a un módulo como `participante` (correcto y deliberado
     * para NAVEGAR ese módulo y consultar su maestro compartido — ver
     * `ParticipanteController`, que NUNCA pasa por aquí), pero antes de
     * este fix esa misma universalidad se "heredaba" sin querer hacia
     * CARGAS ya creadas de cualquier institución, porque
     * `estaAutorizadoParaPlantilla()` (reutilizada más abajo) solo
     * comprobaba el módulo, nunca la institución dueña de la carga en
     * cuestión.
     *
     * Corrección: antes de delegar en la regla de módulo/plantilla (que
     * sigue exactamente igual que antes, universalidad incluida — eso es
     * intencional, ver bloque A del encargo), se exige que el usuario
     * pertenezca a la MISMA institución que la carga. La universalidad de
     * un módulo sigue evitando pedir una fila `usuario_modulo` — pero
     * NUNCA cruza el límite de institución. El dueño real y el
     * administrador quedan exactamente igual que antes (primeras dos
     * condiciones, sin tocar).
     *
     * @param array{id:int|string,user_id:int|string,institucion_id:int|string} $carga
     */
    public function estaAutorizadoParaCarga(int $userId, array $carga): bool
    {
        if ((int) $carga['user_id'] === $userId) {
            return true;
        }

        if ($this->hasRole($userId, 'admin')) {
            return true;
        }

        if (!$this->usuarioPerteneceAInstitucion($userId, (int) $carga['institucion_id'])) {
            return false;
        }

        $plantillaId = $this->plantillaDeCarga((int) $carga['id']);

        return $plantillaId !== null && $this->estaAutorizadoParaPlantilla($userId, $plantillaId);
    }

    /**
     * Límite de institución para `estaAutorizadoParaCarga()` — ver su
     * docblock. Usa la relación REAL `users.institucion_id` (nunca un id
     * fijo en el código), mismo criterio que `usuarioPerteneceADependencia()`
     * ya usa para dependencias.
     */
    private function usuarioPerteneceAInstitucion(int $userId, int $institucionId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM users WHERE id = :user_id AND institucion_id = :institucion_id LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'institucion_id' => $institucionId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{id:int,modulo_id:int,slug:?string,modulo_slug:string}|null
     */
    private function plantilla(int $plantillaId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pl.id, pl.modulo_id, pl.slug, m.slug AS modulo_slug
             FROM plantillas pl
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pl.id = :id'
        );
        $stmt->execute(['id' => $plantillaId]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    private function plantillaDeCarga(int $cargaId): ?int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pl.id
             FROM cargas c
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             WHERE c.id = :id'
        );
        $stmt->execute(['id' => $cargaId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Usa la relación REAL users.dependencia_id -> dependencias.nombre
     * (nunca un id de dependencia fijo en el código) para decidir si el
     * usuario pertenece a la dependencia indicada por nombre.
     */
    private function usuarioPerteneceADependencia(int $userId, string $nombreDependencia): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1
             FROM users u
             INNER JOIN dependencias d ON d.id = u.dependencia_id
             WHERE u.id = :user_id AND d.nombre = :nombre
             LIMIT 1'
        );
        $stmt->execute(['user_id' => $userId, 'nombre' => $nombreDependencia]);

        return $stmt->fetchColumn() !== false;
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
