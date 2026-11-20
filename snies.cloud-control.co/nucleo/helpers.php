<?php

declare(strict_types=1);

if (!function_exists('env')) {
    /**
     * Lee una variable de entorno cargada por Nucleo\Env::load().
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return $default;
        }

        return match (strtolower((string) $value)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $value,
        };
    }
}

if (!function_exists('config')) {
    /**
     * Lee un valor de configuración usando notación con puntos, p. ej. config('app.debug').
     */
    function config(string $key, mixed $default = null): mixed
    {
        static $cache = [];

        [$file, $item] = array_pad(explode('.', $key, 2), 2, null);

        if (!array_key_exists($file, $cache)) {
            $path = dirname(__DIR__) . "/config/{$file}.php";
            $cache[$file] = is_file($path) ? require $path : [];
        }

        if ($item === null) {
            return $cache[$file];
        }

        return $cache[$file][$item] ?? $default;
    }
}

if (!function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        $base = dirname(__DIR__);

        return $path === '' ? $base : $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('storage_path')) {
    function storage_path(string $path = ''): string
    {
        return base_path('storage' . ($path === '' ? '' : '/' . ltrim($path, '/')));
    }
}

if (!function_exists('e')) {
    /**
     * Escapa una cadena para salida segura en HTML.
     */
    function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('web_base')) {
    /**
     * Subdirectorio web desde el que se sirve la aplicación (sin barra
     * final; '' si está en la raíz del dominio). Se deduce de SCRIPT_NAME,
     * pero si Apache reescribió internamente la petición a /public/
     * (despliegue en subcarpeta de public_html, p. ej. HostGator), el
     * "/public" no aparece en la URL del navegador y se descarta.
     */
    function web_base(): string
    {
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

        if (str_ends_with($base, '/public')) {
            $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
            $uriBase = $path === $base || str_starts_with($path, $base . '/');

            if (!$uriBase) {
                $base = substr($base, 0, -strlen('/public'));
            }
        }

        return $base;
    }
}

if (!function_exists('url')) {
    /**
     * Construye una URL absoluta (respecto al servidor) para una ruta
     * lógica de la aplicación, respetando el subdirectorio base actual
     * (p. ej. /SNIES_MVC/public). Debe usarse en vistas para enlaces y
     * `action` de formularios en páginas con URLs anidadas, donde una
     * ruta relativa simple ("crear") resolvería mal la profundidad.
     */
    function url(string $path = ''): string
    {
        $base = web_base();

        return $path === '' ? ($base === '' ? '/' : $base) : $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('asset_version')) {
    /**
     * Fecha de modificación real de un archivo estático bajo public/,
     * para usar como query string de cache-busting en <link>/<script>
     * (p. ej. "assets/css/app.css?v=<?= asset_version('assets/css/app.css') ?>").
     * Mismo mecanismo que ya usaba en solitario vista/dashboard/index.php
     * (ver su propio comentario histórico) — centralizado aquí para que
     * cualquier vista pueda evitar que el navegador sirva una copia en
     * caché desactualizada de app.css tras un ajuste visual, sin repetir
     * la misma línea de filemtime() en cada archivo.
     */
    function asset_version(string $relativePath): int
    {
        $mtime = @filemtime(base_path('public/' . ltrim($relativePath, '/')));

        return $mtime !== false ? $mtime : time();
    }
}

if (!function_exists('current_path')) {
    /**
     * Ruta lógica actual (sin el subdirectorio base ni querystring),
     * normalizada igual que url()/Router — p. ej. "/admin/usuarios".
     * Uso exclusivamente visual: resaltar el enlace activo del menú.
     */
    function current_path(): string
    {
        $base = web_base();
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }

        $path = '/' . trim($path, '/');

        return $path === '//' ? '/' : $path;
    }
}

if (!function_exists('redirect')) {
    /**
     * Redirige a una ruta lógica de la aplicación, respetando el
     * subdirectorio base actual (p. ej. /SNIES_MVC/public).
     */
    function redirect(string $path): never
    {
        header('Location: ' . url($path));
        exit;
    }
}

if (!function_exists('csrf_token')) {
    /**
     * Devuelve el token CSRF de la sesión actual, generándolo si no existe.
     */
    function csrf_token(): string
    {
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Campo oculto listo para insertar dentro de un <form>.
     */
    function csrf_field(): string
    {
        return '<input type="hidden" name="_csrf_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('verify_csrf_token')) {
    /**
     * Compara el token recibido con el de sesión usando comparación segura.
     */
    function verify_csrf_token(?string $token): bool
    {
        if (!is_string($token) || $token === '' || empty($_SESSION['_csrf_token'])) {
            return false;
        }

        return hash_equals($_SESSION['_csrf_token'], $token);
    }
}

if (!function_exists('require_auth')) {
    /**
     * Corta la ejecución y redirige a /login si no hay sesión autenticada.
     */
    function require_auth(): void
    {
        if (!(new \Servicio\AuthService())->check()) {
            redirect('/login');
        }
    }
}

if (!function_exists('require_permission')) {
    /**
     * Exige autenticación y además el permiso indicado (por slug).
     * Responde 403 si el usuario autenticado no lo tiene.
     */
    function require_permission(string $permissionSlug): void
    {
        require_auth();

        $user = (new \Servicio\AuthService())->user();
        $authorized = $user !== null
            && (new \Servicio\AuthorizationService())->hasPermission((int) $user['id'], $permissionSlug);

        if (!$authorized) {
            http_response_code(403);
            echo 'No tiene permisos para acceder a este recurso.';
            exit;
        }
    }
}
