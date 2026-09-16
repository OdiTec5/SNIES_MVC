<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Escritura centralizada en `actividad_log`, reutilizable por cualquier
 * controlador/servicio que necesite dejar rastro de una acción sobre una
 * entidad concreta (subject_type/subject_id).
 */
class ActivityLogger
{
    public static function log(
        ?int $userId,
        string $accion,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $descripcion = null
    ): void {
        $stmt = Database::getConnection()->prepare(
            'INSERT INTO actividad_log (user_id, accion, subject_type, subject_id, descripcion, ip)
             VALUES (:user_id, :accion, :subject_type, :subject_id, :descripcion, :ip)'
        );

        $stmt->execute([
            'user_id' => $userId,
            'accion' => $accion,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'descripcion' => $descripcion,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    }
}
