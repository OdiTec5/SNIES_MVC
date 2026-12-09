<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Acceso a datos y reglas simples de `cargas`: guardar, consultar,
 * cambiar estado, y resolver los catálogos (versiones/periodos/
 * dependencias) que el formulario de carga necesita.
 */
class CargaService
{
    /**
     * @return list<array<string,mixed>>
     */
    public function paraUsuario(int $userId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT c.id, c.nombre_archivo_original, c.created_at,
                    pl.nombre AS plantilla_nombre, pv.version,
                    pe.nombre AS periodo_nombre, e.nombre AS estado_nombre, e.color AS estado_color
             FROM cargas c
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN periodos pe ON pe.id = c.periodo_id
             INNER JOIN estados e ON e.id = c.estado_id
             WHERE c.user_id = :user_id
             ORDER BY c.created_at DESC'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    /**
     * Igual que paraUsuario(), pero sin filtrar por usuario y con el
     * nombre del usuario/institución/dependencia resueltos — solo para
     * la vista administrativa "Todas las cargas" (cada usuario normal
     * solo ve lo suyo vía paraUsuario()).
     *
     * @return list<array<string,mixed>>
     */
    public function paraTodos(): array
    {
        return Database::getConnection()->query(
            'SELECT c.id, c.nombre_archivo_original, c.created_at,
                    u.nombre AS usuario_nombre,
                    i.nombre AS institucion_nombre, d.nombre AS dependencia_nombre,
                    pl.nombre AS plantilla_nombre, pv.version,
                    pe.nombre AS periodo_nombre, e.nombre AS estado_nombre, e.color AS estado_color
             FROM cargas c
             INNER JOIN users u ON u.id = c.user_id
             INNER JOIN instituciones i ON i.id = c.institucion_id
             LEFT JOIN dependencias d ON d.id = c.dependencia_id
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN periodos pe ON pe.id = c.periodo_id
             INNER JOIN estados e ON e.id = c.estado_id
             ORDER BY c.created_at DESC'
        )->fetchAll();
    }

    /**
     * Historial COMPARTIDO de un módulo (Sprint 4P): todas las cargas de
     * ese módulo, de cualquier usuario DE LA MISMA INSTITUCIÓN — a
     * diferencia de paraUsuario(), que solo muestra las propias. El
     * filtrado por módulo autorizado se hace en el controlador
     * (AuthorizationService::estaAutorizadoParaModulo()) antes de llamar a
     * este método, nunca solo en la vista.
     *
     * Sprint de seguridad "...", fase correctiva (IDOR de metadatos): un
     * módulo UNIVERSAL (ver AuthorizationService::MODULOS_UNIVERSALES)
     * concede acceso compartido al MAESTRO de ese módulo (p. ej.
     * Participantes), pero eso nunca debe implicar visibilidad universal
     * de las CARGAS ya diligenciadas de otras instituciones — mismo
     * principio que ya corrigió `AuthorizationService::estaAutorizadoParaCarga()`
     * para el acceso por ID, aplicado aquí al LISTADO. `$institucionId`
     * es obligatorio en la firma (nunca opcional-y-olvidado por accidente):
     * el único caso legítimo de ver todas las instituciones es el
     * administrador, que debe pasar explícitamente `null` desde el
     * controlador — nunca el valor por defecto de un parámetro.
     *
     * @return list<array<string,mixed>>
     */
    public function porModulo(int $moduloId, ?int $institucionId): array
    {
        $sql = 'SELECT c.id, c.nombre_archivo_original, c.created_at, c.user_id,
                    u.nombre AS usuario_nombre,
                    pl.id AS plantilla_id, pl.nombre AS plantilla_nombre, pv.version,
                    pe.nombre AS periodo_nombre, e.nombre AS estado_nombre, e.color AS estado_color
             FROM cargas c
             INNER JOIN users u ON u.id = c.user_id
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN periodos pe ON pe.id = c.periodo_id
             INNER JOIN estados e ON e.id = c.estado_id
             WHERE pl.modulo_id = :modulo_id';
        $parametros = ['modulo_id' => $moduloId];

        if ($institucionId !== null) {
            $sql .= ' AND c.institucion_id = :institucion_id';
            $parametros['institucion_id'] = $institucionId;
        }

        $stmt = Database::getConnection()->prepare($sql . ' ORDER BY c.created_at DESC');
        $stmt->execute($parametros);

        return $stmt->fetchAll();
    }

    /**
     * Igual que porModulo(), pero acotado a una única plantilla — para que
     * cada tarjeta del espacio de trabajo (sprint "Simplificación de
     * plantillas...") pueda ofrecer su propio historial, sin mostrar las
     * cargas de las demás plantillas del módulo. El filtrado por módulo
     * autorizado sigue haciéndose en el controlador, igual que porModulo().
     * Mismo filtro obligatorio por institución que porModulo() — ver su
     * docblock.
     *
     * @return list<array<string,mixed>>
     */
    public function porPlantilla(int $plantillaId, ?int $institucionId): array
    {
        $sql = 'SELECT c.id, c.nombre_archivo_original, c.created_at, c.user_id,
                    u.nombre AS usuario_nombre,
                    pl.nombre AS plantilla_nombre, pv.version,
                    pe.nombre AS periodo_nombre, e.nombre AS estado_nombre, e.color AS estado_color
             FROM cargas c
             INNER JOIN users u ON u.id = c.user_id
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN periodos pe ON pe.id = c.periodo_id
             INNER JOIN estados e ON e.id = c.estado_id
             WHERE pl.id = :plantilla_id';
        $parametros = ['plantilla_id' => $plantillaId];

        if ($institucionId !== null) {
            $sql .= ' AND c.institucion_id = :institucion_id';
            $parametros['institucion_id'] = $institucionId;
        }

        $stmt = Database::getConnection()->prepare($sql . ' ORDER BY c.created_at DESC');
        $stmt->execute($parametros);

        return $stmt->fetchAll();
    }

    /**
     * Igual que versionesDisponiblesPorModulo(), pero acotado a una única
     * plantilla — para que el formulario de carga abierto desde una
     * tarjeta específica solo ofrezca las versiones de ESA plantilla,
     * nunca las de otra plantilla del mismo módulo.
     *
     * @return list<array<string,mixed>>
     */
    public function versionesDisponiblesPorPlantilla(int $plantillaId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pv.id, pv.version, pl.id AS plantilla_id, pl.nombre AS plantilla_nombre
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.activa = 1 AND pl.activa = 1 AND m.activo = 1 AND pl.id = :plantilla_id
             ORDER BY pv.version ASC'
        );
        $stmt->execute(['plantilla_id' => $plantillaId]);

        return $stmt->fetchAll();
    }

