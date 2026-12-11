<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Session;

/**
 * Modo de impersonación del superadministrador (Sprint "Gestión integral
 * de usuarios, roles, permisos e impersonación"). No crea tablas nuevas:
 * el contexto temporal vive únicamente en la sesión PHP nativa, bajo una
 * clave propia (`SESSION_KEY`) distinta de `auth_user` — así se conserva
 * intacto el contexto original del administrador mientras `auth_user` pasa
 * a ser, de forma transitoria, la identidad del usuario objetivo.
 *
 * Este es el mecanismo clave de la implementación: como TODO el resto de
 * la aplicación (`require_permission()`, `AuthService::user()`,
 * `AuthorizationService`, `PerfilController`, etc.) resuelve el usuario
 * actual leyendo `$_SESSION['auth_user']` en cada petición (nunca lo
 * cachea), sustituir ese valor basta para que el resto del sistema se
 * comporte exactamente según los permisos EFECTIVOS reales del usuario
 * objetivo (spec, sección 6) sin tener que tocar ningún otro componente.
 *
 * La elegibilidad del objetivo (`elegible()`) usa la única jerarquía de
 * privilegio real que existe hoy en el proyecto — el rol `admin` — ya que
 * no hay ningún campo de "nivel" o "rango" en el esquema: un
 * administrador nunca puede impersonar a otro administrador (igual
 * privilegio) y no existe ningún rol por encima de `admin` (superior).
 */
class ImpersonacionService
{
    private const SESSION_KEY = 'impersonacion_admin_original';

    public function activa(): bool
    {
        return isset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * @return array{id:int,nombre:string,email:string}|null
     */
    public function adminOriginal(): ?array
    {
        return $_SESSION[self::SESSION_KEY]['admin'] ?? null;
    }

    /**
     * @return array{id:int,nombre:string,email:string}|null
     */
    public function objetivoActual(): ?array
    {
        return $_SESSION[self::SESSION_KEY]['objetivo'] ?? null;
    }

    /**
     * Elegible = cuenta activa y sin el rol `admin`. Un administrador
     * nunca puede impersonar a otro administrador ni a sí mismo (la
     * comprobación de "a sí mismo" la hace el controlador, que conoce la
     * identidad del actor).
     *
     * @param array<string,mixed> $objetivo
     */
    public function elegible(array $objetivo, AuthorizationService $authz): bool
    {
        return ((int) $objetivo['activo']) === 1
            && !$authz->hasRole((int) $objetivo['id'], 'admin');
    }

    /**
     * @param array<string,mixed> $admin
     * @param array<string,mixed> $objetivo
     */
    public function iniciar(array $admin, array $objetivo): void
    {
        $_SESSION[self::SESSION_KEY] = [
            'admin' => [
                'id' => (int) $admin['id'],
                'nombre' => $admin['nombre'],
                'email' => $admin['email'],
                // SEC-003: la sesión del administrador se restaura con su huella
                // (AuthService::check() la valida durante toda la impersonación).
                'huella' => $admin['huella'] ?? null,
            ],
            'objetivo' => [
                'id' => (int) $objetivo['id'],
                'nombre' => $objetivo['nombre'],
                'email' => $objetivo['email'],
            ],
        ];

        // Protección contra fijación de sesión: se regenera el ID ANTES de
        // escribir la nueva identidad activa, igual que hace
        // AuthService::login().
        Session::regenerate();

        $_SESSION['auth_user'] = [
            'id' => (int) $objetivo['id'],
            'nombre' => $objetivo['nombre'],
            'email' => $objetivo['email'],
            // SEC-003: si el objetivo se desactiva o cambia su contraseña, la
            // impersonación termina en la siguiente petición.
            'huella' => isset($objetivo['password']) ? AuthService::huella((string) $objetivo['password']) : null,
        ];

        ActivityLogger::log(
            (int) $admin['id'],
            'impersonacion_iniciada',
            'users',
            (int) $objetivo['id'],
            'El administrador "' . $admin['nombre'] . '" (#' . (int) $admin['id']
                . ') inició una sesión de impersonación sobre "' . $objetivo['nombre']
                . '" (#' . (int) $objetivo['id'] . ').'
        );
    }

    /**
     * Restaura la identidad original del administrador y cierra el modo
     * de impersonación. Devuelve null si no había ninguna impersonación
     * activa (el llamador decide cómo responder a eso).
     *
     * @return array{admin:array{id:int,nombre:string,email:string},objetivo:array{id:int,nombre:string,email:string}}|null
     */
    public function finalizar(): ?array
    {
        $estado = $_SESSION[self::SESSION_KEY] ?? null;

        if ($estado === null) {
            return null;
        }

        unset($_SESSION[self::SESSION_KEY]);

        // Mismo motivo que en iniciar(): nueva ID de sesión antes de
        // restaurar la identidad, para que el ID de sesión usado DURANTE
        // la impersonación quede inservible de inmediato.
        Session::regenerate();

        $_SESSION['auth_user'] = $estado['admin'];

        ActivityLogger::log(
            (int) $estado['admin']['id'],
            'impersonacion_finalizada',
            'users',
            (int) $estado['objetivo']['id'],
            'El administrador "' . $estado['admin']['nombre'] . '" (#' . (int) $estado['admin']['id']
                . ') finalizó la impersonación de "' . $estado['objetivo']['nombre']
                . '" (#' . (int) $estado['objetivo']['id'] . ').'
        );

        return $estado;
    }
}
