<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Nucleo\Database;

/**
 * Persistencia del historial de ejecuciones del motor de prevalidación
 * (`prevalidaciones` + `prevalidacion_detalles`). No contiene lógica de
 * validación — solo guarda/consulta lo que PrevalidationEngine produjo.
 */
class PrevalidationResultService
{
    // INC-003: 1.1.0 incorpora la validación transversal en las plantillas oficiales
    // (TransversalParticipantesDocumental::DESDE_VERSION_MOTOR) y la condición de INC-003-B.
    // INC-004: 1.2.0 incorpora el dominio CINE desde la tabla de referencia, el valor real de
    // los números nativos y el formato estricto de fechas. Cada prevalidación guarda la versión
    // con la que se ejecutó; las anteriores conservan la suya (sin migración).
    // INC-007: 1.2.1 incorpora la financiación nacional condicional de la movilidad hacia
    // Colombia (2618, 2620, 2622), el dominio documental 1..22 de ID_FUENTE_NACIONAL_INVESTIG
    // (8 hojas) y la comparación del nombre de INFO sin mayúsculas/minúsculas.
    // INC-009: 1.2.2 admite día y mes con uno o dos dígitos (año con cuatro) en fechas de texto
    // y en el formato de celda de las fechas nativas; rechaza el año 0000.
    // INC-PROD-001: 1.2.3 admite la fecha corta de Excel (formato integrado n.º 14) en 12 columnas de
    // Convenios internacionales y Extensión, y comprueba el orden de las fechas de los convenios.
    // INC-PROD-002: 1.2.4 incorpora al maestro los participantes nuevos de la plantilla oficial
    // «Participante» (identidad por documento normalizado), sin modificar los existentes.
    private const VERSION_MOTOR = '1.2.4';

    /**
     * Crea el registro inicial de una ejecución, en estado EN_PROCESO.
     */
    public function iniciar(int $cargaId, int $userId): int
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'INSERT INTO prevalidaciones (carga_id, user_id, estado, fecha_inicio, version_motor)
             VALUES (:carga_id, :user_id, :estado, :fecha_inicio, :version_motor)'
        );
        $stmt->execute([
            'carga_id' => $cargaId,
            'user_id' => $userId,
            'estado' => 'EN_PROCESO',
            'fecha_inicio' => date('Y-m-d H:i:s'),
            'version_motor' => self::VERSION_MOTOR,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Guarda el resumen y el detalle de una ejecución que terminó
     * correctamente (con o sin errores de datos: ambos casos son
     * estado=COMPLETADA, la diferencia está en total_errores).
     */
    public function completar(int $prevalidacionId, PrevalidationResult $resultado, float $inicioMicrotime): void
    {
        $pdo = Database::getConnection();
        $duracionMs = (int) round((microtime(true) - $inicioMicrotime) * 1000);

        $pdo->beginTransaction();

        try {
            $pdo->prepare(
                'UPDATE prevalidaciones
                 SET estado = :estado, total_errores = :total_errores, total_advertencias = :total_advertencias,
                     fecha_fin = :fecha_fin, duracion_ms = :duracion_ms
                 WHERE id = :id'
            )->execute([
                'estado' => 'COMPLETADA',
                'total_errores' => $resultado->totalErrors(),
                'total_advertencias' => $resultado->totalWarnings(),
                'fecha_fin' => date('Y-m-d H:i:s'),
                'duracion_ms' => $duracionMs,
                'id' => $prevalidacionId,
            ]);

            $this->guardarDetalles($prevalidacionId, 'error', $resultado->errors());
            $this->guardarDetalles($prevalidacionId, 'advertencia', $resultado->warnings());

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Marca la ejecución como fallida por un motivo TÉCNICO (archivo
     * corrupto, ilegible, etc.). No crea ningún detalle de validación.
     */
    public function registrarErrorTecnico(int $prevalidacionId, string $mensaje): void
    {
        Database::getConnection()->prepare(
            'UPDATE prevalidaciones
             SET estado = :estado, mensaje_error = :mensaje_error, fecha_fin = :fecha_fin
             WHERE id = :id'
        )->execute([
            'estado' => 'ERROR_TECNICO',
            'mensaje_error' => $mensaje,
            'fecha_fin' => date('Y-m-d H:i:s'),
            'id' => $prevalidacionId,
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function encontrar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM prevalidaciones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function masRecientePorCarga(int $cargaId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM prevalidaciones WHERE carga_id = :carga_id ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute(['carga_id' => $cargaId]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function historialPorCarga(int $cargaId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT p.id, p.estado, p.total_errores, p.total_advertencias, p.duracion_ms, p.created_at,
                    u.nombre AS usuario_nombre
             FROM prevalidaciones p
             INNER JOIN users u ON u.id = p.user_id
             WHERE p.carga_id = :carga_id
             ORDER BY p.created_at DESC, p.id DESC'
        );
        $stmt->execute(['carga_id' => $cargaId]);

        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function detalles(int $prevalidacionId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT tipo, codigo, categoria, hoja, fila, celda, columna, campo, mensaje, valor_actual
             FROM prevalidacion_detalles
             WHERE prevalidacion_id = :prevalidacion_id
             ORDER BY id ASC'
        );
        $stmt->execute(['prevalidacion_id' => $prevalidacionId]);

        return $stmt->fetchAll();
    }

    /**
     * @param list<ValidationError> $errores
     */
    private function guardarDetalles(int $prevalidacionId, string $tipo, array $errores): void
    {
        if ($errores === []) {
            return;
        }

        $stmt = Database::getConnection()->prepare(
            'INSERT INTO prevalidacion_detalles
                (prevalidacion_id, tipo, codigo, categoria, hoja, fila, celda, columna, campo, mensaje, valor_actual)
             VALUES
                (:prevalidacion_id, :tipo, :codigo, :categoria, :hoja, :fila, :celda, :columna, :campo, :mensaje, :valor_actual)'
        );

        foreach ($errores as $error) {
            $valor = $error->value;
            $valorTexto = match (true) {
                $valor === null => null,
                is_scalar($valor) => (string) $valor,
                default => json_encode($valor),
            };

            $stmt->execute([
                'prevalidacion_id' => $prevalidacionId,
                'tipo' => $tipo,
                'codigo' => $error->code,
                'categoria' => $error->category,
                'hoja' => $error->sheet,
                'fila' => $error->row,
                'celda' => $error->cell,
                'columna' => $error->column,
                'campo' => $error->column,
                'mensaje' => $error->message,
                'valor_actual' => $valorTexto,
            ]);
        }
    }
}
