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

            $dsn = sprintf(
                '%s:host=%s;port=%s;dbname=%s;charset=%s',
                $config['driver'],
                $config['host'],
                $config['port'],
                $config['database'],
                $config['charset']
            );

            self::$connection = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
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
