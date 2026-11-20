<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Nucleo\Env;
use Nucleo\Router;
use Nucleo\Session;
use Servicio\PruebaLoggerService;

Env::load(dirname(__DIR__) . '/.env');

error_reporting(E_ALL);
ini_set('display_errors', config('app.debug') ? '1' : '0');
date_default_timezone_set((string) config('app.timezone', 'America/Bogota'));

Session::start();

set_exception_handler(function (\Throwable $e): void {
    $logFile = storage_path('logs/app.log');
    $entry = sprintf(
        "[%s] %s: %s in %s:%d\n%s\n",
        date('Y-m-d H:i:s'),
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    );
    error_log($entry, 3, $logFile);

    // Fase 4 (sprint "Preparación de rama PRUEBA..."): además del log
    // técnico plano de siempre (app.log), un evento estructurado en
    // prueba.log — incluye fallos de base de datos (PDOException llega
    // aquí como cualquier otra excepción no capturada).
    PruebaLoggerService::error('aplicacion', 'excepcion_no_capturada', [
        'clase' => $e::class,
        'mensaje' => $e->getMessage(),
        'archivo' => $e->getFile() . ':' . $e->getLine(),
    ]);

    http_response_code(500);
    echo 'Ha ocurrido un error interno. Intente más tarde.';

    // Solo con APP_DEBUG=true: muestra la causa real para diagnosticar.
    if (config('app.debug')) {
        echo '<pre>' . htmlspecialchars($e::class . ': ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . '</pre>';
    }
});

$router = new Router();

$registerRoutes = require base_path('config/routes.php');
$registerRoutes($router);

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
