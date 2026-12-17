<?php

declare(strict_types=1);

namespace Servicio\Participantes;

use PDO;

/**
 * INC-PROD-002: exclusión mutua de TODAS las escrituras del maestro de
 * Participantes hechas por PVS (incorporación desde la plantilla oficial,
 * registro y edición manual, importación nacional). La UNIQUE KEY de la
 * tabla no protege las filas globales (`institucion_id` NULL, ver
 * database/schema.sql), así que la comprobación «¿existe?» y la escritura
 * deben ocurrir sin que otra escritura se intercale.
 *
 * Usa un bloqueo con nombre de MariaDB/MySQL (`GET_LOCK`), propio de la
 * sesión: se adquiere ANTES de consultar, se mantiene durante toda la
 * transacción y se libera siempre, también si hay una excepción. Si no se
 * obtiene en `ESPERA_SEGUNDOS`, no se ejecuta nada. No cambia el esquema.
 * Una escritura hecha fuera de PVS (consola SQL) no pasa por aquí.
 */
final class BloqueoMaestroParticipantes
{
    public const NOMBRE = 'pvs_maestro_participantes';

    public const ESPERA_SEGUNDOS = 10;

    public const MENSAJE_OCUPADO = 'El maestro de Participantes está siendo actualizado por otra operación. Intente de nuevo en unos minutos.';

    /**
     * Ejecuta `$operacion` dentro de una transacción, con el bloqueo tomado.
     *
     * @template T
     * @param callable(PDO): T $operacion
     * @return T
     * @throws MaestroParticipantesOcupado si no se obtiene el bloqueo
     */
    public static function ejecutar(PDO $pdo, callable $operacion, int $espera = self::ESPERA_SEGUNDOS): mixed
    {
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([self::NOMBRE, $espera]);

        if ((int) $stmt->fetchColumn() !== 1) {
            throw new MaestroParticipantesOcupado(self::MENSAJE_OCUPADO);
        }

        try {
            $pdo->beginTransaction();

            try {
                $resultado = $operacion($pdo);
                $pdo->commit();

                return $resultado;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $e;
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::NOMBRE]);
        }
    }
}
