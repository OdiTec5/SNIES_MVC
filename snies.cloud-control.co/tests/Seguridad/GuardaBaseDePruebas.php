<?php

declare(strict_types=1);

namespace Tests\Seguridad;

use Nucleo\Database;
use PDO;

/**
 * SEC-01 (PVS-SEC-021): guarda que impide que la suite automatizada se
 * conecte a una base que no sea la base aislada de pruebas.
 *
 * Capas (todas fallan de forma cerrada):
 *  1. Configuración: la base resuelta debe ser EXACTAMENTE la permitida
 *     (lista blanca, no un sufijo "_test") y el host, local.
 *  2. Entorno del proceso: getenv()/$_ENV deben fijar la base permitida, para
 *     que los procesos hijos (exec/proc_open, servidor embebido) la hereden
 *     y una variable externa no pueda sustituirla por la operativa.
 *  3. Conexión efectiva: SELECT DATABASE() debe coincidir con la permitida.
 *  4. En ejecución (ExtensionGuardaBaseDePruebas): las capas 1–3 se repiten
 *     antes de cada clase y de cada prueba (antes de setUp/setUpBeforeClass,
 *     donde se escriben los datos de prueba) y al terminar cada prueba.
 *
 * No toca config/, nucleo/ ni la base: solo lee la configuración y ejecuta
 * SELECT DATABASE() sobre la conexión ya validada.
 */
final class GuardaBaseDePruebas
{
    public const BASE_PERMITIDA = 'snies_mvc_test';

    /** Bases que nunca deben alcanzarse desde la suite, aunque se configuren por error. */
    public const BASES_OPERATIVAS = ['snies_mvc'];

    public const HOSTS_PERMITIDOS = ['127.0.0.1', 'localhost', '::1'];

    public const CODIGO_SALIDA = 78;

    /** SEC-01 Fase B: cuenta MySQL exclusiva (solo SELECT/INSERT/UPDATE/DELETE sobre snies_mvc_test). */
    public const CUENTA_PERMITIDA = 'snies_test';

    /** CURRENT_USER() esperado: la cuenta solo existe para el host local. */
    public const CUENTA_EFECTIVA = 'snies_test@localhost';

    /** Archivo privado con DB_USERNAME/DB_PASSWORD de pruebas: fuera del repositorio, 0600. */
    public const VARIABLE_RUTA_PRIVADA = 'PVS_PRUEBAS_ENV';

    /** Errores de conexión que significan "servidor no disponible" (no credenciales). */
    private const ERRORES_SERVIDOR_NO_DISPONIBLE = [2002, 2003, 2005, 2006];

    public static function rutaConfiguracionPrivada(): string
    {
        $ruta = getenv(self::VARIABLE_RUTA_PRIVADA);

        if (is_string($ruta) && $ruta !== '') {
            return $ruta;
        }

        $home = getenv('HOME');

        return (is_string($home) && $home !== '' ? $home : '/nonexistent') . '/.config/snies_mvc/pruebas.env';
    }

    /**
     * Lee DB_USERNAME y DB_PASSWORD del archivo privado SIN imprimirlos.
     *
     * @return array{valores: array{DB_USERNAME?: string, DB_PASSWORD?: string}, violaciones: list<string>}
     */
    public static function leerConfiguracionPrivada(string $ruta): array
    {
        if (!is_file($ruta) || !is_readable($ruta)) {
            return ['valores' => [], 'violaciones' => [
                'No existe la configuración privada de pruebas (' . self::VARIABLE_RUTA_PRIVADA
                . ' o ~/.config/snies_mvc/pruebas.env); no se usará root ni el .env operativo.',
            ]];
        }

        $violaciones = [];

        if ((fileperms($ruta) & 0077) !== 0) {
            $violaciones[] = 'La configuración privada de pruebas es legible por otros usuarios (se exige 0600).';
        }

        $valores = [];

        foreach ((array) file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
            if (preg_match('/^\s*(DB_USERNAME|DB_PASSWORD)\s*=\s*(.*?)\s*$/', (string) $linea, $m) === 1) {
                $valores[$m[1]] = trim($m[2], "\"'");
            }
        }

        if (($valores['DB_USERNAME'] ?? '') !== self::CUENTA_PERMITIDA) {
            $violaciones[] = 'La configuración privada no usa la cuenta de pruebas autorizada.';
        }

        if (($valores['DB_PASSWORD'] ?? '') === '') {
            $violaciones[] = 'La configuración privada no define la contraseña de la cuenta de pruebas.';
        }

        return ['valores' => $valores, 'violaciones' => $violaciones];
    }

