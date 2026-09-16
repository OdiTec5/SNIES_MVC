<?php

declare(strict_types=1);

namespace Nucleo;

/**
 * Router con coincidencia exacta (rápida) y soporte de segmentos
 * dinámicos tipo {id} (regex), necesarios a partir de Fase 4 para rutas
 * como /modulos/{id}/editar. Los valores capturados se pasan de forma
 * posicional a la acción del controlador.
 */
class Router
{
    /** @var array<string, array<string, array{0: class-string, 1: string}>> */
    private array $exactRoutes = [];

    /** @var array<string, list<array{regex: string, handler: array{0: class-string, 1: string}}>> */
    private array $patternRoutes = [];

    public function get(string $path, array $handler): void
    {
        $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, array $handler): void
    {
        $this->addRoute('POST', $path, $handler);
    }

    private function addRoute(string $method, string $path, array $handler): void
    {
        $path = $this->normalize($path);

        if (!str_contains($path, '{')) {
            $this->exactRoutes[$method][$path] = $handler;

            return;
        }

        $regex = preg_replace('#\{[a-zA-Z_][a-zA-Z0-9_]*\}#', '([^/]+)', $path);

        $this->patternRoutes[$method][] = [
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $requestUri): void
    {
        $path = $this->normalize($this->resolvePath($requestUri));

        $handler = $this->exactRoutes[$method][$path] ?? null;
        $params = [];

        if ($handler === null) {
            foreach ($this->patternRoutes[$method] ?? [] as $route) {
                if (preg_match($route['regex'], $path, $matches) === 1) {
                    $handler = $route['handler'];
                    $params = array_slice($matches, 1);

                    break;
                }
            }
        }

        if ($handler === null) {
            http_response_code(404);
            echo '404 - Ruta no encontrada';

            return;
        }

        [$controllerClass, $action] = $handler;
        $controller = new $controllerClass();
        $controller->$action(...$params);
    }

    /**
     * Resta el subdirectorio base (p. ej. /SNIES_MVC/public) de la URI
     * solicitada para obtener la ruta lógica de la aplicación.
     */
    private function resolvePath(string $requestUri): string
    {
        $basePath = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $path = parse_url($requestUri, PHP_URL_PATH) ?? '/';

        if ($basePath !== '' && $basePath !== '/' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }

        return $path === '' ? '/' : $path;
    }

    private function normalize(string $path): string
    {
        $path = '/' . trim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
