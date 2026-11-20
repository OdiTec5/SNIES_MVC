<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso": guardas de autorización/CSRF de las acciones
 * administrativas NUEVAS de este sprint (`TablaReferenciaAdminController`,
 * `DashboardAdminController::reiniciarProgreso`). Mismo patrón de
 * subproceso que `ManualAdminControllerTest` (las acciones exitosas
 * terminan en `redirect()`/`exit()`, que mataría el proceso de PHPUnit si
 * se llamaran en el mismo proceso — ver su docblock).
 *
 * No prueba el camino de ÉXITO de crear/reemplazar una tabla de
 * referencia (exige `is_uploaded_file()`, solo cierto en una petición
 * HTTP real — misma limitación documentada en
 * `DocumentoAyudaServiceTablaReferenciaTest`): eso se verificó con
 * peticiones HTTP reales (curl) contra el servidor local, según el
 * informe de este sprint. Esta clase cubre lo que SÍ es determinista:
 * los guardas, que se evalúan ANTES de tocar `$_FILES`.
 */
class AdminAccionesNuevasPermisosTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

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
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }

        $this->pdo->prepare("DELETE FROM configuraciones WHERE clave IN ('dashboard.progreso.punto_corte', 'dashboard.progreso.punto_corte_carga_id')")
            ->execute();
        $this->pdo->prepare("DELETE FROM actividad_log WHERE accion = 'dashboard_progreso_reiniciado'")->execute();
    }

    // ===================== TablaReferenciaAdminController =====================

    public function test_operador_no_puede_crear_una_tabla_de_referencia(): void
    {
        $operador = $this->crearUsuarioOperador();

        $resultado = $this->ejecutarEnSubproceso(
            $operador,
            '(new \Controlador\TablaReferenciaAdminController())->crear();'
        );

        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM documentos_ayuda WHERE tipo = 'tabla_referencia'")->fetchColumn(),
            'Un operador no debe poder crear una tabla de referencia: ' . $resultado['salida']
        );
    }

    public function test_operador_no_puede_eliminar_una_tabla_de_referencia(): void
    {
        $operador = $this->crearUsuarioOperador();
        $id = $this->insertarTablaReferenciaDirecta();

        $this->ejecutarEnSubproceso(
            $operador,
            '(new \Controlador\TablaReferenciaAdminController())->eliminar(' . var_export((string) $id, true) . ');'
        );

        $activo = $this->pdo->prepare('SELECT activo FROM documentos_ayuda WHERE id = :id');
        $activo->execute(['id' => $id]);

        self::assertSame(1, (int) $activo->fetchColumn(), 'Un operador no debe poder eliminar una tabla de referencia ajena a su permiso.');
    }

    public function test_token_csrf_invalido_no_elimina_nada(): void
    {
        $id = $this->insertarTablaReferenciaDirecta();

        $this->ejecutarEnSubproceso(
            $this->idUsuarioAdmin(),
            '(new \Controlador\TablaReferenciaAdminController())->eliminar(' . var_export((string) $id, true) . ');',
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        $activo = $this->pdo->prepare('SELECT activo FROM documentos_ayuda WHERE id = :id');
        $activo->execute(['id' => $id]);

        self::assertSame(1, (int) $activo->fetchColumn(), 'Un token CSRF inválido no debe poder eliminar nada.');
    }

    public function test_renombrar_id_inexistente_responde_404_sin_lanzar_excepcion_al_operador(): void
    {
        $this->comoAdmin();

        $_POST = ['_csrf_token' => csrf_token(), 'titulo' => 'Cualquiera'];
        http_response_code(200);

        ob_start();
        (new \Controlador\TablaReferenciaAdminController())->renombrar((string) PHP_INT_MAX);
        ob_get_clean();

        self::assertSame(404, http_response_code());
    }

    // ===================== DashboardAdminController::reiniciarProgreso() =====================

    public function test_operador_no_puede_reiniciar_el_progreso(): void
    {
        $operador = $this->crearUsuarioOperador();

        $this->ejecutarEnSubproceso(
            $operador,
            '(new \Controlador\DashboardAdminController())->reiniciarProgreso();'
        );

        self::assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM configuraciones WHERE clave = 'dashboard.progreso.punto_corte'"
            )->fetchColumn(),
            'Un operador no debe poder reiniciar el progreso de plantillas.'
        );
    }

    public function test_token_csrf_invalido_no_reinicia_el_progreso(): void
    {
        $this->ejecutarEnSubproceso(
            $this->idUsuarioAdmin(),
            '(new \Controlador\DashboardAdminController())->reiniciarProgreso();',
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        self::assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM configuraciones WHERE clave = 'dashboard.progreso.punto_corte'"
            )->fetchColumn()
        );
    }

    public function test_administrador_si_puede_reiniciar_el_progreso(): void
    {
        $resultado = $this->ejecutarEnSubproceso(
            $this->idUsuarioAdmin(),
            '(new \Controlador\DashboardAdminController())->reiniciarProgreso();'
        );

        self::assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM configuraciones WHERE clave = 'dashboard.progreso.punto_corte'"
            )->fetchColumn(),
            'Un administrador sí debe poder reiniciar el progreso: ' . $resultado['salida']
        );
    }

    // ===================== Helpers =====================

    private function comoAdmin(): void
    {
        $_SESSION['auth_user'] = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
    }

    private function idUsuarioAdmin(): int
    {
        $id = $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        return (int) $id;
    }

    private function crearUsuarioOperador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            "INSERT INTO users (nombre, email, password, activo) VALUES ('Operador Prueba Admin Nuevo', :email, :password, 1)",
            [
                'email' => "operador-admin-nuevo-$sufijo@snies.local",
                'password' => password_hash('prueba-admin-nuevo', PASSWORD_DEFAULT),
            ]
        );

        $rolOperadorId = $this->pdo->query("SELECT id FROM roles WHERE slug = 'operador'")->fetchColumn();

        if ($rolOperadorId === false) {
            self::markTestSkipped("Requiere el rol 'operador' ya sembrado.");
        }

        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
            ->execute(['user_id' => $userId, 'rol_id' => $rolOperadorId]);
        $this->creados[] = ['tabla' => 'usuario_rol', 'id' => $userId, 'columnaId' => 'user_id'];

        return $userId;
    }

    private function insertarTablaReferenciaDirecta(): int
    {
        $this->pdo->prepare(
            "INSERT INTO documentos_ayuda (titulo, tipo, nombre_archivo_original, activo, fecha_publicacion)
             VALUES ('Tabla de prueba permisos', 'tabla_referencia', 'prueba.xlsx', 1, CURDATE())"
        )->execute();

        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => 'documentos_ayuda', 'id' => $id];

        return $id;
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarEnSubproceso(int $userId, string $instruccion, ?string $tokenEnviado = null): array
    {
        $tokenReal = 'subprocess-' . bin2hex(random_bytes(4));
        $tokenPost = $tokenEnviado ?? $tokenReal;

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($tokenReal, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($tokenPost, true) . ', "titulo" => "Prueba"];' . "\n"
            . '$_FILES = [];' . "\n"
            . $instruccion . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);
        @unlink($rutaScript);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }
}
