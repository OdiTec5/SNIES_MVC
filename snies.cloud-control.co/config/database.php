<?php

declare(strict_types=1);

return [
    'driver' => env('DB_CONNECTION', 'mysql'),
    'host' => env('DB_HOST', 'localhost'),
    'port' => env('DB_PORT', '3306'),
    'database' => env('DB_DATABASE', 'jorginho_luis'),
    'username' => env('DB_USERNAME', 'jorginho_luis'),
    'password' => env('DB_PASSWORD', 'luis@1234.'),
    'charset' => env('DB_CHARSET', 'utf8mb4'),
];
