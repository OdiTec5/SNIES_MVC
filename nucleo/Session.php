<?php

declare(strict_types=1);

namespace Nucleo;

/**
 * Punto único de arranque de la sesión PHP nativa. Centraliza los
 * parámetros de la cookie de sesión (httponly, samesite, secure solo si
 * la petición ya llega por HTTPS) para no repetirlos en cada controlador.
 */
class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
        $basePath = $basePath === '' ? '/' : $basePath;

        $isHttps = (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || ($_SERVER['SERVER_PORT'] ?? '') === '443';

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $basePath,
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_name('snies_mvc_session');
        session_start();
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
    }
}