    /**
     * Fija las credenciales privadas en el entorno del proceso (los hijos las
     * heredan) ANTES de cargar el .env, que ya no puede imponer root. Si el
     * proceso traía otras credenciales, es un intento de sustitución: no se aplica.
     *
     * @param array{DB_USERNAME?: string, DB_PASSWORD?: string} $valores
     * @return list<string>
     */
    public static function aplicarCredencialesPrivadas(array $valores): array
    {
        foreach (['DB_USERNAME', 'DB_PASSWORD'] as $clave) {
            $previo = getenv($clave);

            if ($previo !== false && $previo !== ($valores[$clave] ?? null)) {
                return ["El entorno del proceso intenta sustituir {$clave} de la cuenta de pruebas."];
            }
        }

        foreach (['DB_USERNAME', 'DB_PASSWORD'] as $clave) {
            putenv($clave . '=' . $valores[$clave]);
            $_ENV[$clave] = $valores[$clave];
        }

        return [];
    }

    /**
     * Comprueba la configuración resuelta y el entorno del proceso SIN conectar.
     *
     * @param array<string,mixed> $config      config('database')
     * @param array{getenv: string|false, env: mixed, usuario?: string|false} $entorno DB_DATABASE en getenv()/$_ENV y DB_USERNAME en getenv()
     * @return list<string> violaciones (vacía = configuración aceptable)
     */
    public static function violacionesDeConfiguracion(array $config, array $entorno): array
    {
        $violaciones = [];
        $base = $config['database'] ?? null;
        $host = $config['host'] ?? null;
        $usuario = $config['username'] ?? null;

        if (!is_string($usuario) || $usuario !== self::CUENTA_PERMITIDA) {
            $violaciones[] = strtolower(trim((string) $usuario)) === 'root'
                ? 'La suite no puede usar la cuenta root.'
                : 'La cuenta configurada no es la cuenta MySQL de pruebas autorizada.';
        }

        if (($entorno['usuario'] ?? false) !== self::CUENTA_PERMITIDA) {
            $violaciones[] = 'El entorno del proceso no fija DB_USERNAME a la cuenta de pruebas; los procesos hijos podrían usar otra.';
        }

        if (!is_string($base) || trim($base) === '') {
            $violaciones[] = 'La configuración de pruebas no define DB_DATABASE.';
        } elseif (in_array($base, self::BASES_OPERATIVAS, true)) {
            $violaciones[] = 'La base configurada es la base OPERATIVA; la suite no puede ejecutarse contra ella.';
        } elseif ($base !== self::BASE_PERMITIDA) {
            $violaciones[] = 'La base configurada no es la base de pruebas autorizada.';
        }

        if (!is_string($host) || !in_array(strtolower(trim($host)), self::HOSTS_PERMITIDOS, true)) {
            $violaciones[] = 'El servidor de base de datos no es local; solo se admite 127.0.0.1, localhost o ::1.';
        }

        if ($entorno['getenv'] !== self::BASE_PERMITIDA) {
            $violaciones[] = 'El entorno del proceso no fija DB_DATABASE a la base de pruebas (o una variable externa la sustituye); '
                . 'los procesos hijos podrían heredar otra base.';
        }

        if ($entorno['env'] !== null && $entorno['env'] !== self::BASE_PERMITIDA) {
            $violaciones[] = 'Discrepancia entre $_ENV y getenv() para DB_DATABASE.';
        }

        return $violaciones;
    }

