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

    /**
     * Comprueba la configuración resuelta y el entorno del proceso SIN conectar.
     *
     * @param array<string,mixed> $config      config('database')
     * @param array{getenv: string|false, env: mixed} $entorno valores de DB_DATABASE en getenv() y $_ENV
     * @return list<string> violaciones (vacía = configuración aceptable)
     */
    public static function violacionesDeConfiguracion(array $config, array $entorno): array
    {
        $violaciones = [];
        $base = $config['database'] ?? null;
        $host = $config['host'] ?? null;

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
        } catch (\PDOException) {
            // Servidor no disponible: la configuración ya es segura; las pruebas
            // que necesiten base fallarán/se omitirán como antes y las
            // unitarias siguen ejecutándose. La capa 4 verificará la conexión
            // en cuanto exista.
            return ['violaciones' => [], 'conectada' => false];
        }

        return ['violaciones' => self::violacionesDeConexion($pdo), 'conectada' => true];
    }

    /** @return array{getenv: string|false, env: mixed} */
    public static function entornoActual(): array
    {
        return ['getenv' => getenv('DB_DATABASE'), 'env' => $_ENV['DB_DATABASE'] ?? null];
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
