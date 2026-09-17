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
                    pe.nombre AS periodo_nombre, e.nombre AS estado_nombre
             FROM cargas c
             INNER JOIN plantilla_versiones pv ON pv.id = c.plantilla_version_id
             INNER JOIN plantillas pl ON pl.id = pv.plantilla_id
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
