<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Env;
use PHPUnit\Framework\TestCase;

/**
 * SEG-008: la conexión a la base de datos solo usa credenciales del entorno o
 * del .env privado; config/database.php no contiene base, usuario ni
 * contraseña por defecto. Sin configuración obligatoria, o con credenciales
 * incorrectas, falla de forma controlada (PDOException) sin exponer usuario,
 * servidor ni contraseña. Cada caso se ejecuta en un subproceso PHP con un
 * entorno controlado (sin .env y sin caché de configuración previa).
 */
class ConfiguracionBaseDatosTest extends TestCase
{
    /** Sin valores por defecto para base, usuario y contraseña; los demás son genéricos. */
    public function test_sin_credenciales_por_defecto_en_el_codigo(): void
    {
        $codigo = (string) file_get_contents(dirname(__DIR__) . '/config/database.php');

        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $clave) {
            self::assertStringContainsString("env('{$clave}')", $codigo, "{$clave} se lee solo del entorno.");
            self::assertDoesNotMatchRegularExpression("/env\\('{$clave}',/", $codigo, "{$clave} sin valor por defecto.");
        }

        $config = require dirname(__DIR__) . '/config/database.php';
        self::assertSame(['driver', 'host', 'port', 'database', 'username', 'password', 'charset'], array_keys($config), 'Misma estructura.');
    }

    public function test_configuracion_ausente_falla_de_forma_controlada(): void
    {
        $r = $this->conectar([]);

        self::assertSame('PDOException', $r['clase']);
        self::assertSame('Configuración de base de datos incompleta: defina DB_DATABASE y DB_USERNAME en la configuración privada del servidor (.env).', $r['mensaje']);
    }

    public function test_variables_incompletas(): void
    {
        self::assertStringContainsString('defina DB_USERNAME en', $this->conectar(['DB_DATABASE' => 'base_sintetica'])['mensaje']);
        self::assertStringContainsString('defina DB_DATABASE en', $this->conectar(['DB_USERNAME' => 'usuario_sintetico'])['mensaje']);
        self::assertStringContainsString('defina DB_DATABASE y DB_USERNAME', $this->conectar(['DB_DATABASE' => '  ', 'DB_USERNAME' => ''])['mensaje'], 'Vacío o solo espacios = ausente.');
    }

    /** Credenciales sintéticas incorrectas: error controlado sin usuario, servidor ni contraseña en el mensaje. */
    public function test_credenciales_incorrectas_no_exponen_datos(): void
    {
        $sinteticas = ['DB_HOST' => '127.0.0.1', 'DB_DATABASE' => 'base_sintetica_seg008', 'DB_USERNAME' => 'usuario_sintetico_seg008', 'DB_PASSWORD' => 'clave-sintetica-seg008'];
        $r = $this->conectar($sinteticas);

        self::assertSame('PDOException', $r['clase']);
        self::assertStringStartsWith('No fue posible conectar con la base de datos (SQLSTATE ', $r['mensaje']);
        foreach ($sinteticas as $valor) {
            self::assertStringNotContainsString($valor, $r['mensaje']);
            self::assertStringNotContainsString($valor, $r['salida'], 'Tampoco en la salida del proceso.');
        }
    }

    /** Precedencia: entorno del sistema > .env > (sin valor). Con el .env local, conecta; el entorno lo sobrescribe. */
    public function test_precedencia_y_conexion_valida(): void
    {
        Env::load(dirname(__DIR__) . '/.env');
        if (getenv('DB_DATABASE') === false) {
            self::markTestSkipped('Sin .env local.');
        }

        // SEC-01 Fase B: el hijo usa la cuenta restringida de pruebas (heredada del
        // bootstrap), nunca la cuenta del .env operativo.
        $conEnv = $this->conectar([
            'DB_DATABASE' => 'snies_mvc_test',
            'DB_USERNAME' => (string) getenv('DB_USERNAME'),
            'DB_PASSWORD' => (string) getenv('DB_PASSWORD'),
        ], true);
        self::assertSame('ok', $conEnv['clase'], $conEnv['mensaje']);
        self::assertSame('snies_mvc_test', $conEnv['mensaje'], 'La variable del entorno prevalece sobre el .env.');
    }

    /**
     * @param array<string, string> $entorno variables visibles para el subproceso
     * @return array{clase: string, mensaje: string, salida: string}
     */
    private function conectar(array $entorno, bool $cargarEnv = false): array
    {
        $raiz = dirname(__DIR__);
        $script = '<?php require ' . var_export($raiz . '/vendor/autoload.php', true) . ';'
            . ($cargarEnv ? '\Nucleo\Env::load(' . var_export($raiz . '/.env', true) . ');' : '')
            . 'try { $p = \Nucleo\Database::getConnection(); echo json_encode(["clase" => "ok", "mensaje" => $p->query("SELECT DATABASE()")->fetchColumn()]); }'
            . ' catch (\Throwable $e) { echo json_encode(["clase" => get_class($e), "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE); }';
        $ruta = sys_get_temp_dir() . '/seg008_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($ruta, $script);

        $base = ['PATH' => (string) getenv('PATH')];
        $proceso = proc_open([PHP_BINARY, $ruta], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, $raiz, $base + $entorno);
        $salida = stream_get_contents($tubos[1]) . stream_get_contents($tubos[2]);
        fclose($tubos[1]);
        fclose($tubos[2]);
        proc_close($proceso);
        @unlink($ruta);

        $datos = json_decode((string) strstr($salida, '{'), true) ?? ['clase' => '?', 'mensaje' => $salida];

        return $datos + ['salida' => $salida];
    }
}
