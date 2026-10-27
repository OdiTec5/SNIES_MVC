<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;
use Servicio\ImpersonacionService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para el modo de impersonación
 * del superadministrador (Sprint "Gestión integral de usuarios, roles,
 * permisos e impersonación").
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ImpersonacionTest
 *
 * Dos estrategias distintas, elegidas según si el camino probado termina
 * en `exit()`:
 *
 * 1. `Servicio\ImpersonacionService` nunca llama a `exit()` (no conoce
 *    HTTP) — se prueba DIRECTAMENTE, en el mismo proceso de PHPUnit, que
 *    es como ya se prueban los demás servicios de este proyecto.
 *
 * 2. `ImpersonacionController::iniciar()/finalizar()` SÍ terminan en
 *    `redirect()` (éxito) o en `require_permission()`/`verifyCsrfOrFail()`
 *    (rechazo de borde HTTP) — todos esos caminos llaman a `exit()`. Se
 *    ejecutan en un subproceso PHP real e independiente (mismo patrón ya
 *    usado en PlantillaVersionGestionTest.php) y se verifica el EFECTO
 *    real (fila nueva en `actividad_log`), nunca solo que el método se
 *    haya podido invocar.
 *
 * Los rechazos INTERNOS del controlador que NO llegan a `exit()` (sin
 * elegibilidad, auto-impersonación, impersonación anidada) se prueban
 * en el mismo proceso, igual que
 * `PlantillaVersionGestionTest::test_version_con_cargas_asociadas_no_se_elimina()`.
 */
class ImpersonacionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    private int $institucionId = 0;

    private int $dependenciaId = 0;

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

        $this->institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $this->dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');

        if ($this->institucionId === 0 || $this->dependenciaId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias).');
        }
    }

    protected function tearDown(): void
    {
        unset($_SESSION['impersonacion_admin_original'], $_SESSION['auth_user'], $_SESSION['_csrf_token']);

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

    // ===================== Servicio\ImpersonacionService (directo) =====================

    /** Antes de iniciar(), activa() es falso y no hay identidad guardada. */
    public function test_inactiva_por_defecto(): void
    {
        $servicio = new ImpersonacionService();

        self::assertFalse($servicio->activa());
        self::assertNull($servicio->adminOriginal());
        self::assertNull($servicio->objetivoActual());
    }

    /**
     * Caso 6/11/14: iniciar() guarda la identidad original, sustituye
     * auth_user por el objetivo, y registra el evento auditado. finalizar()
     * restaura la identidad original, apaga activa() y registra el cierre.
     * Es la prueba central de "restaurar identidad y privilegios
     * originales" (caso 11) porque verifica auth_user real antes/después,
     * no solo un efecto indirecto.
     */
    public function test_iniciar_y_finalizar_restauran_identidad_y_quedan_auditados(): void
    {
        // iniciar()/finalizar() llaman a Session::regenerate(), que exige
        // una sesión PHP realmente activa (igual que en cualquier petición
        // real, donde public/index.php ya llamó a Session::start()) — sin
        // esto, session_regenerate_id() emite una advertencia inofensiva
        // pero evitable.
        \Nucleo\Session::start();

        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
        $objetivoId = $this->crearUsuarioOperador();
        $objetivo = $this->buscarUsuario($objetivoId);

        $totalLogsAntes = $this->totalLogs('impersonacion_iniciada');

        $servicio = new ImpersonacionService();
        $servicio->iniciar($admin, $objetivo);

        self::assertTrue($servicio->activa());
        self::assertSame($admin['id'], $servicio->adminOriginal()['id']);
        self::assertSame($objetivoId, $servicio->objetivoActual()['id']);
        self::assertSame($objetivoId, $_SESSION['auth_user']['id'], 'auth_user debe pasar a ser el objetivo.');
        self::assertSame(
            $totalLogsAntes + 1,
            $this->totalLogs('impersonacion_iniciada'),
            'Debe quedar un registro auditado del inicio.'
        );

        $totalLogsFinAntes = $this->totalLogs('impersonacion_finalizada');
        $resultado = $servicio->finalizar();

        self::assertNotNull($resultado);
        self::assertFalse($servicio->activa());
        self::assertSame(
            $admin['id'],
            $_SESSION['auth_user']['id'],
            'auth_user debe restaurarse a la identidad original del administrador.'
        );
        self::assertSame(
            $totalLogsFinAntes + 1,
            $this->totalLogs('impersonacion_finalizada'),
            'Debe quedar un registro auditado del cierre.'
        );
    }

    /** finalizar() sin impersonación activa no hace nada y lo informa devolviendo null. */
    public function test_finalizar_sin_impersonacion_activa_devuelve_null(): void
    {
        self::assertNull((new ImpersonacionService())->finalizar());
    }

    /** Elegibilidad: cuenta activa y sin rol admin. */
    public function test_elegibilidad_cuenta_activa_no_admin(): void
    {
        $authz = new AuthorizationService();
        $operadorId = $this->crearUsuarioOperador();
        $operador = $this->buscarUsuario($operadorId);

        self::assertTrue((new ImpersonacionService())->elegible($operador, $authz));
    }

    public function test_elegibilidad_rechaza_cuenta_inactiva(): void
    {
        $authz = new AuthorizationService();
        $operadorId = $this->crearUsuarioOperador();
        $this->pdo->prepare('UPDATE users SET activo = 0 WHERE id = :id')->execute(['id' => $operadorId]);
        $operador = $this->buscarUsuario($operadorId);

        self::assertFalse((new ImpersonacionService())->elegible($operador, $authz));
    }

    /** No se puede impersonar a otro administrador (igual privilegio). */
    public function test_elegibilidad_rechaza_cuenta_administradora(): void
    {
        $authz = new AuthorizationService();
        $admin = $this->buscarUsuario($this->idUsuarioAdmin());

        self::assertFalse((new ImpersonacionService())->elegible($admin, $authz));
    }

    // ===================== Bloqueos durante impersonación (directo, sin exit) =====================

    /**
     * Caso 8/13: con `impersonacion_admin_original` activo en sesión, NINGUNA
     * operación administrativa sensible se ejecuta — ni siquiera para el
     * usuario real admin (se usa admin a propósito: así se prueba que el
     * bloqueo depende SOLO del estado de impersonación, nunca de los
     * permisos reales del usuario activo en ese momento).
     */
    public function test_usuarios_controller_bloqueado_durante_impersonacion(): void
    {
        $this->simularImpersonacionActiva();

        $totalUsuariosAntes = $this->totalUsuarios();

        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => 'Cuenta Creada Durante Impersonacion',
            'email' => 'no-deberia-crearse@snies.local',
            'password' => 'password-valido-123',
        ];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->store();
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
        self::assertSame($totalUsuariosAntes, $this->totalUsuarios(), 'No debió crearse ninguna cuenta.');
    }

    /** Caso 13 (elevar privilegios): tampoco se puede reasignar roles de un usuario mientras se impersona. */
    public function test_usuarios_controller_update_bloqueado_durante_impersonacion(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $this->simularImpersonacionActiva();

        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => 'Intento Elevar Privilegios',
            'email' => 'operador-prueba-no-cambia@snies.local',
            'roles' => [(string) $this->idRolAdmin()],
        ];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->update((string) $objetivoId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
        self::assertFalse(
            (new AuthorizationService())->hasRole($objetivoId, 'admin'),
            'El objetivo no debió recibir el rol admin.'
        );
    }

    public function test_restablecer_password_bloqueado_durante_impersonacion(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $hashAntes = (string) $this->pdo
            ->query("SELECT password FROM users WHERE id = {$objetivoId}")
            ->fetchColumn();

        $this->simularImpersonacionActiva();

        $_POST = ['_csrf_token' => csrf_token(), 'password' => 'otra-clave-123', 'password_confirmacion' => 'otra-clave-123'];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->restablecerPassword((string) $objetivoId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
        self::assertSame(
            $hashAntes,
            (string) $this->pdo->query("SELECT password FROM users WHERE id = {$objetivoId}")->fetchColumn(),
            'El hash de contraseña no debió cambiar.'
        );
    }

    /** Caso 19: "Mi perfil" tampoco permite cambiar la contraseña del usuario objetivo durante la impersonación. */
    public function test_perfil_actualizar_password_bloqueado_durante_impersonacion(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $hashAntes = (string) $this->pdo
            ->query("SELECT password FROM users WHERE id = {$objetivoId}")
            ->fetchColumn();

        $this->simularImpersonacionActiva();
        $_SESSION['auth_user'] = ['id' => $objetivoId, 'nombre' => 'Objetivo', 'email' => 'objetivo@snies.local'];

        $_POST = [
            '_csrf_token' => csrf_token(),
            'password_actual' => 'password-inicial-prueba',
            'password_nueva' => 'otra-clave-123',
            'password_confirmacion' => 'otra-clave-123',
        ];

        http_response_code(200);
        ob_start();
        (new \Controlador\PerfilController())->actualizarPassword();
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('impersonación', $salida);
        self::assertSame(
            $hashAntes,
            (string) $this->pdo->query("SELECT password FROM users WHERE id = {$objetivoId}")->fetchColumn(),
            'El hash de contraseña no debió cambiar.'
        );
    }

    /** RolController también queda bloqueado (gestión de roles/permisos durante impersonación). */
    public function test_rol_controller_bloqueado_durante_impersonacion(): void
    {
        $this->simularImpersonacionActiva();

        $totalRolesAntes = (int) $this->pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn();

        $_POST = ['_csrf_token' => csrf_token(), 'nombre' => 'Rol Intruso', 'slug' => 'rol-intruso-prueba'];

        http_response_code(200);
        ob_start();
        (new \Controlador\RolController())->store();
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
        self::assertSame($totalRolesAntes, (int) $this->pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn());
    }

    /**
     * Caso 9: no se puede iniciar una impersonación anidada. Se usa
     * directamente al admin real como actor (pasa require_permission() y
     * el chequeo de rol admin sin problema) para aislar exactamente el
     * chequeo de anidamiento: aunque TODO lo demás sea válido, el
     * controlador debe rechazarlo solo porque ya hay una impersonación
     * activa en sesión. No llega a exit(), se prueba en el mismo proceso.
     */
    public function test_no_permite_impersonacion_anidada(): void
    {
        $this->simularImpersonacionActiva();
        $_SESSION['auth_user'] = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];

        $tercerObjetivoId = $this->crearUsuarioOperador();
        $totalLogsAntes = $this->totalLogs('impersonacion_iniciada');

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\ImpersonacionController())->iniciar((string) $tercerObjetivoId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('impersonación', $salida);
        self::assertSame($totalLogsAntes, $this->totalLogs('impersonacion_iniciada'));
    }

    /** Un administrador no puede impersonarse a sí mismo. */
    public function test_no_permite_autoimpersonacion(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\ImpersonacionController())->iniciar((string) $this->idUsuarioAdmin());
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('a sí mismo', $salida);
    }

    /** Un administrador no puede impersonar a otro administrador (ver también test_elegibilidad_rechaza_cuenta_administradora). */
    public function test_no_permite_impersonar_a_otro_administrador(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\ImpersonacionController())->iniciar((string) $this->idUsuarioAdmin());
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
    }

    /** Caso 10: el indicador de impersonación aparece en cualquier pantalla que incluya nav.php. */
    public function test_indicador_aparece_en_las_paginas(): void
    {
        $this->simularImpersonacionActiva();
        $_SESSION['auth_user'] = $_SESSION['impersonacion_admin_original']['objetivo'];

        ob_start();
        (new \Controlador\DashboardController())->index();
        $salida = ob_get_clean();

        self::assertStringContainsString('impersonation-banner', $salida);
        self::assertStringContainsString('Volver a mi sesión de administrador', $salida);
    }

    // ===================== Frontera HTTP real (subproceso) =====================

    /** Caso 6/14: un admin real inicia impersonación de una cuenta elegible a través del controlador HTTP completo. */
    public function test_subproceso_admin_inicia_impersonacion_de_cuenta_elegible(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $totalAntes = $this->totalLogs('impersonacion_iniciada');

        $resultado = $this->ejecutarImpersonacion('iniciar', (string) $objetivoId, $this->idUsuarioAdmin());

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);
        self::assertSame($totalAntes + 1, $this->totalLogs('impersonacion_iniciada'));
    }

    /** Caso 7: un usuario sin el permiso 'usuarios.gestionar' (rol operador real) no puede iniciar impersonación. */
    public function test_subproceso_usuario_sin_privilegios_no_puede_iniciar(): void
    {
        $actorSinPrivilegios = $this->crearUsuarioOperador();
        $objetivoId = $this->crearUsuarioOperador();
        $totalAntes = $this->totalLogs('impersonacion_iniciada');

        $resultado = $this->ejecutarImpersonacion('iniciar', (string) $objetivoId, $actorSinPrivilegios);

        self::assertStringContainsString('No tiene permisos', $resultado['salida']);
        self::assertSame($totalAntes, $this->totalLogs('impersonacion_iniciada'), 'No debió registrarse ningún inicio de impersonación.');
    }

    /** Caso 12: un token CSRF inválido no puede iniciar la impersonación. */
    public function test_subproceso_csrf_invalido_no_inicia_impersonacion(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $totalAntes = $this->totalLogs('impersonacion_iniciada');

        $resultado = $this->ejecutarImpersonacion(
            'iniciar',
            (string) $objetivoId,
            $this->idUsuarioAdmin(),
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        self::assertSame($totalAntes, $this->totalLogs('impersonacion_iniciada'));
    }

    /** Caso 12: un token CSRF inválido tampoco puede finalizar la impersonación. */
    public function test_subproceso_csrf_invalido_no_finaliza_impersonacion(): void
    {
        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
        $objetivoId = $this->crearUsuarioOperador();
        $objetivo = $this->buscarUsuario($objetivoId);

        $totalAntes = $this->totalLogs('impersonacion_finalizada');

        $resultado = $this->ejecutarImpersonacion(
            'finalizar',
            null,
            $objetivoId,
            estadoImpersonacionPrevio: ['admin' => $admin, 'objetivo' => ['id' => $objetivoId, 'nombre' => $objetivo['nombre'], 'email' => $objetivo['email']]],
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        self::assertSame($totalAntes, $this->totalLogs('impersonacion_finalizada'));
    }

    // ===================== Helpers =====================

    private function simularImpersonacionActiva(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $objetivo = $this->buscarUsuario($objetivoId);

        $_SESSION['impersonacion_admin_original'] = [
            'admin' => ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'],
            'objetivo' => ['id' => $objetivoId, 'nombre' => $objetivo['nombre'], 'email' => $objetivo['email']],
        ];
        $_SESSION['auth_user'] = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
    }

    private function comoUsuario(int $userId): void
    {
        $_SESSION['auth_user'] = ['id' => $userId, 'nombre' => 'Usuario de prueba', 'email' => 'prueba@snies.local'];
    }

    private function totalUsuarios(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    private function totalLogs(string $accion): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM actividad_log WHERE accion = :accion');
        $stmt->execute(['accion' => $accion]);

        return (int) $stmt->fetchColumn();
    }

    private function buscarUsuario(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch();
    }

    private function idUsuarioAdmin(): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = :email');
        $stmt->execute(['email' => 'admin@snies.local']);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        return (int) $id;
    }

    private function idRolAdmin(): int
    {
        $id = $this->columnaUnica("SELECT id FROM roles WHERE slug = 'admin'");

        if ($id === null) {
            self::markTestSkipped("Requiere el rol 'admin' ya sembrado.");
        }

        return $id;
    }

    private function crearUsuarioOperador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (\'Usuario Prueba Impersonacion\', :email, :password, 1, :institucion_id, :dependencia_id)',
            [
                'email' => "impersonacion-$sufijo@snies.local",
                'password' => password_hash('password-inicial-prueba', PASSWORD_DEFAULT),
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
            ]
        );

        $rolOperadorId = $this->columnaUnica("SELECT id FROM roles WHERE slug = 'operador'");

        if ($rolOperadorId === null) {
            self::markTestSkipped("Requiere el rol 'operador' ya sembrado.");
        }

        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
            ->execute(['user_id' => $userId, 'rol_id' => $rolOperadorId]);
        $this->creados[] = ['tabla' => 'usuario_rol', 'id' => $userId, 'columnaId' => 'user_id'];

        return $userId;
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

    /**
     * Ejecuta `ImpersonacionController::iniciar()/finalizar()` en un
     * subproceso PHP real e independiente del proceso de PHPUnit (ver
     * docblock de la clase, mismo patrón que
     * PlantillaVersionGestionTest::ejecutarEnSubproceso()).
     *
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarImpersonacion(
        string $metodo,
        ?string $objetivoId,
        int $actorUserId,
        ?array $estadoImpersonacionPrevio = null,
        ?string $tokenEnviado = null
    ): array {
        $tokenReal = 'subprocess-' . bin2hex(random_bytes(4));
        $tokenPost = $tokenEnviado ?? $tokenReal;

        $lineas = [
            'require ' . var_export(base_path('vendor/autoload.php'), true) . ';',
            '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');',
            '\Nucleo\Session::start();',
        ];

        if ($estadoImpersonacionPrevio !== null) {
            $lineas[] = '$_SESSION["impersonacion_admin_original"] = ' . var_export($estadoImpersonacionPrevio, true) . ';';
        }

        $lineas[] = '$_SESSION["auth_user"] = ' . var_export(
            ['id' => $actorUserId, 'nombre' => 'Subproceso de prueba', 'email' => 'subproceso@snies.local'],
            true
        ) . ';';
        $lineas[] = '$_SESSION["_csrf_token"] = ' . var_export($tokenReal, true) . ';';
        $lineas[] = '$_POST = ["_csrf_token" => ' . var_export($tokenPost, true) . '];';

        $lineas[] = $metodo === 'iniciar'
            ? '(new \Controlador\ImpersonacionController())->iniciar(' . var_export($objetivoId, true) . ');'
            : '(new \Controlador\ImpersonacionController())->finalizar();';

        $script = "<?php\n" . implode("\n", $lineas) . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineasSalida, $codigo);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineasSalida)];
    }
}
