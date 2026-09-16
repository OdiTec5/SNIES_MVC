<?php

declare(strict_types=1);

use Controlador\AuthController;
use Controlador\CargaController;
use Controlador\DashboardController;
use Controlador\HomeController;
use Controlador\ModuloController;
use Controlador\PlantillaController;
use Controlador\PlantillaVersionController;
use Controlador\PrevalidacionController;
use Nucleo\Router;

/**
 * Definición de rutas de la aplicación. Se mantiene separada del front
 * controller para que public/index.php quede reducido al arranque.
 */
return function (Router $router): void {
    $router->get('/', [HomeController::class, 'index']);

    $router->get('/login', [AuthController::class, 'showLogin']);
    $router->post('/login', [AuthController::class, 'login']);
    $router->post('/logout', [AuthController::class, 'logout']);

    $router->get('/dashboard', [DashboardController::class, 'index']);

    // Módulos
    $router->get('/modulos', [ModuloController::class, 'index']);
    $router->get('/modulos/crear', [ModuloController::class, 'create']);
    $router->post('/modulos', [ModuloController::class, 'store']);
    $router->get('/modulos/{id}/editar', [ModuloController::class, 'edit']);
    $router->post('/modulos/{id}', [ModuloController::class, 'update']);
    $router->post('/modulos/{id}/estado', [ModuloController::class, 'toggleActivo']);

    // Plantillas
    $router->get('/modulos/{modulo}/plantillas', [PlantillaController::class, 'indexByModulo']);
    $router->get('/plantillas/crear', [PlantillaController::class, 'create']);
    $router->post('/plantillas', [PlantillaController::class, 'store']);
    $router->get('/plantillas/{id}/editar', [PlantillaController::class, 'edit']);
    $router->post('/plantillas/{id}', [PlantillaController::class, 'update']);
    $router->post('/plantillas/{id}/estado', [PlantillaController::class, 'toggleActivo']);

    // Versiones de plantilla
    $router->get('/plantillas/{id}/versiones', [PlantillaVersionController::class, 'indexByPlantilla']);
    $router->get('/plantillas/{id}/versiones/crear', [PlantillaVersionController::class, 'create']);
    $router->post('/plantillas/{id}/versiones', [PlantillaVersionController::class, 'store']);
    $router->get('/plantillas/versiones/{id}/editar', [PlantillaVersionController::class, 'edit']);
    $router->post('/plantillas/versiones/{id}', [PlantillaVersionController::class, 'update']);
    $router->post('/plantillas/versiones/{id}/estado', [PlantillaVersionController::class, 'toggleActivo']);
    $router->get('/plantillas/versiones/{id}/descargar', [PlantillaVersionController::class, 'download']);

    // Cargas
    $router->get('/cargas', [CargaController::class, 'index']);
    $router->get('/cargas/crear', [CargaController::class, 'create']);
    $router->post('/cargas', [CargaController::class, 'store']);
    $router->get('/cargas/{id}/descargar', [CargaController::class, 'download']);

    // Prevalidación
    $router->post('/cargas/{id}/prevalidar', [PrevalidacionController::class, 'ejecutar']);
    $router->get('/cargas/{id}/prevalidacion', [PrevalidacionController::class, 'verResultado']);
    $router->get('/cargas/{id}/prevalidaciones', [PrevalidacionController::class, 'historial']);
    $router->get('/cargas/{id}/prevalidaciones/{prevalidacionId}', [PrevalidacionController::class, 'verResultado']);
};
