<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * INC-005: cierre de sesión de extremo a extremo. `logout()` termina en
 * `redirect()`/`exit()` y depende de la cookie de sesión, así que se
 * prueba con peticiones HTTP reales contra el servidor embebido de PHP
 * (front controller, router, cookies y archivos de sesión reales). La
 * expiración de la sesión en el servidor se simula borrando su archivo,
 * igual que hace el recolector de PHP.
 *
 * Crea dos usuarios sintéticos (administrador y operador) y los elimina
 * al terminar. Solo se ejecuta contra una base cuyo nombre termina en
 * `_test`.
 */
class AuthLogoutTest extends TestCase
{
    private const CLAVE = 'Prueba-INC005-logout';
    private const MENSAJE_403 = 'No fue posible cerrar la sesión porque la solicitud ya no es válida.';

    private static ?PDO $pdo = null;

    /** @var resource|null */
    private static $servidor = null;

    private static string $base = '';
    private static string $dirSesiones = '';

    /** @var array<string, array{id:int,email:string}> */
    private static array $usuarios = [];

    public static function setUpBeforeClass(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        try {
            self::$pdo = Database::getConnection();
        } catch (\Throwable) {
            return;
        }

        if (!str_ends_with((string) self::$pdo->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
            return;
        }

        $roles = self::$pdo->query("SELECT slug, id FROM roles WHERE slug IN ('admin', 'operador')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($roles) !== 2) {
            return;
        }

        $institucion = self::$pdo->query('SELECT id FROM instituciones ORDER BY id LIMIT 1')->fetchColumn();
        foreach (['admin', 'operador'] as $rol) {
            $email = 'phpunit-inc005-' . $rol . '-' . bin2hex(random_bytes(3)) . '@prueba.local';
            self::$pdo->prepare('INSERT INTO users (institucion_id, nombre, email, password, activo) VALUES (?, ?, ?, ?, 1)')
                ->execute([$institucion === false ? null : $institucion, "phpunit INC-005 {$rol} (sintético)", $email, password_hash(self::CLAVE, PASSWORD_DEFAULT)]);
            $id = (int) self::$pdo->lastInsertId();
            self::$pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (?, ?)')->execute([$id, $roles[$rol]]);
            self::$usuarios[$rol] = ['id' => $id, 'email' => $email];
        }

        self::$dirSesiones = sys_get_temp_dir() . '/phpunit_inc005_sesiones_' . bin2hex(random_bytes(4));
        mkdir(self::$dirSesiones, 0700);

        $sonda = stream_socket_server('tcp://127.0.0.1:0');
        $puerto = (int) substr((string) strrchr((string) stream_socket_get_name($sonda, false), ':'), 1);
        fclose($sonda);

        $comando = [PHP_BINARY, '-d', 'session.save_path=' . self::$dirSesiones, '-d', 'session.gc_probability=0',
            '-d', 'display_errors=0', '-S', "127.0.0.1:{$puerto}", '-t', 'public', 'public/index.php'];
        $nulo = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$servidor = proc_open($comando, [1 => ['file', $nulo, 'w'], 2 => ['file', $nulo, 'w']], $pipes, dirname(__DIR__));
        self::$base = "http://127.0.0.1:{$puerto}";

        for ($i = 0; $i < 100; $i++) {
            $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.1);
            if ($conexion !== false) {
                fclose($conexion);

                return;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$servidor)) {
            proc_terminate(self::$servidor);
            proc_close(self::$servidor);
        }
        self::$servidor = null;

        foreach (self::$usuarios as $u) {
            self::$pdo->prepare('DELETE FROM actividad_log WHERE user_id = ?')->execute([$u['id']]);
            self::$pdo->prepare('DELETE FROM usuario_rol WHERE user_id = ?')->execute([$u['id']]);
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$u['id']]);
            self::$pdo->prepare('DELETE FROM intentos_login WHERE identificador = ?')->execute([$u['email']]);
        }
        self::$usuarios = [];

        if (self::$dirSesiones !== '' && is_dir(self::$dirSesiones)) {
            array_map('unlink', glob(self::$dirSesiones . '/*') ?: []);
            rmdir(self::$dirSesiones);
        }
    }

    protected function setUp(): void
    {
        if (self::$servidor === null || count(self::$usuarios) !== 2) {
            self::markTestSkipped('Requiere MariaDB, una base *_test con los roles admin y operador, y el servidor embebido de PHP.');
        }
    }

    // ---------- T1, T2, T4, T11: cierre legítimo ----------

    public function test_t1_administrador_cierra_desde_el_dashboard_y_las_rutas_protegidas_exigen_login(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'admin');
        $token = $this->tokenDe($jar, '/dashboard');
        $id = $this->sesionId($jar);
        $antes = $this->cierresRegistrados('admin');

        $r = $this->post($jar, '/logout', ['_csrf_token' => $token]);

        self::assertSame(302, $r['codigo']);
        self::assertSame('/login', $r['location']);
        self::assertFileDoesNotExist(self::$dirSesiones . '/sess_' . $id, 'La sesión cerrada no debe seguir existiendo en el servidor.');
        self::assertSame($antes + 1, $this->cierresRegistrados('admin'));

        foreach (['/dashboard', '/mis-modulos', '/perfil'] as $ruta) {
            self::assertSame(['codigo' => 302, 'location' => '/login'], $this->sinCuerpo($this->get($jar, $ruta)), $ruta);
        }
        // Reutilizar la cookie anterior tampoco devuelve la sesión.
        $viejo = ['snies_mvc_session' => $id];
        self::assertSame(['codigo' => 302, 'location' => '/login'], $this->sinCuerpo($this->get($viejo, '/dashboard')));
    }

    public function test_t2_operador_cierra_desde_un_modulo(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'operador');
        $token = $this->tokenDe($jar, '/mis-modulos');

        $r = $this->post($jar, '/logout', ['_csrf_token' => $token]);

        self::assertSame(302, $r['codigo']);
        self::assertSame('/login', $r['location']);
        self::assertSame(['codigo' => 302, 'location' => '/login'], $this->sinCuerpo($this->get($jar, '/mis-modulos')));
    }

    // ---------- T3, T8, T10: no hay sesión autenticada → login ----------

    public function test_t3_sesion_expirada_en_el_servidor_redirige_al_login(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'admin');
        $token = $this->tokenDe($jar, '/dashboard');
        unlink(self::$dirSesiones . '/sess_' . $this->sesionId($jar));

        $r = $this->post($jar, '/logout', ['_csrf_token' => $token]);

        self::assertSame(302, $r['codigo']);
        self::assertSame('/login', $r['location']);
        self::assertStringNotContainsString('Solicitud inválida', $r['cuerpo']);
    }

    public function test_t8_segunda_pestana_tras_cerrar_en_la_primera_redirige_al_login(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'admin');
        $tokenA = $this->tokenDe($jar, '/dashboard');
        $tokenB = $this->tokenDe($jar, '/mis-modulos');

        self::assertSame('/login', $this->post($jar, '/logout', ['_csrf_token' => $tokenA])['location']);
        $b = $this->post($jar, '/logout', ['_csrf_token' => $tokenB]);

        self::assertSame(302, $b['codigo']);
        self::assertSame('/login', $b['location']);
    }

    public function test_t10_segundo_intento_de_cierre_redirige_al_login(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'operador');
        $token = $this->tokenDe($jar, '/dashboard');
        $this->post($jar, '/logout', ['_csrf_token' => $token]);

        $r = $this->post($jar, '/logout', ['_csrf_token' => $token]);

        self::assertSame(302, $r['codigo']);
        self::assertSame('/login', $r['location']);
    }

    public function test_sin_cookie_ni_token_redirige_al_login_sin_usar_datos_del_cliente(): void
    {
        $jar = [];
        $r = $this->post($jar, '/logout', ['redirect' => 'https://ejemplo.invalid/', 'next' => '//ejemplo.invalid'], ['Referer: https://ejemplo.invalid/']);

        self::assertSame(302, $r['codigo']);
        self::assertSame('/login', $r['location']);
    }

    // ---------- T5, T6, T9: sesión autenticada + token inválido → 403, sesión intacta ----------

    /**
     * @return array<string, array{0: array<string,string>}>
     */
    public static function tokensNoValidos(): array
    {
        return [
            'T5 token incorrecto' => [['_csrf_token' => str_repeat('0', 64)]],
            'T6 token ausente' => [[]],
            'token vacío' => [['_csrf_token' => '']],
            'token como arreglo' => [['_csrf_token[]' => 'x']],
        ];
    }

    /** @param array<string,string> $datos */
    #[DataProvider('tokensNoValidos')]
    public function test_token_no_valido_con_sesion_autenticada_no_la_cierra(array $datos): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'admin');
        $this->tokenDe($jar, '/dashboard');
        $id = $this->sesionId($jar);
        $antes = $this->cierresRegistrados('admin');

        $r = $this->post($jar, '/logout', $datos);

        self::assertSame(403, $r['codigo']);
        self::assertNull($r['location']);
        self::assertStringContainsString(self::MENSAJE_403, $r['cuerpo']);
        self::assertStringContainsString('<a href="/dashboard">Regrese al panel</a>', $r['cuerpo']);
        self::assertSame($id, $this->sesionId($jar), 'La cookie de sesión no debe cambiar.');
        self::assertSame(200, $this->get($jar, '/dashboard')['codigo'], 'La sesión debe seguir autenticada.');
        self::assertSame($antes, $this->cierresRegistrados('admin'), 'No debe registrarse un cierre de sesión.');
    }

    public function test_t9_otra_pestana_cerro_y_volvio_a_entrar_la_pagina_antigua_no_cierra_la_sesion_nueva(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'operador');
        $tokenB = $this->tokenDe($jar, '/dashboard');
        $this->post($jar, '/logout', ['_csrf_token' => $tokenB]);
        $this->iniciarSesion($jar, 'operador');

        $b = $this->post($jar, '/logout', ['_csrf_token' => $tokenB]);

        self::assertSame(403, $b['codigo']);
        self::assertStringContainsString(self::MENSAJE_403, $b['cuerpo']);
        self::assertSame(200, $this->get($jar, '/dashboard')['codigo']);

        $nuevo = $this->tokenDe($jar, '/dashboard');
        self::assertNotSame($tokenB, $nuevo);
        self::assertSame('/login', $this->post($jar, '/logout', ['_csrf_token' => $nuevo])['location']);
    }

    // ---------- T7: GET nunca cierra ----------

    public function test_t7_get_a_logout_no_cierra_la_sesion(): void
    {
        $jar = [];
        $this->iniciarSesion($jar, 'admin');
        $token = $this->tokenDe($jar, '/dashboard');

        self::assertSame(404, $this->get($jar, '/logout?_csrf_token=' . $token)['codigo']);
        self::assertSame(200, $this->get($jar, '/dashboard')['codigo']);
    }

    // ---------- Utilidades HTTP ----------

    /** @param array<string,string> $jar */
    private function iniciarSesion(array &$jar, string $rol): void
    {
        $token = $this->tokenDe($jar, '/login');
        $r = $this->post($jar, '/login', ['_csrf_token' => $token, 'email' => self::$usuarios[$rol]['email'], 'password' => self::CLAVE]);
        self::assertSame(['codigo' => 302, 'location' => '/dashboard'], $this->sinCuerpo($r), 'El inicio de sesión sintético debe funcionar.');
    }

    /** @param array<string,string> $jar */
    private function tokenDe(array &$jar, string $ruta): string
    {
        $r = $this->get($jar, $ruta);
        self::assertSame(200, $r['codigo'], $ruta);
        self::assertMatchesRegularExpression('/name="_csrf_token" value="([0-9a-f]{64})"/', $r['cuerpo'], $ruta);
        preg_match('/name="_csrf_token" value="([0-9a-f]{64})"/', $r['cuerpo'], $m);

        return $m[1];
    }

    /** @param array<string,string> $jar */
    private function sesionId(array $jar): string
    {
        self::assertArrayHasKey('snies_mvc_session', $jar);

        return $jar['snies_mvc_session'];
    }

    private function cierresRegistrados(string $rol): int
    {
        $s = self::$pdo->prepare("SELECT COUNT(*) FROM actividad_log WHERE user_id = ? AND accion = 'logout'");
        $s->execute([self::$usuarios[$rol]['id']]);

        return (int) $s->fetchColumn();
    }

    /** @param array<string,string> $jar */
    private function get(array &$jar, string $ruta): array
    {
        return $this->peticion($jar, 'GET', $ruta, null, []);
    }

    /**
     * @param array<string,string> $jar
     * @param array<string,string> $datos
     * @param list<string> $cabeceras
     */
    private function post(array &$jar, string $ruta, array $datos, array $cabeceras = []): array
    {
        return $this->peticion($jar, 'POST', $ruta, http_build_query($datos), ['Content-Type: application/x-www-form-urlencoded', ...$cabeceras]);
    }

    /**
     * @param array<string,string> $jar
     * @param list<string> $cabeceras
     * @return array{codigo:int,location:?string,cuerpo:string}
     */
    private function peticion(array &$jar, string $metodo, string $ruta, ?string $cuerpo, array $cabeceras): array
    {
        if ($jar !== []) {
            $cabeceras[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($jar), $jar));
        }
        $contexto = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => implode("\r\n", $cabeceras),
            'content' => $cuerpo ?? '',
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $respuesta = (string) file_get_contents(self::$base . $ruta, false, $contexto);
        $lineas = $http_response_header ?? [];

        preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($lineas[0] ?? ''), $m);
        $location = null;
        foreach ($lineas as $linea) {
            if (stripos($linea, 'Location:') === 0) {
                $location = (string) preg_replace('#^https?://[^/]+#', '', trim(substr($linea, 9)));
            }
            if (stripos($linea, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $linea, $c)) {
                if ($c[2] === '' || $c[2] === 'deleted') {
                    unset($jar[$c[1]]);
                } else {
                    $jar[$c[1]] = $c[2];
                }
            }
        }

        return ['codigo' => (int) ($m[1] ?? 0), 'location' => $location, 'cuerpo' => $respuesta];
    }

    /** @param array{codigo:int,location:?string,cuerpo:string} $r */
    private function sinCuerpo(array $r): array
    {
        return ['codigo' => $r['codigo'], 'location' => $r['location']];
    }
}