    /** @return list<string> */
    public static function violacionesDeConexion(PDO $pdo): array
    {
        $efectiva = $pdo->query('SELECT DATABASE()')->fetchColumn();

        if (!is_string($efectiva) || $efectiva !== self::BASE_PERMITIDA) {
            return ['La conexión efectiva no apunta a la base de pruebas autorizada.'];
        }

        $cuenta = $pdo->query('SELECT CURRENT_USER()')->fetchColumn();

        if (!is_string($cuenta) || $cuenta !== self::CUENTA_EFECTIVA) {
            return ['La conexión efectiva no usa la cuenta MySQL de pruebas autorizada.'];
        }

        return [];
    }

    /**
     * Valida la configuración y, solo si es aceptable, invoca al conector y
     * valida la conexión efectiva. El conector NUNCA se invoca si la
     * configuración es incorrecta: ninguna conexión, ninguna escritura.
     *
     * @param callable(): PDO $conectar
     * @return array{violaciones: list<string>, conectada: bool}
     */
    public static function preparar(array $config, array $entorno, callable $conectar): array
    {
        $violaciones = self::violacionesDeConfiguracion($config, $entorno);

        if ($violaciones !== []) {
            return ['violaciones' => $violaciones, 'conectada' => false];
        }

        try {
            $pdo = $conectar();
        } catch (\PDOException $e) {
            // Solo "servidor no disponible" deja continuar (las unitarias siguen
            // ejecutándose y la capa 4 verificará la conexión en cuanto exista).
            // Credenciales rechazadas o cualquier otro error: fallo cerrado.
            if (self::esServidorNoDisponible($e)) {
                return ['violaciones' => [], 'conectada' => false];
            }

            return ['violaciones' => ['El servidor rechazó la conexión de la cuenta de pruebas (credenciales o permisos incorrectos).'], 'conectada' => false];
        }

        return ['violaciones' => self::violacionesDeConexion($pdo), 'conectada' => true];
    }

    /** Nucleo\Database reenvía el código de error del driver en el mensaje: "…, error NNNN)". */
    public static function esServidorNoDisponible(\PDOException $e): bool
    {
        $codigo = (int) ($e->errorInfo[1] ?? 0);

        if ($codigo === 0 && preg_match('/error (\d{4})\)/', $e->getMessage(), $m) === 1) {
            $codigo = (int) $m[1];
        }

        return in_array($codigo, self::ERRORES_SERVIDOR_NO_DISPONIBLE, true);
    }

    /** @return array{getenv: string|false, env: mixed, usuario: string|false} */
    public static function entornoActual(): array
    {
        return ['getenv' => getenv('DB_DATABASE'), 'env' => $_ENV['DB_DATABASE'] ?? null, 'usuario' => getenv('DB_USERNAME')];
    }

    /** Conexión compartida de Nucleo\Database si ya existe (lectura por reflexión, sin crearla). */
    public static function conexionCompartida(): ?PDO
    {
        $valor = (new \ReflectionProperty(Database::class, 'connection'))->getValue();

        return $valor instanceof PDO ? $valor : null;
    }

    /**
     * Capa 4: comprobación en ejecución (antes de cada clase/prueba y al terminar).
     *
     * @return list<string>
     */
    public static function violacionesEnEjecucion(): array
    {
        $violaciones = self::violacionesDeConfiguracion((array) config('database'), self::entornoActual());
        $pdo = self::conexionCompartida();

        if ($violaciones === [] && $pdo !== null) {
            $violaciones = self::violacionesDeConexion($pdo);
        }

        return $violaciones;
    }

    /** @param list<string> $violaciones */
    public static function detener(array $violaciones, string $momento): never
    {
        fwrite(STDERR, "\n[SEC-01] Suite DETENIDA ({$momento}): no se garantiza el aislamiento de la base de pruebas.\n");

        foreach ($violaciones as $violacion) {
            fwrite(STDERR, "  - {$violacion}\n");
        }

        fwrite(STDERR, '  Ejecute con la configuración aislada (phpunit.xml fija DB_DATABASE=' . self::BASE_PERMITIDA
            . ") y sin variables que la sustituyan.\n");

        exit(self::CODIGO_SALIDA);
    }
}
