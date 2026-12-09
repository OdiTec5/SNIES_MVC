<?php

declare(strict_types=1);

namespace Nucleo;

use PDO;

/**
 * Conexión PDO única (lazy) construida a partir de config/database.php.
 * No se conecta hasta que getConnection() sea invocado por primera vez.
 */
class Database
{
    private static ?PDO $connection = null;

    public static function getConnection(): PDO
    {
        if (self::$connection === null) {
            $config = config('database');

            // SEG-008: sin valores por defecto en el código, la configuración
            // privada es obligatoria. El mensaje solo nombra las variables. Se
            // lanza PDOException (como antes) para que los manejadores existentes
            // de «base de datos no disponible» sigan actuando igual.
            $faltantes = array_keys(array_filter(
                ['DB_DATABASE' => $config['database'] ?? null, 'DB_USERNAME' => $config['username'] ?? null],
                static fn (mixed $valor): bool => !is_string($valor) || trim($valor) === ''
            ));

            if ($faltantes !== []) {
                throw new \PDOException(
                    'Configuración de base de datos incompleta: defina ' . implode(' y ', $faltantes)
                    . ' en la configuración privada del servidor (.env).'
                );
            }

            $dsn = sprintf(
                '%s:host=%s;port=%s;dbname=%s;charset=%s',
                $config['driver'],
                $config['host'],
                $config['port'],
                $config['database'],
                $config['charset']
            );

            try {
                self::$connection = new PDO($dsn, $config['username'], is_string($config['password']) ? $config['password'] : null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (\PDOException $e) {
                // El mensaje de PDO incluye usuario y servidor; solo se conservan los códigos.
                preg_match('/\[(\d+)\]/', $e->getMessage(), $codigo);

                throw new \PDOException(sprintf(
                    'No fue posible conectar con la base de datos (SQLSTATE %s%s). Revise DB_HOST, DB_PORT, DB_DATABASE, '
                    . 'DB_USERNAME y DB_PASSWORD en la configuración privada del servidor.',
                    (string) $e->getCode(),
                    isset($codigo[1]) ? ", error {$codigo[1]}" : ''
                ));
            }
        }

        return self::$connection;
    }

    /**
     * Indica si la excepción corresponde a una violación de restricción
     * UNIQUE de MySQL/MariaDB (error 1062), sin distinguir cuál columna.
     */
    public static function isDuplicateEntry(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }
}
