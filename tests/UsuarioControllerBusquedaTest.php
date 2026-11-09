<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Auditoría de seguridad "ARREGLALO CON LOS MEJORES ESTANDARES DE ALTA
 * SEGURIDAD SQL": `UsuarioController::index()` reutilizaba el mismo
 * marcador con nombre (`:q`) dos veces en una sola consulta preparada
 * (`u.nombre LIKE :q OR u.email LIKE :q`). Con `PDO::ATTR_EMULATE_PREPARES
 * => false` (ver `nucleo/Database.php`), el protocolo nativo de MySQL
 * rechaza esto con `SQLSTATE[HY093]: Invalid parameter number` —
 * reproducido en vivo contra `GET /admin/usuarios?q=admin` (un valor
 * completamente benigno, sin relación con inyección SQL: el fallo era de
 * disponibilidad, no de seguridad — la vinculación de parámetros nunca
 * llegó a ejecutarse de forma insegura, simplemente lanzaba una excepción
 * antes de consultar nada).
 *
 * Corrección: dos marcadores distintos (`:q1`/`:q2`) vinculados al mismo
 * valor — mismo patrón ya usado en `ParticipanteController`
 * (`:q1`/`:q2`/`:q3`/`:q4`).
 *
 * Esta prueba fija el comportamiento correcto para que una futura edición
 * no reintroduzca el mismo marcador repetido por accidente.
 */
class UsuarioControllerBusquedaTest extends TestCase
{
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql (ejecutar con C:\xampp\php\php.exe).');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
    }

    protected function tearDown(): void
    {
        $_GET = [];
        unset($_SESSION['auth_user']);
    }

    /**
     * Reproduce exactamente el caso real que fallaba: buscar por `q` NO
     * debe lanzar ninguna excepción PDO — antes de la corrección, esto
     * siempre terminaba en `SQLSTATE[HY093]`.
     */
    public function test_busqueda_por_q_no_lanza_excepcion_pdo(): void
    {
        $this->comoAdmin();
        $_GET['q'] = 'admin';

        ob_start();

        try {
            (new \Controlador\UsuarioController())->index();
        } catch (\PDOException $e) {
            ob_end_clean();
            self::fail('La búsqueda por "q" no debe lanzar PDOException: ' . $e->getMessage());
        }

        $salida = ob_get_clean();

        self::assertStringContainsString('<table', $salida, 'Debe renderizar el listado normalmente, no un error.');
    }

    /** El filtro de búsqueda debe coincidir tanto por nombre como por correo (confirma que :q1/:q2 llevan el mismo valor). */
    public function test_busqueda_coincide_por_nombre_y_por_correo(): void
    {
        $sufijo = bin2hex(random_bytes(4));
        $this->pdo->prepare(
            "INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)"
        )->execute([
            'n' => "ZzUsuarioPruebaBusqueda $sufijo",
            'e' => "otro-correo-$sufijo@example.test",
            'p' => password_hash('x', PASSWORD_DEFAULT),
        ]);
        $idPorNombre = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            "INSERT INTO users (nombre, email, password, activo) VALUES (:n, :e, :p, 1)"
        )->execute([
            'n' => "Otro Nombre Cualquiera $sufijo",
            'e' => "zzcorreo-busqueda-$sufijo@example.test",
            'p' => password_hash('x', PASSWORD_DEFAULT),
        ]);
        $idPorCorreo = (int) $this->pdo->lastInsertId();

        try {
            $this->comoAdmin();

            $_GET['q'] = "ZzUsuarioPruebaBusqueda $sufijo";
            ob_start();
            (new \Controlador\UsuarioController())->index();
            $salidaPorNombre = ob_get_clean();
            self::assertStringContainsString("ZzUsuarioPruebaBusqueda $sufijo", $salidaPorNombre);

            $_GET['q'] = "zzcorreo-busqueda-$sufijo";
            ob_start();
            (new \Controlador\UsuarioController())->index();
            $salidaPorCorreo = ob_get_clean();
            self::assertStringContainsString("zzcorreo-busqueda-$sufijo@example.test", $salidaPorCorreo);
        } finally {
            $this->pdo->prepare('DELETE FROM users WHERE id IN (:a, :b)')
                ->execute(['a' => $idPorNombre, 'b' => $idPorCorreo]);
        }
    }

    /**
     * Auditoría SQL: ningún `prepare()` del proyecto reutiliza el mismo
     * marcador con nombre dos veces dentro de una sola consulta — barrido
     * estático vía tokenizer (no heurística de texto) sobre controlador/,
     * servicio/ y nucleo/, el mismo método usado para encontrar y
     * confirmar este defecto.
     */
    public function test_ningun_prepare_del_proyecto_reutiliza_un_marcador_con_nombre(): void
    {
        $raiz = dirname(__DIR__);
        $directorios = ['controlador', 'servicio', 'nucleo'];
        $hallazgos = [];

        foreach ($directorios as $dir) {
            $ruta = $raiz . '/' . $dir;

            if (!is_dir($ruta)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($ruta, \FilesystemIterator::SKIP_DOTS));

            foreach ($it as $archivo) {
                if ($archivo->getExtension() !== 'php') {
                    continue;
                }

                $hallazgos = array_merge($hallazgos, $this->marcadoresRepetidos($archivo->getPathname()));
            }
        }

        self::assertSame([], $hallazgos, "Marcadores con nombre repetidos dentro de una misma consulta:\n" . implode("\n", $hallazgos));
    }

    private function comoAdmin(): void
    {
        $id = $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        $_SESSION['auth_user'] = ['id' => (int) $id, 'nombre' => 'Admin', 'email' => 'admin@snies.local'];
    }

    /**
     * @return list<string>
     */
    private function marcadoresRepetidos(string $archivo): array
    {
        $codigo = file_get_contents($archivo);
        $tokens = token_get_all($codigo);
        $n = count($tokens);
        $hallazgos = [];

        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];

            if (!is_array($tok) || $tok[0] !== T_STRING || $tok[1] !== 'prepare') {
                continue;
            }

            $j = $i + 1;
            while ($j < $n && $tokens[$j] !== '(') {
                $j++;
            }

            if ($j >= $n) {
                continue;
            }

            $depth = 1;
            $sql = '';

            for ($k = $j + 1; $k < $n && $depth > 0; $k++) {
                $t = $tokens[$k];

                if ($t === '(') {
                    $depth++;

                    continue;
                }

                if ($t === ')') {
                    $depth--;

                    continue;
                }

                if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_STRING_VARNAME], true)) {
                    $sql .= $t[1];
                }
            }

            if (preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $sql, $m) === 0) {
                continue;
            }

            foreach (array_count_values($m[0]) as $nombre => $veces) {
                if ($veces > 1) {
                    $linea = is_array($tok) ? $tok[2] : 0;
                    $hallazgos[] = "{$archivo}:{$linea} reutiliza {$nombre} {$veces} veces en la misma consulta";
                }
            }
        }

        return $hallazgos;
    }
}
