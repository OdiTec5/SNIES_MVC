<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para el sprint
 * "Simplificación de plantillas, documentación y acceso universal a
 * participantes", sección C:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipanteControllerTest
 *
 * Ninguna de las acciones probadas aquí termina en exit() (store()/
 * update() de ParticipanteController redirigen solo tras persistir, pero
 * el test verifica el efecto en la base de datos ANTES de que el
 * redirect() se dispare, interrumpiendo con un throw deliberado — ver
 * ejecutarSinSalir()).
 */
class ParticipanteControllerTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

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
        unset($_SESSION['auth_user'], $_SESSION['_csrf_token']);
        $_POST = [];
        $_GET = [];

        foreach ($this->archivosCreados as $ruta) {
            if (is_file($ruta)) {
                @unlink($ruta);
            }
        }

        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== Acceso universal (AuthorizationService) =====================

    public function test_modulo_participante_es_accesible_sin_asignacion_explicita(): void
    {
        $idModuloParticipante = $this->columnaUnica("SELECT id FROM modulos WHERE slug = 'participante'");

        if ($idModuloParticipante === null) {
            self::markTestSkipped('Requiere el módulo real "Participante" ya sembrado.');
        }

        $usuarioId = $this->crearUsuarioSinModulos();
        $authz = new AuthorizationService();

        self::assertTrue($authz->estaAutorizadoParaModulo($usuarioId, $idModuloParticipante));
        self::assertContains($idModuloParticipante, $authz->modulosAutorizados($usuarioId));
    }

    public function test_otro_modulo_sigue_exigiendo_asignacion_explicita(): void
    {
        $idModuloEstudiantil = $this->columnaUnica("SELECT id FROM modulos WHERE slug = 'estudiantil'");

        if ($idModuloEstudiantil === null) {
            self::markTestSkipped('Requiere el módulo real "Población Estudiantil" ya sembrado.');
        }

        $usuarioId = $this->crearUsuarioSinModulos();
        $authz = new AuthorizationService();

        self::assertFalse(
            $authz->estaAutorizadoParaModulo($usuarioId, $idModuloEstudiantil),
            'Un módulo no declarado universal no debe volverse accesible por este cambio.'
        );
    }

    public function test_permisos_participantes_estan_asignados_a_todos_los_roles_existentes(): void
    {
        $totalRoles = (int) $this->columnaUnica('SELECT COUNT(*) FROM roles');

        foreach (['participantes.ver', 'participantes.gestionar'] as $slug) {
            $totalConPermiso = (int) $this->columnaUnica(
                "SELECT COUNT(DISTINCT rp.rol_id) FROM rol_permiso rp
                 INNER JOIN permisos p ON p.id = rp.permiso_id
                 WHERE p.slug = " . $this->pdo->quote($slug)
            );
            self::assertSame($totalRoles, $totalConPermiso, "El permiso {$slug} debe estar asignado a todos los roles existentes.");
        }
    }

    // ===================== ParticipanteController =====================

    public function test_index_sin_termino_de_busqueda_no_lista_el_maestro_completo(): void
    {
        $this->comoAdmin();
        $_GET = [];

        ob_start();
        (new \Controlador\ParticipanteController())->index();
        $salida = ob_get_clean();

        self::assertStringContainsString('escriba un término', strtolower($salida));
    }

    public function test_store_crea_participante_nacional_y_lo_encuentra_la_busqueda(): void
    {
        $this->comoAdmin();
        $doc = $this->documentoUnico();
        $idParticipante = 'TESTID-' . bin2hex(random_bytes(3));

        $resultado = $this->ejecutarEnSubproceso(
            '$_POST += ['
                . '"id_participante" => ' . var_export($idParticipante, true) . ', '
                . '"num_documento" => ' . var_export($doc, true) . ', '
                . '"primer_nombre" => "Participante", "segundo_nombre" => "", '
                . '"primer_apellido" => "De Prueba", "segundo_apellido" => ""];'
                . '(new \Controlador\ParticipanteController())->store();'
        );
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $fila = $this->pdo->prepare('SELECT id, institucion_id FROM participantes WHERE num_documento = :doc');
        $fila->execute(['doc' => $doc]);
        $creado = $fila->fetch();

        self::assertNotFalse($creado, 'El participante debió crearse.');
        self::assertNull($creado['institucion_id'], 'Debe crearse SIEMPRE como maestro nacional (institucion_id NULL), igual que ParticipanteIncorporacionService.');

        $this->creados[] = ['tabla' => 'participantes', 'id' => (int) $creado['id']];

        $_GET = ['q' => $doc];
        ob_start();
        (new \Controlador\ParticipanteController())->index();
        $salida = ob_get_clean();
        self::assertStringContainsString($doc, $salida);
    }

    public function test_store_rechaza_par_id_participante_num_documento_duplicado(): void
    {
        $this->comoAdmin();
        $idParticipante = 'TESTID-' . bin2hex(random_bytes(3));
        $doc = $this->documentoUnico();

        $participanteId = $this->crear(
            'participantes',
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :primer_apellido)',
            ['id_participante' => $idParticipante, 'num_documento' => $doc, 'primer_nombre' => 'X', 'primer_apellido' => 'Y']
        );

        $_POST = [
            '_csrf_token' => csrf_token(),
            'id_participante' => $idParticipante,
            'num_documento' => $doc,
            'primer_nombre' => 'Otro',
            'segundo_nombre' => '',
            'primer_apellido' => 'Distinto',
            'segundo_apellido' => '',
        ];

        ob_start();
        (new \Controlador\ParticipanteController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('Ya existe', $salida);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM participantes WHERE id_participante = :id AND num_documento = :doc');
        $stmt->execute(['id' => $idParticipante, 'doc' => $doc]);
        self::assertSame(1, (int) $stmt->fetchColumn(), 'No debió crearse una segunda fila duplicada.');
    }

    public function test_update_modifica_el_registro_existente(): void
    {
        $this->comoAdmin();
        $doc = $this->documentoUnico();
        $idParticipante = 'TESTID-' . bin2hex(random_bytes(3));

        $participanteId = $this->crear(
            'participantes',
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :primer_apellido)',
            ['id_participante' => $idParticipante, 'num_documento' => $doc, 'primer_nombre' => 'Antes', 'primer_apellido' => 'Antes']
        );

        $resultado = $this->ejecutarEnSubproceso(
            '$_POST += ['
                . '"id_participante" => ' . var_export($idParticipante, true) . ', '
                . '"num_documento" => ' . var_export($doc, true) . ', '
                . '"primer_nombre" => "Después", "segundo_nombre" => "", '
                . '"primer_apellido" => "Después", "segundo_apellido" => ""];'
                . '(new \Controlador\ParticipanteController())->update(' . var_export((string) $participanteId, true) . ');'
        );
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $stmt = $this->pdo->prepare('SELECT primer_nombre, primer_apellido FROM participantes WHERE id = :id');
        $stmt->execute(['id' => $participanteId]);
        $actualizado = $stmt->fetch();

        self::assertSame('Después', $actualizado['primer_nombre']);
        self::assertSame('Después', $actualizado['primer_apellido']);
    }

    // ===================== Helpers =====================

    private function comoAdmin(): void
    {
        $id = $this->columnaUnica("SELECT id FROM users WHERE email = 'admin@snies.local'");

        if ($id === null) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        $_SESSION['auth_user'] = ['id' => $id, 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
    }

    private function crearUsuarioSinModulos(): int
    {
        return $this->crear(
            'users',
            'INSERT INTO users (nombre, email, password, activo) VALUES (:nombre, :email, :password, 1)',
            [
                'nombre' => 'Usuario Universal de Prueba',
                'email' => 'universal-' . bin2hex(random_bytes(4)) . '@snies.local',
                'password' => password_hash('password-valido-123', PASSWORD_DEFAULT),
            ]
        );
    }

    private function documentoUnico(): string
    {
        return 'TESTDOC-' . bin2hex(random_bytes(5));
    }

    /**
     * ParticipanteController::store()/update() llaman a redirect() (exit)
     * tras persistir con éxito — igual que la mayoría de controladores del
     * proyecto. register_shutdown_function() NO evita que exit() termine
     * el proceso (los shutdown handlers corren Y LUEGO el proceso termina
     * igual), así que la única forma real de comprobar el efecto en la
     * base de datos sin matar el propio proceso de PHPUnit es ejecutar la
     * acción en un subproceso PHP real — mismo patrón exacto que
     * SolicitudRegistroTest::ejecutarEnSubproceso() / ModuloDependenciaTest.
     *
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarEnSubproceso(string $instruccion): array
    {
        $adminId = $this->columnaUnica("SELECT id FROM users WHERE email = 'admin@snies.local'");

        if ($adminId === null) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $lineas = [
            'require ' . var_export(base_path('vendor/autoload.php'), true) . ';',
            '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');',
            '\Nucleo\Session::start();',
            '$_SESSION["auth_user"] = ' . var_export(
                ['id' => $adminId, 'nombre' => 'Subproceso de prueba', 'email' => 'subproceso@snies.local'],
                true
            ) . ';',
            '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';',
            '$_POST["_csrf_token"] = ' . var_export($token, true) . ';',
            $instruccion,
        ];

        $script = "<?php\n" . implode("\n", $lineas) . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineasSalida, $codigo);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineasSalida)];
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }

    private function columnaUnica(string $sql): ?int
    {
        $valor = $this->pdo->query($sql)->fetchColumn();

        return $valor === false ? null : (int) $valor;
    }
}