    /**
     * Igual que versionesDisponibles(), pero acotado a un único módulo —
     * para el formulario de carga del espacio de trabajo (Sprint 4P), que
     * solo debe ofrecer plantillas del módulo que se está usando.
     *
     * @return list<array<string,mixed>>
     */
    public function versionesDisponiblesPorModulo(int $moduloId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pv.id, pv.version, pl.id AS plantilla_id, pl.nombre AS plantilla_nombre
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.activa = 1 AND pl.activa = 1 AND m.activo = 1 AND m.id = :modulo_id
             ORDER BY pl.nombre ASC, pv.version ASC'
        );
        $stmt->execute(['modulo_id' => $moduloId]);

        return $stmt->fetchAll();
    }

    /**
     * Igual que versionesDisponibles(), pero acotado a varios módulos a
     * la vez (Sprint 4P.2) — para el formulario GENERAL de carga
     * (`/cargas/crear`) cuando lo usa un usuario ordinario: debe ofrecer
     * solo las plantillas de los módulos que tiene autorizados, no todas
     * las del sistema. Una lista vacía de módulos devuelve una lista
     * vacía de versiones (no se interpreta como "sin filtro").
     *
     * @param list<int> $moduloIds
     * @return list<array<string,mixed>>
     */
    public function versionesDisponiblesEnModulos(array $moduloIds): array
    {
        if ($moduloIds === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($moduloIds), '?'));
        $stmt = Database::getConnection()->prepare(
            "SELECT pv.id, pv.version, pl.id AS plantilla_id, pl.nombre AS plantilla_nombre
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.activa = 1 AND pl.activa = 1 AND m.activo = 1 AND m.id IN ({$marcadores})
             ORDER BY pl.nombre ASC, pv.version ASC"
        );
        $stmt->execute($moduloIds);

        return $stmt->fetchAll();
    }

    /**
     * Resuelve el modulo_id real de una VERSIÓN de plantilla (Sprint
     * 4P.2) — análogo a moduloDeCarga(), pero a partir de
     * plantilla_version_id directamente. Lo usan tanto CargaController
     * (para validar en el servidor, sin confiar en el formulario, que la
     * versión elegida pertenece a un módulo autorizado) como
     * PlantillaVersionController (para proteger la descarga de la
     * plantilla oficial).
     */
    public function moduloDeVersion(int $versionId): ?int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pl.modulo_id
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             WHERE pv.id = :id'
        );
        $stmt->execute(['id' => $versionId]);
        $moduloId = $stmt->fetchColumn();

        return $moduloId === false ? null : (int) $moduloId;
    }

    /**
     * Igual que buscarVersionDisponible(), pero además exige que la
     * versión pertenezca al módulo indicado — evita que alguien envíe,
     * manipulando el formulario, el ID de una versión de OTRO módulo al
     * que no está autorizado (Sprint 4P, independencia entre módulos).
     */
    public function buscarVersionDisponibleEnModulo(int $id, int $moduloId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pv.id, pl.id AS plantilla_id
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.id = :id AND pv.activa = 1 AND pl.activa = 1 AND m.activo = 1 AND m.id = :modulo_id'
        );
        $stmt->execute(['id' => $id, 'modulo_id' => $moduloId]);
        $version = $stmt->fetch();

        return $version === false ? null : $version;
    }

    /**
     * Resuelve el plantilla_id real de una VERSIÓN (Ajuste 4, sprint
     * correctivo "Ajustes funcionales..."): análogo a moduloDeVersion(),
     * usado por los controladores para comprobar
     * AuthorizationService::estaAutorizadoParaPlantilla() en el servidor
     * antes de aceptar una carga — nunca confiando en el valor del
     * formulario.
     */
    public function plantillaDeVersion(int $versionId): ?int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pl.id
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             WHERE pv.id = :id'
        );
        $stmt->execute(['id' => $versionId]);
        $plantillaId = $stmt->fetchColumn();

        return $plantillaId === false ? null : (int) $plantillaId;
    }

    /**
     * Resuelve el modulo_id real de una carga, a partir de su versión de
     * plantilla — usado por los controles de acceso del espacio de
     * trabajo (Sprint 4P) para decidir si un usuario puede ver/descargar
     * una carga de un módulo al que está autorizado, aunque no sea suyo.
     */
    public function moduloDeCarga(int $cargaId): ?int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pl.modulo_id
             FROM cargas c
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             WHERE c.id = :id'
        );
        $stmt->execute(['id' => $cargaId]);
        $moduloId = $stmt->fetchColumn();

        return $moduloId === false ? null : (int) $moduloId;
    }

    public function encontrar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM cargas WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $carga = $stmt->fetch();

        return $carga === false ? null : $carga;
    }

    /**
     * Igual que encontrar(), pero con el contexto (plantilla/versión/
     * periodo/estado) ya resuelto para no repetir joins en el controlador.
     */
    public function encontrarConDetalle(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT c.*, pl.nombre AS plantilla_nombre, pl.slug AS plantilla_slug,
                    pv.version, pv.archivo_path AS plantilla_archivo_path,
                    pe.nombre AS periodo_nombre, pe.anio AS periodo_anio,
                    pe.semestre AS periodo_semestre, e.nombre AS estado_nombre,
                    m.slug AS modulo_slug
             FROM cargas c
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             INNER JOIN periodos pe ON pe.id = c.periodo_id
             INNER JOIN estados e ON e.id = c.estado_id
             WHERE c.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $carga = $stmt->fetch();

        return $carga === false ? null : $carga;
    }

    /**
     * Versiones activas de plantillas activas de módulos activos, listas
     * para el <select> del formulario de carga (una opción = plantilla +
     * versión ya emparejadas, para no requerir un segundo <select> en
     * cascada ni JavaScript/AJAX).
     *
     * @return list<array<string,mixed>>
     */
    public function versionesDisponibles(): array
    {
        return Database::getConnection()->query(
            'SELECT pv.id, pv.version, pl.nombre AS plantilla_nombre
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.activa = 1 AND pl.activa = 1 AND m.activo = 1
             ORDER BY pl.nombre ASC, pv.version ASC'
        )->fetchAll();
    }

    public function buscarVersionDisponible(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT pv.id
             FROM plantilla_versiones pv
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
             INNER JOIN modulos m ON m.id = pl.modulo_id
             WHERE pv.id = :id AND pv.activa = 1 AND pl.activa = 1 AND m.activo = 1'
        );
        $stmt->execute(['id' => $id]);
        $version = $stmt->fetch();

        return $version === false ? null : $version;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function periodosActivos(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre FROM periodos WHERE activo = 1 ORDER BY nombre ASC')
            ->fetchAll();
    }

    public function buscarPeriodoActivo(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM periodos WHERE id = :id AND activo = 1');
        $stmt->execute(['id' => $id]);
        $periodo = $stmt->fetch();

        return $periodo === false ? null : $periodo;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function dependenciasDeInstitucion(int $institucionId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, nombre FROM dependencias WHERE institucion_id = :institucion_id AND activo = 1 ORDER BY nombre ASC'
        );
        $stmt->execute(['institucion_id' => $institucionId]);

        return $stmt->fetchAll();
    }

    public function dependenciaPerteneceAInstitucion(int $dependenciaId, int $institucionId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM dependencias WHERE id = :id AND institucion_id = :institucion_id AND activo = 1'
        );
        $stmt->execute(['id' => $dependenciaId, 'institucion_id' => $institucionId]);

        return $stmt->fetchColumn() !== false;
    }

    public function buscarEstadoPorNombre(string $nombre): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id, nombre FROM estados WHERE nombre = :nombre');
        $stmt->execute(['nombre' => $nombre]);
        $estado = $stmt->fetch();

        return $estado === false ? null : $estado;
    }

    /**
     * @param array<string,mixed> $datos
     */
    public function crear(array $datos): int
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre_archivo_original, :archivo_path, :mime_type, :tamano_bytes, :hash)'
        );
        $stmt->execute($datos);

        return (int) $pdo->lastInsertId();
    }

    public function actualizarEstado(int $cargaId, int $estadoId): void
    {
        Database::getConnection()
            ->prepare('UPDATE cargas SET estado_id = :estado_id WHERE id = :id')
            ->execute(['estado_id' => $estadoId, 'id' => $cargaId]);
    }
}
