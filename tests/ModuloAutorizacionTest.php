<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (Sprint 4P — independencia
 * real entre módulos). Requiere pdo_mysql y el servidor MariaDB
 * corriendo:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ModuloAutorizacionTest
 *
 * Crea 2 módulos, 2 usuarios y las filas mínimas necesarias (plantilla,
 * versión, carga) de prueba, todo autolimpiado en tearDown() en orden
 * inverso de creación. NUNCA toca el módulo real "Estudiantil" ni
 * usuarios reales (admin id=1 se usa solo en lectura, para confirmar que
 * su autorización por rol sigue intacta — no se le crea ni se le borra
 * ninguna fila).
 *
 * IMPORTANTE: no se invoca `CargaController::download()` directamente
 * para el caso "permitido" — ese método termina en `exit` tras
 * `readfile()`, lo que mataría el proceso de PHPUnit. La vía segura de
 * probar la autorización extendida (Sprint 4P) es
 * `PrevalidacionController::verResultado()`, que nunca llama a `exit`.
 */
class ModuloAutorizacionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    private int $moduloA = 0;

    private int $moduloB = 0;

    private int $usuarioA = 0;

    private int $usuarioB = 0;

    private int $usuarioSinModulo = 0;

    private int $cargaA = 0;

    private int $prevalidacionA = 0;

    private int $versionA = 0;

    private int $versionB = 0;

    private int $periodoId = 0;

    private int $institucionId = 0;

    private int $dependenciaId = 0;

    /** @var array{inicio: ?string, cierre: ?string}|null */
    private ?array $horarioOriginal = null;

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

        // El horario real configurado (sistema.horario_inicio/cierre) es
        // compartido por toda la aplicación y puede no incluir la hora
        // actual del servidor de pruebas — sin esto, CargaController::
        // create()/store() bloquearían a cualquier usuario no-admin por
        // "fuera de horario" ANTES de llegar a la comprobación de
        // autorización por módulo que estas pruebas necesitan ejercitar.
        // Se guarda el valor real y se restaura exacto en tearDown().
        $this->horarioOriginal = (new \Servicio\HorarioService())->obtener();
        (new \Servicio\HorarioService())->guardar('00:00', '23:59');

        $this->construirFixture();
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

        if ($this->horarioOriginal !== null && $this->horarioOriginal['inicio'] !== null && $this->horarioOriginal['cierre'] !== null) {
            (new \Servicio\HorarioService())->guardar($this->horarioOriginal['inicio'], $this->horarioOriginal['cierre']);
        }
    }

    public function test_usuario_sin_modulo_asignado_no_esta_autorizado(): void
    {
        $authz = new AuthorizationService();

        self::assertFalse($authz->estaAutorizadoParaModulo($this->usuarioSinModulo, $this->moduloA));
    }

    public function test_usuario_asignado_esta_autorizado(): void
    {
        $authz = new AuthorizationService();

        self::assertTrue($authz->estaAutorizadoParaModulo($this->usuarioA, $this->moduloA));
    }

    public function test_usuario_asignado_a_un_modulo_no_esta_autorizado_para_otro(): void
    {
        $authz = new AuthorizationService();

        self::assertFalse($authz->estaAutorizadoParaModulo($this->usuarioA, $this->moduloB));
    }

    /** Admin real (id=1), sin ninguna fila en usuario_modulo, autorizado igual — solo lectura, no se modifica. */
    public function test_admin_autorizado_para_cualquier_modulo_sin_asignacion_explicita(): void
    {
        $adminId = $this->idUsuarioAdmin();
        $authz = new AuthorizationService();

        self::assertTrue($authz->estaAutorizadoParaModulo($adminId, $this->moduloA));
        self::assertTrue($authz->estaAutorizadoParaModulo($adminId, $this->moduloB));
    }

    /**
     * Sprint "...acceso universal a participantes": modulosAutorizados()
     * ahora también incluye el módulo "Participante" (universal para
     * cualquier usuario autenticado, ver AuthorizationService::MODULOS_UNIVERSALES)
     * además de los asignados explícitamente — no es una regresión, es el
     * comportamiento correcto nuevo.
     */
    public function test_modulosAutorizados_devuelve_los_modulos_asignados_mas_los_universales(): void
    {
        $authz = new AuthorizationService();

        $idModuloParticipante = $this->columnaUnica("SELECT id FROM modulos WHERE slug = 'participante'");
        $esperados = $idModuloParticipante !== null ? [$this->moduloA, $idModuloParticipante] : [$this->moduloA];

        self::assertEqualsCanonicalizing($esperados, $authz->modulosAutorizados($this->usuarioA));
    }

    /** MiModuloController deniega, en el servidor, el acceso a un módulo no autorizado. */
    public function test_mi_modulo_controller_deniega_modulo_no_autorizado(): void
    {
        $this->comoUsuario($this->usuarioA);

        http_response_code(200);
        ob_start();
        (new \Controlador\MiModuloController())->mostrar((string) $this->moduloB);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('No tiene autorización', $salida);
    }

    public function test_mi_modulo_controller_permite_modulo_autorizado(): void
    {
        $this->comoUsuario($this->usuarioA);

        http_response_code(200);
        ob_start();
        (new \Controlador\MiModuloController())->mostrar((string) $this->moduloA);
        $salida = ob_get_clean();

        self::assertSame(200, http_response_code());
        self::assertStringNotContainsString('No tiene autorización', $salida);
    }

    /**
     * Dos usuarios del MISMO módulo pueden consultar el resultado de una
     * carga aunque no sean el dueño — historial/resultados compartidos
     * (Sprint 4P, sección 5).
     */
    public function test_dos_usuarios_del_mismo_modulo_pueden_ver_el_resultado_compartido(): void
    {
        // Autoriza también a usuarioB para el módulo A, temporalmente.
        $this->pdo->prepare('INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)')
            ->execute(['user_id' => $this->usuarioB, 'modulo_id' => $this->moduloA]);
        $this->creados[] = ['tabla' => 'usuario_modulo', 'id' => $this->usuarioB, 'columnaId' => 'user_id'];

        $this->comoUsuario($this->usuarioB);

        http_response_code(200);
        ob_start();
        (new \Controlador\PrevalidacionController())->verResultado((string) $this->cargaA);
        $salida = ob_get_clean();

        self::assertSame(200, http_response_code());
        self::assertStringNotContainsString('No tiene permiso', $salida);
    }

    /**
     * Un usuario autorizado para OTRO módulo (B) no puede consultar el
     * resultado de una carga del módulo A, aunque adivine o manipule el
     * ID de la carga en la URL.
     */
    public function test_usuario_de_otro_modulo_no_puede_ver_resultado_ajeno(): void
    {
        $this->comoUsuario($this->usuarioB);

        http_response_code(200);
        ob_start();
        (new \Controlador\PrevalidacionController())->verResultado((string) $this->cargaA);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('No tiene permiso', $salida);
    }

    /** Regresión: el dueño siempre puede ver su propia carga, con o sin autorización de módulo. */
    public function test_dueno_de_la_carga_siempre_puede_ver_su_resultado(): void
    {
        $this->comoUsuario($this->usuarioA);

        http_response_code(200);
        ob_start();
        (new \Controlador\PrevalidacionController())->verResultado((string) $this->cargaA);
        $salida = ob_get_clean();

        self::assertSame(200, http_response_code());
        self::assertStringNotContainsString('No tiene permiso', $salida);
    }

    // ===================== Sprint 4P.2 =====================

    /** Caso 1/2: usuario asignado solo al módulo A no puede crear una carga para una versión del módulo B, ni manipulando el identificador. */
    public function test_usuario_de_modulo_a_no_puede_crear_carga_para_version_de_modulo_b(): void
    {
        $this->comoUsuario($this->usuarioA);
        $totalAntes = $this->totalCargas();

        $_POST = [
            '_csrf_token' => csrf_token(),
            'plantilla_version_id' => (string) $this->versionB,
            'periodo_id' => (string) $this->periodoId,
            'dependencia_id' => (string) $this->dependenciaId,
        ];
        $_FILES = [];

        ob_start();
        (new \Controlador\CargaController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('Seleccione una plantilla y versión válidas', $salida);
        self::assertSame($totalAntes, $this->totalCargas(), 'No debió crearse ninguna carga.');
    }

    /** Caso 3: revocar la asignación impide operaciones posteriores, incluso sobre una versión que antes sí estaba autorizada. */
    public function test_revocar_asignacion_impide_crear_carga_posteriormente(): void
    {
        $this->pdo->prepare('DELETE FROM usuario_modulo WHERE user_id = :user_id AND modulo_id = :modulo_id')
            ->execute(['user_id' => $this->usuarioA, 'modulo_id' => $this->moduloA]);

        self::assertFalse((new AuthorizationService())->estaAutorizadoParaModulo($this->usuarioA, $this->moduloA));

        $this->comoUsuario($this->usuarioA);
        $totalAntes = $this->totalCargas();

        $_POST = [
            '_csrf_token' => csrf_token(),
            'plantilla_version_id' => (string) $this->versionA,
            'periodo_id' => (string) $this->periodoId,
            'dependencia_id' => (string) $this->dependenciaId,
        ];
        $_FILES = [];

        ob_start();
        (new \Controlador\CargaController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('Seleccione una plantilla y versión válidas', $salida);
        self::assertSame($totalAntes, $this->totalCargas());
    }

    /**
     * Caso 4: un usuario autorizado sigue pudiendo iniciar una carga
     * válida de su propio módulo — la comprobación de autorización pasa
     * limpiamente y el único error que aparece es el del archivo (no hay
     * forma de simular un `$_FILES` real desde PHPUnit/CLI, ver
     * `is_uploaded_file()` en FileStorageService — por eso el límite real
     * de esta prueba es "llega sin bloquearse hasta el paso del archivo",
     * no un éxito simulado).
     */
    public function test_usuario_autorizado_puede_iniciar_carga_valida_de_su_modulo(): void
    {
        $this->comoUsuario($this->usuarioA);
        $totalAntes = $this->totalCargas();

        $_POST = [
            '_csrf_token' => csrf_token(),
            'plantilla_version_id' => (string) $this->versionA,
            'periodo_id' => (string) $this->periodoId,
            'dependencia_id' => (string) $this->dependenciaId,
        ];
        $_FILES = [];

        ob_start();
        (new \Controlador\CargaController())->store();
        $salida = ob_get_clean();

        self::assertStringNotContainsString('Seleccione una plantilla y versión válidas', $salida);
        self::assertStringContainsString('Debe seleccionar un archivo', $salida);
        // Sección 7: sin archivo real no debe quedar ninguna carga ni
        // ningún archivo huérfano — FileStorageService::store() rechaza
        // el $_FILES vacío ANTES de escribir nada en disco (el chequeo de
        // UPLOAD_ERR_NO_FILE precede a move_uploaded_file()).
        self::assertSame($totalAntes, $this->totalCargas());
    }

    /** Caso 5: un usuario del módulo A no puede descargar la plantilla oficial del módulo B. */
    public function test_usuario_de_modulo_a_no_puede_descargar_plantilla_de_modulo_b(): void
    {
        $this->comoUsuario($this->usuarioA);

        http_response_code(200);
        ob_start();
        (new \Controlador\PlantillaVersionController())->download((string) $this->versionB);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('No tiene autorización', $salida);
    }

    /** Caso 6: un usuario autorizado puede descargar una plantilla de su propio módulo (pasa la autorización; el archivo físico de prueba no existe, así que el siguiente paso real es 404, no 403). */
    public function test_usuario_de_modulo_a_puede_pasar_autorizacion_para_descargar_su_plantilla(): void
    {
        $this->comoUsuario($this->usuarioA);

        http_response_code(200);
        ob_start();
        (new \Controlador\PlantillaVersionController())->download((string) $this->versionA);
        $salida = ob_get_clean();

        self::assertNotSame(403, http_response_code());
        self::assertStringNotContainsString('No tiene autorización', $salida);
    }

    /** Caso 7: el administrador conserva el acceso para descargar CUALQUIER plantilla, de cualquier módulo. */
    public function test_admin_puede_pasar_autorizacion_para_descargar_plantilla_de_cualquier_modulo(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());

        http_response_code(200);
        ob_start();
        (new \Controlador\PlantillaVersionController())->download((string) $this->versionB);
        $salida = ob_get_clean();

        self::assertNotSame(403, http_response_code());
        self::assertStringNotContainsString('No tiene autorización', $salida);
    }

    /** Caso 8: dueño y usuarios autorizados del módulo conservan el acceso a resultados (ya cubierto arriba; se reafirma explícitamente aquí). */
    public function test_caso_8_dueno_y_usuarios_del_modulo_conservan_acceso_a_resultados(): void
    {
        $this->pdo->prepare('INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)')
            ->execute(['user_id' => $this->usuarioB, 'modulo_id' => $this->moduloA]);
        $this->creados[] = ['tabla' => 'usuario_modulo', 'id' => $this->usuarioB, 'columnaId' => 'user_id'];

        foreach ([$this->usuarioA, $this->usuarioB] as $userId) {
            $this->comoUsuario($userId);
            http_response_code(200);
            ob_start();
            (new \Controlador\PrevalidacionController())->verResultado((string) $this->cargaA);
            $salida = ob_get_clean();

            self::assertSame(200, http_response_code());
            self::assertStringNotContainsString('No tiene permiso', $salida);
        }
    }

    /** Caso 9: las rutas anteriores (/cargas/crear) siguen funcionando con acceso legítimo — para el dueño de módulo y para el admin. */
    public function test_rutas_anteriores_siguen_funcionando_con_acceso_legitimo(): void
    {
        $this->comoUsuario($this->usuarioA);
        ob_start();
        (new \Controlador\CargaController())->create();
        $salidaUsuario = ob_get_clean();
        self::assertStringContainsString('Nueva carga', $salidaUsuario);

        $this->comoUsuario($this->idUsuarioAdmin());
        ob_start();
        (new \Controlador\CargaController())->create();
        $salidaAdmin = ob_get_clean();
        self::assertStringContainsString('Nueva carga', $salidaAdmin);
    }

    /** Caso 10: el dashboard dirige al espacio de módulos, no a los accesos independientes anteriores. */
    public function test_dashboard_dirige_a_mis_modulos(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());

        ob_start();
        (new \Controlador\DashboardController())->index();
        $salida = ob_get_clean();

        self::assertStringContainsString('mis-modulos', $salida);
        self::assertStringNotContainsString('Ver mis cargas', $salida);
        self::assertStringNotContainsString('Ver plantillas', $salida);
    }

    private function totalCargas(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM cargas')->fetchColumn();
    }

    private function comoUsuario(int $userId): void
    {
        $_SESSION['auth_user'] = ['id' => $userId, 'nombre' => 'Usuario de prueba', 'email' => 'prueba@snies.local'];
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

    private function construirFixture(): void
    {
        $sufijo = bin2hex(random_bytes(3));

        $this->moduloA = $this->crear('modulos',
            "INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)",
            ['nombre' => "Modulo Prueba A $sufijo", 'slug' => "modulo-prueba-a-$sufijo"]
        );
        $this->moduloB = $this->crear('modulos',
            "INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)",
            ['nombre' => "Modulo Prueba B $sufijo", 'slug' => "modulo-prueba-b-$sufijo"]
        );

        $this->institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $this->dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $this->periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($this->institucionId === 0 || $this->dependenciaId === 0 || $this->periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        // institucion_id/dependencia_id asignados desde la creación: sin
        // esto, MiModuloController::cargarForm()/cargar() muestran la
        // pantalla "sin institución" en vez de llegar a la comprobación
        // de autorización que estas pruebas necesitan ejercitar.
        $this->usuarioA = $this->crearUsuario("usuarioa-$sufijo@snies.local");
        $this->usuarioB = $this->crearUsuario("usuariob-$sufijo@snies.local");
        $this->usuarioSinModulo = $this->crearUsuario("sinmodulo-$sufijo@snies.local");

        $this->pdo->prepare('INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)')
            ->execute(['user_id' => $this->usuarioA, 'modulo_id' => $this->moduloA]);
        $this->creados[] = ['tabla' => 'usuario_modulo', 'id' => $this->usuarioA, 'columnaId' => 'user_id'];

        $this->pdo->prepare('INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)')
            ->execute(['user_id' => $this->usuarioB, 'modulo_id' => $this->moduloB]);
        $this->creados[] = ['tabla' => 'usuario_modulo', 'id' => $this->usuarioB, 'columnaId' => 'user_id'];

        $plantillaId = $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            ['modulo_id' => $this->moduloA, 'nombre' => "Plantilla Prueba $sufijo", 'slug' => "plantilla-prueba-$sufijo"]
        );

        $this->versionA = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '1.0', 'prueba.xlsx', 'storage/templates/no-existe-prueba-4p.xlsx', 1)",
            ['plantilla_id' => $plantillaId]
        );

        $plantillaBId = $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            ['modulo_id' => $this->moduloB, 'nombre' => "Plantilla Prueba B $sufijo", 'slug' => "plantilla-prueba-b-$sufijo"]
        );

        $this->versionB = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '1.0', 'prueba-b.xlsx', 'storage/templates/no-existe-prueba-4p-b.xlsx', 1)",
            ['plantilla_id' => $plantillaBId]
        );

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $this->cargaA = $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->versionA,
                'periodo_id' => $this->periodoId,
                'user_id' => $this->usuarioA,
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'carga_prueba_4p.xlsx',
                'archivo_path' => 'storage/uploads/no-existe-prueba-4p.xlsx',
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => 1,
                'hash' => str_repeat('0', 64),
            ]
        );

        $this->prevalidacionA = $this->crear('prevalidaciones',
            "INSERT INTO prevalidaciones (carga_id, user_id, estado, fecha_inicio)
             VALUES (:carga_id, :user_id, 'COMPLETADA', NOW())",
            ['carga_id' => $this->cargaA, 'user_id' => $this->usuarioA]
        );
    }

    /**
     * Crea el usuario de prueba y le asigna el rol real 'operador' (no se
     * modifica el rol en sí, solo se agrega una fila temporal de
     * membresía en usuario_rol) — sin esto, `require_permission()`
     * termina el proceso con `exit` al no encontrar ningún permiso,
     * matando PHPUnit en vez de fallar la aserción.
     */
    private function crearUsuario(string $email): int
    {
        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (\'Usuario Prueba 4P\', :email, :password, 1, :institucion_id, :dependencia_id)',
            [
                'email' => $email,
                'password' => password_hash('prueba-4p', PASSWORD_DEFAULT),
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
}
