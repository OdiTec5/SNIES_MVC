<?php

declare(strict_types=1);

namespace Servicio;

/**
 * Sprint "Preparación de rama PRUEBA..." (fase 4): registro técnico de
 * eventos en segundo plano para la rama `prueba`, en
 * `storage/logs/prueba.log`.
 *
 * Reutiliza y extiende la infraestructura YA existente en vez de crear
 * una nueva: mismo directorio `storage/logs/` que `app.log` (ver
 * `set_exception_handler()` en `public/index.php` y
 * `PrevalidacionController::registrarErrorTecnicoEnLog()`), mismo
 * `storage_path()`, misma protección HTTP (el `.htaccess` de la raíz ya
 * bloquea TODO `storage/`, verificado con una petición real: 403), y el
 * mismo patrón `.gitignore` (`storage/logs/*.log` ya está excluido con
 * `storage/logs/.gitkeep` preservado — `prueba.log` cae dentro de ese
 * mismo patrón sin tocar `.gitignore`). `app.log` (errores técnicos
 * generales, sin estructura) se deja intacto: `prueba.log` es un
 * registro NUEVO y estructurado (una línea JSON por evento), pensado
 * específicamente para poder filtrar y correlacionar eventos de esta
 * rama de pruebas — no es un reemplazo de `app.log`.
 *
 * Cada línea es un objeto JSON con fecha, nivel, módulo, operación y un
 * contexto adicional libre — `sanear()` quita cualquier clave cuyo
 * nombre sugiera un dato sensible (contraseña, token, CSRF, credencial)
 * antes de escribir, nunca se registra el contenido completo de un
 * archivo.
 *
 * Escritura seguRA bajo concurrencia: apertura en modo 'a' (append) +
 * `flock(LOCK_EX)` alrededor de cada escritura — nunca sobrescribe el
 * archivo completo. Rotación simple por tamaño (`rotarSiEsNecesario()`)
 * para evitar crecimiento ilimitado: al superar 5 MB, se desplazan hasta
 * 3 copias (`prueba.log.1` .. `.3`) antes de seguir escribiendo.
 *
 * Nunca lanza: un fallo al escribir el registro (disco lleno, permisos)
 * se traga en silencio — este mecanismo jamás debe romper la operación
 * principal que intenta registrar.
 */
final class PruebaLoggerService
{
    public const NIVEL_INFO = 'INFO';
    public const NIVEL_WARNING = 'WARNING';
    public const NIVEL_ERROR = 'ERROR';

    private const RUTA_RELATIVA = 'logs/prueba.log';

    private const TAMANO_MAXIMO_BYTES = 5 * 1024 * 1024; // 5 MB

    private const MAX_ROTACIONES = 3;

    /** Fragmentos de nombre de clave que nunca deben registrarse, sea cual sea su valor. */
    private const CLAVES_PROHIBIDAS = [
        'password', 'contrasena', 'contraseña', 'token', 'csrf', 'secret', 'clave', 'authorization', 'cookie',
    ];

    /**
     * @param array<string,mixed> $contexto Datos adicionales libres (p. ej. carga_id, duracion_ms, usuario_id).
     */
    public static function info(string $modulo, string $operacion, array $contexto = []): void
    {
        self::escribir(self::NIVEL_INFO, $modulo, $operacion, $contexto);
    }

    /**
     * @param array<string,mixed> $contexto
     */
    public static function warning(string $modulo, string $operacion, array $contexto = []): void
    {
        self::escribir(self::NIVEL_WARNING, $modulo, $operacion, $contexto);
    }

    /**
     * @param array<string,mixed> $contexto
     */
    public static function error(string $modulo, string $operacion, array $contexto = []): void
    {
        self::escribir(self::NIVEL_ERROR, $modulo, $operacion, $contexto);
    }

    /**
     * @param array<string,mixed> $contexto
     */
    private static function escribir(string $nivel, string $modulo, string $operacion, array $contexto): void
    {
        try {
            $ruta = storage_path(self::RUTA_RELATIVA);
            $directorio = dirname($ruta);

            if (!is_dir($directorio)) {
                @mkdir($directorio, 0755, true);
            }

            self::rotarSiEsNecesario($ruta);

            $linea = self::formatear($nivel, $modulo, $operacion, $contexto);

            $manejador = @fopen($ruta, 'a');

            if ($manejador === false) {
                return;
            }

            if (flock($manejador, LOCK_EX)) {
                fwrite($manejador, $linea);
                flock($manejador, LOCK_UN);
            }

            fclose($manejador);
        } catch (\Throwable) {
            // Deliberado: un fallo al registrar NUNCA debe romper la
            // operación principal que intenta registrarse.
        }
    }

    /**
     * @param array<string,mixed> $contexto
     */
    private static function formatear(string $nivel, string $modulo, string $operacion, array $contexto): string
    {
        $evento = [
            'fecha' => date('Y-m-d H:i:s'),
            'nivel' => $nivel,
            'modulo' => $modulo,
            'operacion' => $operacion,
        ] + self::sanear($contexto);

        $json = json_encode($evento, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return ($json !== false ? $json : '{"error":"no_serializable"}') . PHP_EOL;
    }

    /**
     * Quita cualquier clave del contexto cuyo NOMBRE sugiera un dato
     * sensible — nunca se evalúa el valor, solo el nombre de la clave,
     * para que sea imposible olvidar una variante nueva por accidente
     * (p. ej. 'password_actual', 'new_token').
     *
     * @param array<string,mixed> $contexto
     * @return array<string,mixed>
     */
    private static function sanear(array $contexto): array
    {
        foreach (array_keys($contexto) as $clave) {
            foreach (self::CLAVES_PROHIBIDAS as $prohibida) {
                if (stripos((string) $clave, $prohibida) !== false) {
                    unset($contexto[$clave]);

                    break;
                }
            }
        }

        return $contexto;
    }

    private static function rotarSiEsNecesario(string $ruta): void
    {
        clearstatcache(true, $ruta);

        if (!is_file($ruta) || filesize($ruta) < self::TAMANO_MAXIMO_BYTES) {
            return;
        }

        $masAntiguo = $ruta . '.' . self::MAX_ROTACIONES;

        if (is_file($masAntiguo)) {
            @unlink($masAntiguo);
        }

        for ($i = self::MAX_ROTACIONES - 1; $i >= 1; $i--) {
            $origen = $ruta . '.' . $i;

            if (is_file($origen)) {
                @rename($origen, $ruta . '.' . ($i + 1));
            }
        }

        @rename($ruta, $ruta . '.1');
    }
}
