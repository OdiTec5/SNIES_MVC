<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\SolicitudRegistroService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para el registro público con
 * aprobación (Sprint "Consolidación de gestión de usuarios"):
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=SolicitudRegistroTest
 *
 * Mismo criterio que ImpersonacionTest.php: lo que no termina en exit()
 * (el servicio, y los rechazos de los controladores que `return` antes
 * de redirect()) se prueba directo, en el mismo proceso; lo que sí
 * termina en exit() (redirect() de éxito) se prueba en un subproceso PHP
 * real, verificando el efecto en la base de datos.
 */
class SolicitudRegistroTest extends TestCase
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
        $_POST = [];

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

    // ===================== Servicio\SolicitudRegistroService (directo) =====================

    public function test_validar_rechaza_campos_invalidos(): void
    {
        [$valores, $errores] = (new SolicitudRegistroService())->validar([
            'nombre' => '',
            'email' => 'no-es-un-correo',
            'password' => 'corta',
            'password_confirmacion' => 'otra',
        ]);

        self::assertArrayHasKey('nombre', $errores);
        self::assertArrayHasKey('email', $errores);
        self::assertArrayHasKey('institucion_id', $errores);
        self::assertArrayHasKey('password', $errores);
    }

    public function test_validar_acepta_solicitud_completa_valida(): void
    {
        [, $errores] = (new SolicitudRegistroService())->validar([
            'nombre' => 'Persona Solicitante',
            'email' => $this->correoUnico(),
            'institucion_id' => (string) $this->institucionId,
            'password' => 'password-valido-123',
            'password_confirmacion' => 'password-valido-123',
        ]);

        self::assertSame([], $errores);
    }

    /** Caso 7 (duplicados): ya existe una cuenta real con ese correo. */
    public function test_existe_cuenta_o_solicitud_pendiente_detecta_cuenta_real(): void
    {
        self::assertTrue((new SolicitudRegistroService())->existeCuentaOSolicitudPendiente('admin@snies.local'));
    }

    /** Caso 7: ya existe una solicitud pendiente sin resolver para ese correo. */
    public function test_existe_cuenta_o_solicitud_pendiente_detecta_solicitud_pendiente(): void
    {
        $email = $this->correoUnico();
        $this->crearSolicitud($email);

        self::assertTrue((new SolicitudRegistroService())->existeCuentaOSolicitudPendiente($email));
    }

    /** Una solicitud previa RECHAZADA sí permite volver a solicitar con el mismo correo. */
    public function test_existe_cuenta_o_solicitud_pendiente_permite_tras_rechazo_previo(): void
    {
        $email = $this->correoUnico();
        $solicitudId = $this->crearSolicitud($email);
        $this->pdo->prepare("UPDATE solicitudes_registro SET estado = 'rechazada' WHERE id = :id")
            ->execute(['id' => $solicitudId]);

        self::assertFalse((new SolicitudRegistroService())->existeCuentaOSolicitudPendiente($email));
    }

    public function test_crear_inserta_solicitud_pendiente_con_password_hasheada(): void
    {
        $email = $this->correoUnico();
        $servicio = new SolicitudRegistroService();

        [$valores, $errores] = $servicio->validar([
            'nombre' => 'Persona Solicitante',
            'email' => $email,
            'institucion_id' => (string) $this->institucionId,
            'password' => 'password-valido-123',
            'password_confirmacion' => 'password-valido-123',
        ]);

        self::assertSame([], $errores);
        $servicio->crear($valores);

        $fila = $this->pdo->query("SELECT * FROM solicitudes_registro WHERE email = " . $this->pdo->quote($email))->fetch();
        $this->creados[] = ['tabla' => 'solicitudes_registro', 'id' => (int) $fila['id']];

        self::assertSame('pendiente', $fila['estado']);
        self::assertNotSame('password-valido-123', $fila['password']);
        self::assertTrue(password_verify('password-valido-123', $fila['password']));
    }

    /**
     * Caso 6 (Sprint 2): la cuenta aprobada queda activa con EXACTAMENTE
     * el rol predeterminado `operador` y SIN ningún módulo asignado — la
     * asignación de módulos sigue siendo un paso aparte y explícito.
     */
    public function test_aprobar_crea_usuario_activo_con_rol_operador_sin_modulos_y_enlaza_solicitud(): void
    {
        if ($this->columnaUnica("SELECT id FROM roles WHERE slug = 'operador'") === null) {
            self::markTestSkipped('Requiere el rol "operador" ya sembrado.');
        }

        $email = $this->correoUnico();
        $solicitudId = $this->crearSolicitud($email);
        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];

        $usuarioId = (new SolicitudRegistroService())->aprobar($solicitudId, $admin);
        self::assertNotNull($usuarioId);
        $this->creados[] = ['tabla' => 'users', 'id' => $usuarioId];

        $usuario = $this->buscarUsuario($usuarioId);
        self::assertSame(1, (int) $usuario['activo']);
        self::assertSame(
            ['operador'],
            array_column((new AuthorizationService())->rolesFor($usuarioId), 'slug'),
            'La cuenta aprobada debe tener exactamente el rol operador.'
        );
        self::assertFalse((new AuthorizationService())->hasRole($usuarioId, 'admin'));

        // La dependencia y la institución elegidas en la solicitud se conservan tal cual.
        self::assertSame($this->institucionId, (int) $usuario['institucion_id']);
        self::assertSame($this->dependenciaId, (int) $usuario['dependencia_id']);

        // modulosAutorizados() ya no sirve para comprobar "sin ninguna
        // asignación explícita": desde el sprint "...acceso universal a
        // participantes" también incluye los módulos universales (ver
        // AuthorizationService::MODULOS_UNIVERSALES), que no dependen de
        // ninguna fila propia. Lo que este caso realmente exige — cero
        // filas en usuario_modulo para la cuenta recién aprobada — se
        // comprueba contra la tabla directamente.
        $totalModulosAsignados = $this->columnaUnica(
            'SELECT COUNT(*) FROM usuario_modulo WHERE user_id = ' . $usuarioId
        );
        self::assertSame(0, $totalModulosAsignados);

        $solicitud = $this->pdo->prepare('SELECT estado, usuario_creado_id, revisado_por FROM solicitudes_registro WHERE id = :id');
        $solicitud->execute(['id' => $solicitudId]);
        $fila = $solicitud->fetch();

        self::assertSame('aprobada', $fila['estado']);
        self::assertSame($usuarioId, (int) $fila['usuario_creado_id']);
        self::assertSame($admin['id'], (int) $fila['revisado_por']);
    }

    /**
     * Sprint 2: sin el rol `operador` la aprobación falla con
     * DomainException y se revierte por completo — no se crea la cuenta
     * y la solicitud sigue pendiente.
     */
    public function test_aprobar_sin_rol_operador_lanza_excepcion_y_revierte(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
        $totalAntes = $this->totalUsuarios();

        $this->sinRolOperador(function () use ($solicitudId, $admin): void {
            try {
                (new SolicitudRegistroService())->aprobar($solicitudId, $admin);
                self::fail('Se esperaba DomainException por falta del rol operador.');
            } catch (\DomainException $e) {
                self::assertStringContainsString('operador', $e->getMessage());
            }
        });

        self::assertSame($totalAntes, $this->totalUsuarios(), 'No debió crearse ninguna cuenta.');
        self::assertSame('pendiente', $this->estadoSolicitud($solicitudId));
    }

    /**
     * Sprint 2: el controlador traduce la falta del rol `operador` en un
     * 409 con mensaje claro (no el error interno genérico) y la solicitud
     * sigue pendiente.
     */
    public function test_controlador_aprobar_sin_rol_operador_responde_409_con_mensaje_claro(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $totalAntes = $this->totalUsuarios();
        $this->comoUsuario($this->idUsuarioAdmin());
        $_POST = ['_csrf_token' => csrf_token()];

        $salida = '';
        $this->sinRolOperador(function () use ($solicitudId, &$salida): void {
            http_response_code(200);
            ob_start();
            (new \Controlador\SolicitudRegistroController())->aprobar((string) $solicitudId);
            $salida = (string) ob_get_clean();
        });

        self::assertSame(409, http_response_code());
        self::assertStringContainsString('no existe el rol', $salida);
        self::assertSame($totalAntes, $this->totalUsuarios());
        self::assertSame('pendiente', $this->estadoSolicitud($solicitudId));
    }

    /** No se puede aprobar dos veces la misma solicitud (ni crear una segunda cuenta). */
    public function test_aprobar_solicitud_ya_resuelta_devuelve_null_y_no_duplica_usuario(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];

        $servicio = new SolicitudRegistroService();
        $primerUsuarioId = $servicio->aprobar($solicitudId, $admin);
        self::assertNotNull($primerUsuarioId);
        $this->creados[] = ['tabla' => 'users', 'id' => $primerUsuarioId];

        $segundoIntento = $servicio->aprobar($solicitudId, $admin);
        self::assertNull($segundoIntento);
    }

    public function test_rechazar_marca_estado_y_motivo_y_no_crea_usuario(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $admin = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
        $totalUsuariosAntes = $this->totalUsuarios();

        $ok = (new SolicitudRegistroService())->rechazar($solicitudId, $admin, 'No pertenece a la institución.');
        self::assertTrue($ok);
        self::assertSame($totalUsuariosAntes, $this->totalUsuarios());

        $fila = $this->pdo->prepare('SELECT estado, motivo_rechazo FROM solicitudes_registro WHERE id = :id');
        $fila->execute(['id' => $solicitudId]);
        $resultado = $fila->fetch();

        self::assertSame('rechazada', $resultado['estado']);
        self::assertSame('No pertenece a la institución.', $resultado['motivo_rechazo']);
    }

    // ===================== Controlador\SolicitudRegistroController (directo, sin exit) =====================

    /** Caso 1/2: sin sesión alguna se puede enviar la solicitud pública. */
    public function test_store_publico_no_requiere_sesion_y_crea_solicitud_pendiente(): void
    {
        unset($_SESSION['auth_user']);

        $email = $this->correoUnico();
        $_SESSION['_csrf_token'] = 'token-prueba';
        $_POST = [
            '_csrf_token' => 'token-prueba',
            'nombre' => 'Solicitante Público',
            'email' => $email,
            'institucion_id' => (string) $this->institucionId,
            'password' => 'password-valido-123',
            'password_confirmacion' => 'password-valido-123',
        ];

        ob_start();
        (new \Controlador\SolicitudRegistroController())->store();
        $salida = ob_get_clean();

        $fila = $this->pdo->prepare('SELECT id, estado FROM solicitudes_registro WHERE email = :email');
        $fila->execute(['email' => $email]);
        $resultado = $fila->fetch();

        self::assertNotFalse($resultado, 'Debió crearse una solicitud pendiente.');
        $this->creados[] = ['tabla' => 'solicitudes_registro', 'id' => (int) $resultado['id']];
        self::assertSame('pendiente', $resultado['estado']);
        self::assertStringContainsString('fue registrada', $salida);
    }

    /** Caso 3: una solicitud pendiente NO permite iniciar sesión (no existe fila en users todavía). */
    public function test_solicitud_pendiente_no_permite_iniciar_sesion(): void
    {
        $email = $this->correoUnico();
        $password = 'password-valido-123';
        $servicio = new SolicitudRegistroService();
        [$valores] = $servicio->validar([
            'nombre' => 'Solicitante',
            'email' => $email,
            'institucion_id' => (string) $this->institucionId,
            'password' => $password,
            'password_confirmacion' => $password,
        ]);
        $servicio->crear($valores);
        $id = (int) $this->pdo->query('SELECT id FROM solicitudes_registro WHERE email = ' . $this->pdo->quote($email))->fetchColumn();
        $this->creados[] = ['tabla' => 'solicitudes_registro', 'id' => $id];

        unset($_SESSION['auth_user']);
        $autenticado = (new AuthService())->login($email, $password);

        self::assertFalse($autenticado, 'No debe poder iniciar sesión mientras la solicitud esté pendiente.');
    }

    /** Caso 4/6: una solicitud duplicada para un correo ya registrado no revela esa información (mismo mensaje). */
    public function test_store_con_correo_ya_registrado_no_crea_segunda_solicitud_y_responde_igual(): void
    {
        unset($_SESSION['auth_user']);

        $totalAntes = (int) $this->pdo->query('SELECT COUNT(*) FROM solicitudes_registro')->fetchColumn();

        $_SESSION['_csrf_token'] = 'token-prueba';
        $_POST = [
            '_csrf_token' => 'token-prueba',
            'nombre' => 'Intento Duplicado',
            'email' => 'admin@snies.local',
            'institucion_id' => (string) $this->institucionId,
            'password' => 'password-valido-123',
            'password_confirmacion' => 'password-valido-123',
        ];

        ob_start();
        (new \Controlador\SolicitudRegistroController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('fue registrada', $salida, 'El mensaje debe ser el mismo de éxito, sin revelar que la cuenta ya existe.');
        self::assertSame($totalAntes, (int) $this->pdo->query('SELECT COUNT(*) FROM solicitudes_registro')->fetchColumn());
    }

    public function test_aprobar_bloqueado_durante_impersonacion(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $this->simularImpersonacionActiva();

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\SolicitudRegistroController())->aprobar((string) $solicitudId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);

        $estado = $this->pdo->prepare('SELECT estado FROM solicitudes_registro WHERE id = :id');
        $estado->execute(['id' => $solicitudId]);
        self::assertSame('pendiente', $estado->fetchColumn());
    }

    public function test_rechazar_bloqueado_durante_impersonacion(): void
    {
        $solicitudId = $this->crearSolicitud($this->correoUnico());
        $this->simularImpersonacionActiva();

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\SolicitudRegistroController())->rechazar((string) $solicitudId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
    }

    // ===================== Controlador\UsuarioController::eliminar() (directo, sin exit) =====================

    public function test_eliminar_no_permite_autoeliminacion(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());
        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->eliminar((string) $this->idUsuarioAdmin());
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('propia cuenta', $salida);
        self::assertNotNull($this->buscarUsuario($this->idUsuarioAdmin()), 'El admin no debió eliminarse.');
    }

    /** Caso 11: la cuenta administrativa protegida no puede eliminarse (igual privilegio). */
    public function test_eliminar_no_permite_eliminar_administrador(): void
    {
        $otroAdminId = $this->crearUsuarioAdministrador();
        $this->comoUsuario($this->idUsuarioAdmin());
        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->eliminar((string) $otroAdminId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('rol administrador', $salida);
        self::assertNotNull($this->buscarUsuario($otroAdminId));
    }

    /**
     * Petición explícita del usuario ("si doy eliminar debe dejarme"):
     * tener SOLO mensajes asociados (sin cargas) ya NO bloquea la
     * eliminación — a diferencia de `cargas` (ON DELETE RESTRICT real en
     * el esquema), `mensajes` ya define qué hacer con sus filas
     * (fk_mensajes_destinatario: CASCADE; fk_mensajes_remitente: SET
     * NULL), así que el DELETE es seguro. El mensaje donde era
     * DESTINATARIO debe desaparecer en cascada; uno donde era REMITENTE
     * debe sobrevivir con remitente_id NULL.
     */
    public function test_eliminar_permite_cuando_solo_tiene_mensajes_asociados(): void
    {
        $objetivoId = $this->crearUsuarioOperador();

        $mensajeRecibidoId = $this->crear('mensajes',
            'INSERT INTO mensajes (remitente_id, destinatario_id, asunto, cuerpo) VALUES (:remitente, :destinatario, :asunto, :cuerpo)',
            ['remitente' => $this->idUsuarioAdmin(), 'destinatario' => $objetivoId, 'asunto' => 'Prueba', 'cuerpo' => 'Cuerpo de prueba.']
        );
        $mensajeEnviadoId = $this->crear('mensajes',
            'INSERT INTO mensajes (remitente_id, destinatario_id, asunto, cuerpo) VALUES (:remitente, :destinatario, :asunto, :cuerpo)',
            ['remitente' => $objetivoId, 'destinatario' => $this->idUsuarioAdmin(), 'asunto' => 'Prueba 2', 'cuerpo' => 'Cuerpo de prueba 2.']
        );

        // El camino de éxito de eliminar() termina en redirect()/exit():
        // invocarlo directamente en este mismo proceso mataría PHPUnit a
        // mitad de la suite (ver test_subproceso_elimina_usuario_elegible_realmente,
        // mismo patrón ya establecido para este caso) — se ejecuta en un
        // subproceso real y se verifica el resultado contra la BD después.
        $resultado = $this->ejecutarEnSubproceso(
            '(new \Controlador\UsuarioController())->eliminar(' . var_export((string) $objetivoId, true) . ');',
            $this->idUsuarioAdmin()
        );

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);
        self::assertNull($this->buscarUsuario($objetivoId), 'Debió eliminarse: solo tenía mensajes, ninguna carga.');

        // Ya no existe: que tearDown() no intente borrarlo otra vez por user_id en usuario_rol.
        $this->creados = array_values(array_filter(
            $this->creados,
            static fn (array $fila): bool => !($fila['tabla'] === 'usuario_rol' && $fila['id'] === $objetivoId)
        ));

        $recibido = $this->pdo->prepare('SELECT 1 FROM mensajes WHERE id = :id');
        $recibido->execute(['id' => $mensajeRecibidoId]);
        self::assertFalse($recibido->fetchColumn(), 'El mensaje donde era destinatario debió eliminarse en cascada (ON DELETE CASCADE).');

        $enviado = $this->pdo->prepare('SELECT remitente_id FROM mensajes WHERE id = :id');
        $enviado->execute(['id' => $mensajeEnviadoId]);
        $filaEnviado = $enviado->fetch();
        self::assertNotFalse($filaEnviado, 'El mensaje donde era remitente debió sobrevivir (ON DELETE SET NULL).');
        self::assertNull($filaEnviado['remitente_id']);

        // El usuario y el mensaje recibido ya no existen (eliminados por
        // esta misma prueba / por cascada) — tearDown() los sigue
        // teniendo registrados para limpiar, pero un DELETE sobre una
        // fila que ya no existe no falla, solo afecta 0 filas.
    }

    /**
     * `cargas.user_id` SÍ tiene ON DELETE RESTRICT real en el esquema —
     * perder la trazabilidad de un reporte SNIES ya presentado no es
     * aceptable, así que esta es la única condición que debe seguir
     * bloqueando la eliminación física (debe usarse "Desactivar").
     */
    public function test_eliminar_bloqueado_por_cargas_asociadas(): void
    {
        $objetivoId = $this->crearUsuarioOperador();

        $versionId = $this->columnaUnica('SELECT id FROM plantilla_versiones WHERE activa = 1 LIMIT 1');
        $periodoId = $this->columnaUnica('SELECT id FROM periodos LIMIT 1');
        $estadoId = $this->columnaUnica('SELECT id FROM estados LIMIT 1');

        if ($versionId === null || $periodoId === null || $estadoId === null) {
            self::markTestSkipped('Requiere al menos una versión de plantilla, un periodo y un estado ya sembrados.');
        }

        $cargaId = $this->crear('cargas',
            'INSERT INTO cargas (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id, nombre_archivo_original, archivo_path)
             VALUES (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id, :estado_id, :nombre, :ruta)',
            [
                'plantilla_version_id' => $versionId,
                'periodo_id' => $periodoId,
                'user_id' => $objetivoId,
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'eliminar_bloqueado_prueba.xlsx',
                'ruta' => 'storage/uploads/no-existe-eliminar-bloqueado-prueba.xlsx',
            ]
        );

        $this->comoUsuario($this->idUsuarioAdmin());
        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->eliminar((string) $objetivoId);
        $salida = ob_get_clean();

        self::assertSame(409, http_response_code());
        self::assertStringContainsString('Desactivar', $salida);
        self::assertNotNull($this->buscarUsuario($objetivoId), 'No debió eliminarse: tiene una carga real asociada.');

        $cargaSigueExistiendo = $this->pdo->prepare('SELECT 1 FROM cargas WHERE id = :id');
        $cargaSigueExistiendo->execute(['id' => $cargaId]);
        self::assertNotFalse($cargaSigueExistiendo->fetchColumn(), 'La carga no debió perderse como efecto colateral.');
    }

    public function test_eliminar_bloqueado_durante_impersonacion(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $this->simularImpersonacionActiva();

        $_POST = ['_csrf_token' => csrf_token()];

        http_response_code(200);
        ob_start();
        (new \Controlador\UsuarioController())->eliminar((string) $objetivoId);
        $salida = ob_get_clean();

        self::assertSame(403, http_response_code());
        self::assertStringContainsString('sesión de impersonación', $salida);
        self::assertNotNull($this->buscarUsuario($objetivoId));
    }

    // ===================== Frontera HTTP real (subproceso) =====================

    /** Caso 8/9: eliminación física real de una cuenta elegible, sin historial asociado. */
    public function test_subproceso_elimina_usuario_elegible_realmente(): void
    {
        $objetivoId = $this->crearUsuarioOperador();

        $resultado = $this->ejecutarEnSubproceso(
            '(new \Controlador\UsuarioController())->eliminar(' . var_export((string) $objetivoId, true) . ');',
            $this->idUsuarioAdmin()
        );

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);
        self::assertNull($this->buscarUsuario($objetivoId), 'El usuario debió quedar eliminado.');

        // Ya no existe: que tearDown() no intente borrarlo otra vez por user_id en usuario_rol.
        $this->creados = array_values(array_filter(
            $this->creados,
            static fn (array $fila): bool => !($fila['tabla'] === 'usuario_rol' && $fila['id'] === $objetivoId)
        ));
    }

    /** Caso 14/15: desde la ficha se autorizan módulos sin otorgar permisos globales. */
    public function test_subproceso_sincroniza_modulos_de_usuario(): void
    {
        $objetivoId = $this->crearUsuarioOperador();
        $moduloId = (int) $this->columnaUnica('SELECT id FROM modulos LIMIT 1');

        if ($moduloId === 0) {
            self::markTestSkipped('Requiere al menos un módulo ya sembrado.');
        }

        $permisosAntes = (new AuthorizationService())->permissionSlugsFor($objetivoId);

        $resultado = $this->ejecutarEnSubproceso(
            '$_POST["modulos"] = [' . var_export((string) $moduloId, true) . '];'
            . '(new \Controlador\UsuarioController())->sincronizarModulos(' . var_export((string) $objetivoId, true) . ');',
            $this->idUsuarioAdmin()
        );

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $autorizados = (new AuthorizationService())->modulosAutorizados($objetivoId);
        self::assertSame([$moduloId], $autorizados);
        self::assertEqualsCanonicalizing(
            $permisosAntes,
            (new AuthorizationService())->permissionSlugsFor($objetivoId),
            'Autorizar un módulo no debe cambiar los permisos globales del usuario.'
        );

        $this->creados[] = ['tabla' => 'usuario_modulo', 'id' => $objetivoId, 'columnaId' => 'user_id'];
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

    /**
     * Ejecuta $accion con el rol `operador` temporalmente "inexistente"
     * (su slug renombrado) y SIEMPRE lo restaura en `finally`. Solo debe
     * ejecutarse contra una base de pruebas aislada, nunca contra datos
     * reales. Si el rol no existe de antemano, el caso se omite.
     */
    private function sinRolOperador(callable $accion): void
    {
        $rolId = $this->columnaUnica("SELECT id FROM roles WHERE slug = 'operador'");

        if ($rolId === null) {
            self::markTestSkipped('Requiere el rol "operador" ya sembrado.');
        }

        $slugTemporal = 'operador-prueba-' . bin2hex(random_bytes(3));
        $this->pdo->prepare('UPDATE roles SET slug = :slug WHERE id = :id')
            ->execute(['slug' => $slugTemporal, 'id' => $rolId]);

        try {
            $accion();
        } finally {
            $this->pdo->prepare("UPDATE roles SET slug = 'operador' WHERE id = :id")->execute(['id' => $rolId]);
        }
    }

    private function estadoSolicitud(int $solicitudId): string
    {
        $stmt = $this->pdo->prepare('SELECT estado FROM solicitudes_registro WHERE id = :id');
        $stmt->execute(['id' => $solicitudId]);

        return (string) $stmt->fetchColumn();
    }

    private function correoUnico(): string
    {
        return 'solicitud-' . bin2hex(random_bytes(4)) . '@snies.local';
    }

    private function crearSolicitud(string $email): int
    {
        return $this->crear(
            'solicitudes_registro',
            'INSERT INTO solicitudes_registro (institucion_id, dependencia_id, nombre, email, password, estado)
             VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, :estado)',
            [
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
                'nombre' => 'Solicitante de Prueba',
                'email' => $email,
                'password' => password_hash('password-valido-123', PASSWORD_DEFAULT),
                'estado' => 'pendiente',
            ]
        );
    }

    private function totalUsuarios(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    private function buscarUsuario(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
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

    private function crearUsuarioOperador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (\'Usuario Prueba Solicitud\', :email, :password, 1, :institucion_id, :dependencia_id)',
            [
                'email' => "solicitud-operador-$sufijo@snies.local",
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

    private function crearUsuarioAdministrador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (\'Otro Administrador De Prueba\', :email, :password, 1, :institucion_id, :dependencia_id)',
            [
                'email' => "solicitud-admin-$sufijo@snies.local",
                'password' => password_hash('password-inicial-prueba', PASSWORD_DEFAULT),
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
            ]
        );

        $rolAdminId = $this->columnaUnica("SELECT id FROM roles WHERE slug = 'admin'");

        if ($rolAdminId === null) {
            self::markTestSkipped("Requiere el rol 'admin' ya sembrado.");
        }

        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
            ->execute(['user_id' => $userId, 'rol_id' => $rolAdminId]);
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
     * Ejecuta una instrucción PHP arbitraria en un subproceso real,
     * autenticado como $actorUserId, con un token CSRF válido ya
     * colocado en sesión y en $_POST['_csrf_token'] (mismo patrón que
     * ImpersonacionTest::ejecutarImpersonacion()).
     *
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarEnSubproceso(string $instruccion, int $actorUserId): array
    {
        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $lineas = [
            'require ' . var_export(base_path('vendor/autoload.php'), true) . ';',
            '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');',
            '\Nucleo\Session::start();',
            '$_SESSION["auth_user"] = ' . var_export(
                ['id' => $actorUserId, 'nombre' => 'Subproceso de prueba', 'email' => 'subproceso@snies.local'],
                true
            ) . ';',
            '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';',
            '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];',
            $instruccion,
        ];

        $script = "<?php\n" . implode("\n", $lineas) . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineasSalida, $codigo);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineasSalida)];
    }
}
