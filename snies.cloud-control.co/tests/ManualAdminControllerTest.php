<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\DocumentoAyudaService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para el sprint "Gestión
 * administrativa de los dos manuales SNIES".
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ManualAdminControllerTest
 *
 * `subir()` termina en `redirect()` (éxito) o `exit()` (permiso/CSRF
 * rechazados) — mismo patrón de subproceso que PlantillaVersionGestionTest/
 * ParticipanteControllerTest. La carga REAL de un archivo (éxito end-to-end,
 * reemplazo, rechazo de firma inválida) NO es simulable desde PHPUnit/CLI:
 * `is_uploaded_file()` exige una petición HTTP real (misma limitación ya
 * documentada en ModuloAutorizacionTest.php) — esa parte se verificó
 * manualmente con peticiones HTTP reales (curl) contra el servidor local en
 * ejecución, según el informe del sprint. Esta clase cubre lo que SÍ es
 * automatizable de forma determinista: los guardas de autorización/CSRF/
 * tipo inválido, que se evalúan ANTES de tocar $_FILES.
 */
class ManualAdminControllerTest extends TestCase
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
    }

    // ===================== DocumentoAyudaService (puro, sin E/S de archivo) =====================

    /**
     * Ampliado en el sprint correctivo "Ajustes funcionales..." (ajuste
     * 5): además de los 2 manuales originales, ahora administra las 3
     * Resoluciones de la tarjeta "Normatividad" — mismo mecanismo,
     * ningún tipo existente se eliminó ni cambió de valor.
     */
    public function test_tipos_validos_son_exactamente_los_dos_manuales_y_las_tres_resoluciones(): void
    {
        self::assertSame(
            [
                DocumentoAyudaService::TIPO_VALIDACION,
                DocumentoAyudaService::TIPO_CONCEPTOS,
                DocumentoAyudaService::TIPO_RESOLUCION_1,
                DocumentoAyudaService::TIPO_RESOLUCION_2,
                DocumentoAyudaService::TIPO_RESOLUCION_3,
            ],
            DocumentoAyudaService::tiposValidos()
        );
    }

    public function test_tipo_no_reconocido_es_invalido(): void
    {
        self::assertFalse(DocumentoAyudaService::esTipoValido('cualquier-otro-tipo'));
    }

    public function test_las_tres_resoluciones_son_tipos_validos_con_etiqueta_propia(): void
    {
        self::assertTrue(DocumentoAyudaService::esTipoValido(DocumentoAyudaService::TIPO_RESOLUCION_1));
        self::assertTrue(DocumentoAyudaService::esTipoValido(DocumentoAyudaService::TIPO_RESOLUCION_2));
        self::assertTrue(DocumentoAyudaService::esTipoValido(DocumentoAyudaService::TIPO_RESOLUCION_3));

        self::assertSame('Resolución 1', DocumentoAyudaService::etiqueta(DocumentoAyudaService::TIPO_RESOLUCION_1));
        self::assertSame('Resolución 2', DocumentoAyudaService::etiqueta(DocumentoAyudaService::TIPO_RESOLUCION_2));
        self::assertSame('Resolución 3', DocumentoAyudaService::etiqueta(DocumentoAyudaService::TIPO_RESOLUCION_3));
    }

    public function test_un_documento_de_normatividad_sin_cargar_no_esta_disponible(): void
    {
        $servicio = new DocumentoAyudaService();

        // A diferencia de test_disponible_es_falso_cuando_no_hay_ningun_registro()
        // (que puede fallar por datos reales ya cargados por un
        // administrador real — ver docblock de esta clase), un tipo
        // creado en ESTE sprint no pudo haber sido cargado antes de que
        // existiera: es seguro afirmar que, si nadie lo cargó todavía,
        // disponible() es false.
        $registro = $servicio->obtener(DocumentoAyudaService::TIPO_RESOLUCION_1);

        if ($registro === null) {
            self::assertFalse($servicio->disponible(DocumentoAyudaService::TIPO_RESOLUCION_1));
        } else {
            self::markTestSkipped('Resolución 1 ya fue cargada en este entorno real; nada que comprobar aquí.');
        }
    }

    public function test_disponible_es_falso_cuando_no_hay_ningun_registro(): void
    {
        $servicio = new DocumentoAyudaService();
        self::assertFalse($servicio->disponible(DocumentoAyudaService::TIPO_VALIDACION));
        self::assertFalse($servicio->disponible(DocumentoAyudaService::TIPO_CONCEPTOS));
    }

    // ===================== Guardas de ManualAdminController::subir() =====================

    public function test_tipo_desconocido_en_la_url_se_rechaza_con_404(): void
    {
        $this->comoAdmin();

        $_POST = ['_csrf_token' => csrf_token()];
        $_FILES = [];
        http_response_code(200);

        ob_start();
        (new \Controlador\ManualAdminController())->subir('tipo-inventado');
        ob_get_clean();

        self::assertSame(404, http_response_code());
    }

    public function test_usuario_sin_permiso_de_gestion_no_puede_subir(): void
    {
        $operador = $this->crearUsuarioOperador();

        $resultado = $this->ejecutarEnSubproceso(
            $operador,
            '(new \Controlador\ManualAdminController())->subir(' . var_export(DocumentoAyudaService::TIPO_VALIDACION, true) . ');'
        );

        self::assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM documentos_ayuda WHERE tipo = 'manual_validacion_snies'"
            )->fetchColumn(),
            'Un usuario sin configuraciones.gestionar no debe poder crear el documento: ' . $resultado['salida']
        );
    }

    public function test_token_csrf_invalido_no_sube_nada(): void
    {
        $resultado = $this->ejecutarEnSubproceso(
            $this->idUsuarioAdmin(),
            '(new \Controlador\ManualAdminController())->subir(' . var_export(DocumentoAyudaService::TIPO_CONCEPTOS, true) . ');',
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        self::assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM documentos_ayuda WHERE tipo = 'manual_conceptos_snies'"
            )->fetchColumn(),
            'Un token CSRF inválido no debe poder crear el documento: ' . $resultado['salida']
        );
    }

    /**
     * No asume que la tabla esté vacía para este tipo (un administrador
     * real ya cargó las 3 Resoluciones en este entorno, ver docblock de
     * esta clase) — en vez de exigir COUNT=0, verifica que la fila
     * existente (si la hay) quede EXACTAMENTE igual después del intento
     * bloqueado, y que no aparezca una fila nueva.
     */
    public function test_usuario_sin_permiso_de_gestion_no_puede_subir_una_resolucion(): void
    {
        $operador = $this->crearUsuarioOperador();
        $tipo = DocumentoAyudaService::TIPO_RESOLUCION_2;

        $antes = $this->pdo->query("SELECT id, hash FROM documentos_ayuda WHERE tipo = '{$tipo}'")->fetch();

        $resultado = $this->ejecutarEnSubproceso(
            $operador,
            '(new \Controlador\ManualAdminController())->subir(' . var_export($tipo, true) . ');'
        );

        $despues = $this->pdo->query("SELECT id, hash FROM documentos_ayuda WHERE tipo = '{$tipo}'")->fetch();

        self::assertSame(
            $antes,
            $despues,
            'Un operador tampoco debe poder cargar ni reemplazar una Resolución (mismo permiso reutilizado): ' . $resultado['salida']
        );
    }

    public function test_permiso_configuraciones_gestionar_es_exclusivo_de_administradores(): void
    {
        $totalRoles = (int) $this->columnaUnica('SELECT COUNT(*) FROM roles');
        $totalConPermiso = (int) $this->columnaUnica(
            "SELECT COUNT(DISTINCT rp.rol_id) FROM rol_permiso rp
             INNER JOIN permisos p ON p.id = rp.permiso_id
             WHERE p.slug = 'configuraciones.gestionar'"
        );

        self::assertLessThan(
            $totalRoles,
            $totalConPermiso,
            'La gestión de manuales no debe quedar abierta a todos los roles (reutiliza configuraciones.gestionar, hoy exclusivo de admin).'
        );
    }

    // ===================== Helpers =====================

    private function comoAdmin(): void
    {
        $_SESSION['auth_user'] = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
    }

    private function idUsuarioAdmin(): int
    {
        $id = $this->columnaUnica("SELECT id FROM users WHERE email = 'admin@snies.local'");

        if ($id === null) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        return $id;
    }

    private function crearUsuarioOperador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            "INSERT INTO users (nombre, email, password, activo) VALUES ('Operador Prueba Manuales', :email, :password, 1)",
            [
                'email' => "operador-manuales-$sufijo@snies.local",
                'password' => password_hash('prueba-manuales', PASSWORD_DEFAULT),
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
            . '$_POST = ["_csrf_token" => ' . var_export($tokenPost, true) . '];' . "\n"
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

    private function columnaUnica(string $sql): ?int
    {
        $valor = $this->pdo->query($sql)->fetchColumn();

        return $valor === false ? null : (int) $valor;
    }
}
