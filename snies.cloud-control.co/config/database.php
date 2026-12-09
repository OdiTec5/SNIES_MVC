<?php

declare(strict_types=1);

/*
 * SEG-008: base, usuario y contraseña se leen SOLO del entorno o del .env
 * privado del servidor (nunca del código fuente). Sin DB_DATABASE o
 * DB_USERNAME, `Nucleo\Database` falla de forma controlada sin exponer
 * datos de conexión. Los demás valores por defecto son genéricos.
 */
return [
    'driver' => env('DB_CONNECTION', 'mysql'),
    'host' => env('DB_HOST', 'localhost'),
    'port' => env('DB_PORT', '3306'),
    'database' => env('DB_DATABASE'),
    'username' => env('DB_USERNAME'),
    'password' => env('DB_PASSWORD'),
    'charset' => env('DB_CHARSET', 'utf8mb4'),
];
