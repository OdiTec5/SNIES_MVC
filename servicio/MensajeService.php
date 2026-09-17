<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Mensajería interna (bandeja de entrada/enviados + avisos automáticos
 * del sistema). remitente_id NULL = mensaje generado por el sistema
 * (se muestra como "Sistema"), sin distinción de tabla ni tipo aparte.
 */
class MensajeService
{
    /**
     * @return list<array<string,mixed>>
     */
    public function recibidos(int $userId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT m.id, m.asunto, m.leido, m.created_at,
                    r.nombre AS remitente_nombre
             FROM mensajes m
             LEFT JOIN users r ON r.id = m.remitente_id
             WHERE m.destinatario_id = :user_id
             ORDER BY m.created_at DESC'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function enviados(int $userId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT m.id, m.asunto, m.leido, m.created_at,
                    d.nombre AS destinatario_nombre
             FROM mensajes m
             INNER JOIN users d ON d.id = m.destinatario_id
             WHERE m.remitente_id = :user_id
             ORDER BY m.created_at DESC'
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    public function encontrar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT m.*, r.nombre AS remitente_nombre, d.nombre AS destinatario_nombre
             FROM mensajes m
             LEFT JOIN users r ON r.id = m.remitente_id
             INNER JOIN users d ON d.id = m.destinatario_id
             WHERE m.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $mensaje = $stmt->fetch();

        return $mensaje === false ? null : $mensaje;
    }

    public function marcarLeido(int $id): void
    {
        Database::getConnection()
            ->prepare('UPDATE mensajes SET leido = 1 WHERE id = :id')
            ->execute(['id' => $id]);
    }

    public function contarNoLeidos(int $userId): int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM mensajes WHERE destinatario_id = :user_id AND leido = 0'
        );
        $stmt->execute(['user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Últimos mensajes recibidos (para el dropdown de la campanita),
     * más recientes primero, sin importar si ya se leyeron o no.
     *
     * @return list<array<string,mixed>>
     */
    public function recientes(int $userId, int $limite = 5): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT m.id, m.asunto, m.leido, m.created_at,
                    r.nombre AS remitente_nombre
             FROM mensajes m
             LEFT JOIN users r ON r.id = m.remitente_id
             WHERE m.destinatario_id = :user_id
             ORDER BY m.created_at DESC
             LIMIT ' . max(1, $limite)
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll();
    }

    public function enviar(?int $remitenteId, int $destinatarioId, string $asunto, string $cuerpo): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO mensajes (remitente_id, destinatario_id, asunto, cuerpo)
             VALUES (:remitente_id, :destinatario_id, :asunto, :cuerpo)'
        )->execute([
            'remitente_id' => $remitenteId,
            'destinatario_id' => $destinatarioId,
            'asunto' => $asunto,
            'cuerpo' => $cuerpo,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function enviarDelSistema(int $destinatarioId, string $asunto, string $cuerpo): int
    {
        return $this->enviar(null, $destinatarioId, $asunto, $cuerpo);
    }
}
