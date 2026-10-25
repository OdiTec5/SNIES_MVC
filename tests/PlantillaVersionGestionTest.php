<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para la eliminación de
 * versiones de plantilla (`PlantillaVersionController::destroy()`,
 * sprint correctivo "Retirar previsualizador, reparar eliminación y
 * corregir módulos inesperados"). Mismo patrón de fixture/limpieza que
 * ModuloAutorizacionTest.php (crea su propio módulo/plantilla/versiones/
 * carga, todo autolimpiado en tearDown()).
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=PlantillaVersionGestionTest
 *
 * ESTRATEGIA DE PRUEBA: `destroy()` termina en `redirect()` (éxito) o en
 * `require_permission()`/`verifyCsrfOrFail()` (rechazo) — las tres rutas
 * llaman a `exit()`. Invocar el controlador directamente en el mismo
 * proceso de PHPUnit mataría el runner completo. La vía que SÍ funciona,
 * ya usada en este proyecto, es ejecutar `destroy()` en un subproceso PHP
 * real e independiente (`exec()`) y verificar el EFECTO (fila/archivo)
 * desde el proceso padre de PHPUnit, que nunca ejecuta el `exit()`. Se
 * usa para los 4 casos que terminan en `exit()`: éxito, sin permiso,
 * token CSRF inválido y versión con cargas vía un segundo usuario.
 * `#[RunInSeparateProcess]` de PHPUnit se probó y resultó insuficiente:
 * un `exit()` a mitad de la prueba impide que el propio PHPUnit complete
 * su protocolo de reporte incluso en un proceso aislado ("ended
 * unexpectedly", confirmado empíricamente).
 */
class PlantillaVersionGestionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    private int $moduloId = 0;

    private int $plantillaId = 0;

    private int $versionSinCargas = 0;

    private int $versionConCarga = 0;

    private int $periodoId = 0;

    private int $institucionId = 0;

    private int $dependenciaId = 0;

    private string $rutaSinCargas = '';

    private string $rutaConCarga = '';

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

        $this->construirFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->archivosCreados as $ruta) {
            $this->borrarConReintento($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    /**
     * 1. Un usuario autorizado elimina una versión SIN cargas asociadas:
     * se borra la fila y el archivo físico. Verifica el EFECTO real tras
     * un subproceso (ver docblock de la clase), no solo que el método se
     * haya podido invocar.
     */
    public function test_usuario_autorizado_elimina_version_sin_cargas(): void
    {
        $idABorrar = $this->crearVersionDesechable();
        $rutaFisica = base_path($this->pdo->query(
            "SELECT archivo_path FROM plantilla_versiones WHERE id = {$idABorrar}"
        )->fetchColumn());

        self::assertFileExists($rutaFisica);

        $resultado = $this->ejecutarEnSubproceso('destroy', (string) $idABorrar, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso de eliminación debió terminar sin errores: ' . $resultado['salida']);

        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM plantilla_versiones WHERE id = {$idABorrar}")->fetchColumn()
        );
        self::assertFileDoesNotExist($rutaFisica);

        // Ya se borró: no debe intentarse limpiar de nuevo en tearDown().
        $this->creados = array_values(array_filter(
            $this->creados,
            static fn (array $f): bool => !($f['tabla'] === 'plantilla_versiones' && $f['id'] === $idABorrar)
        ));
    }

    /**
     * 3. Un usuario sin el permiso 'plantillas_versiones.gestionar'
     * (rol operador) no puede eliminar: `require_permission()` rechaza
     * la petición con `exit()` ANTES de llegar a la lógica de borrado, y
     * la fila sigue existiendo — verificado por el EFECTO real (la fila
     * sobrevive), no por inspección de la precondición únicamente.
     */
    public function test_usuario_sin_permiso_no_elimina(): void
    {
        $operador = $this->crearUsuarioOperador();
        $idABorrar = $this->crearVersionDesechable();

        $resultado = $this->ejecutarEnSubproceso('destroy', (string) $idABorrar, $operador);

        self::assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM plantilla_versiones WHERE id = {$idABorrar}")->fetchColumn(),
            'Un usuario sin permiso no debe poder eliminar la versión: ' . $resultado['salida']
        );
    }

    /**
     * 4. Un token CSRF inválido no elimina nada: `verifyCsrfOrFail()`
     * rechaza la petición con `exit()` ANTES de llegar a la lógica de
     * borrado, y la fila sigue existiendo.
     */
    public function test_token_csrf_invalido_no_elimina(): void
    {
        $idABorrar = $this->crearVersionDesechable();

        $resultado = $this->ejecutarEnSubproceso(
            'destroy',
            (string) $idABorrar,
            $this->idUsuarioAdmin(),
            tokenEnviado: 'token-manipulado-no-coincide'
        );

        self::assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM plantilla_versiones WHERE id = {$idABorrar}")->fetchColumn(),
            'Un token CSRF inválido no debe poder eliminar la versión: ' . $resultado['salida']
        );
    }

    /** 2. Una versión CON cargas asociadas conserva su integridad: no se borra la fila ni el archivo. */
    public function test_version_con_cargas_asociadas_no_se_elimina(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());

        $_POST = ['_csrf_token' => csrf_token()];

        ob_start();
        (new \Controlador\PlantillaVersionController())->destroy((string) $this->versionConCarga);
        $salida = ob_get_clean();

        self::assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM plantilla_versiones WHERE id = {$this->versionConCarga}"
            )->fetchColumn(),
            'La versión con cargas asociadas debe seguir existiendo.'
        );
        self::assertFileExists($this->rutaConCarga);
        self::assertStringContainsString('cargas de usuarios asociadas', $salida);
    }

    /** 8. Eliminar una versión no borra el archivo de OTRA versión distinta (nunca hay archivos compartidos), ni la plantilla/módulo. */
    public function test_eliminar_una_version_no_afecta_otros_registros(): void
    {
        self::assertFileExists($this->rutaSinCargas);
        self::assertFileExists($this->rutaConCarga);
        self::assertNotSame($this->rutaSinCargas, $this->rutaConCarga);

        $idABorrar = $this->crearVersionDesechable();

        $resultado = $this->ejecutarEnSubproceso('destroy', (string) $idABorrar, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso de eliminación debió terminar sin errores: ' . $resultado['salida']);

        self::assertFileExists($this->rutaSinCargas);
        self::assertFileExists($this->rutaConCarga);
        self::assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM plantillas WHERE id = {$this->plantillaId}")->fetchColumn()
        );
        self::assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM modulos WHERE id = {$this->moduloId}")->fetchColumn()
        );

        $this->creados = array_values(array_filter(
            $this->creados,
            static fn (array $f): bool => !($f['tabla'] === 'plantilla_versiones' && $f['id'] === $idABorrar)
        ));
    }

    /** 5. Un identificador de versión inexistente se rechaza con 404, sin ningún cambio en la base de datos. */
    public function test_identificador_inexistente_se_rechaza(): void
    {
        $this->comoUsuario($this->idUsuarioAdmin());
        $totalAntes = $this->totalVersiones();

        $_POST = ['_csrf_token' => csrf_token()];
        http_response_code(200);
        ob_start();
        (new \Controlador\PlantillaVersionController())->destroy('999999999');
        ob_get_clean();

        self::assertSame(404, http_response_code());
        self::assertSame($totalAntes, $this->totalVersiones());
    }

    /** 7. El respaldo real contra referencias rotas es la restricción de BD (ON DELETE RESTRICT), no solo la comprobación de aplicación. */
    public function test_la_base_de_datos_rechaza_el_delete_directo_de_una_version_con_cargas(): void
    {
        $this->expectException(\PDOException::class);

        $this->pdo->prepare('DELETE FROM plantilla_versiones WHERE id = :id')
            ->execute(['id' => $this->versionConCarga]);
    }

    /** 6. Cancelar en el modal no envía ninguna petición al servidor: no hay nada que verificar del lado del backend (garantía estructural de la UI, no de este flujo HTTP). */
    public function test_la_cancelacion_es_puramente_del_lado_del_cliente(): void
    {
        self::markTestSkipped(
            'Cancelar el modal nunca construye ni envía un fetch/POST (ver public/assets/js/plantilla-gestion.js: '
            . 'el formulario solo se envía al pulsar "Confirmar eliminación") — no hay ninguna petición HTTP que '
            . 'verificar en este caso, por construcción.'
        );
    }

    // ===================== Helpers =====================

    private function totalVersiones(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM plantilla_versiones')->fetchColumn();
    }

    /**
     * `@unlink()` directo falló esporádicamente en Windows para archivos
     * recién escritos por PhpSpreadsheet (handle del SO liberado con un
     * pequeño retraso) — reintenta unas pocas veces antes de ceder, para
     * no dejar archivos de prueba huérfanos en storage/templates/.
     */
    private function borrarConReintento(string $ruta): void
    {
        for ($intento = 0; $intento < 5; $intento++) {
            if (!is_file($ruta) || @unlink($ruta)) {
                return;
            }

            usleep(50000);
        }
    }

    /**
     * Ejecuta `(new PlantillaVersionController())->$metodo($id)` en un
     * subproceso PHP real, independiente del proceso de PHPUnit (ver
     * docblock de la clase). `$tokenEnviado`, si se indica, simula un
     * CSRF que NO coincide con el de sesión (para probar el rechazo real
     * de `verifyCsrfOrFail()`); por defecto se envía el token correcto.
     *
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarEnSubproceso(string $metodo, string $id, int $userId, ?string $tokenEnviado = null): array
    {
        $tokenReal = 'subprocess-' . bin2hex(random_bytes(4));
        $tokenPost = $tokenEnviado ?? $tokenReal;

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($tokenReal, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($tokenPost, true) . '];' . "\n"
            . '(new \Controlador\PlantillaVersionController())->' . $metodo . '(' . var_export($id, true) . ');' . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
    }

    private function crearVersionDesechable(): int
    {
        $ruta = $this->generarXlsxSimple(storage_path('templates') . '/phpunit_destroy_' . uniqid() . '.xlsx');
        $this->archivosCreados[] = $ruta;

        return $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, :version, 'desechable.xlsx', :archivo_path, 0)",
            [
                'plantilla_id' => $this->plantillaId,
                'version' => 'desechable-' . bin2hex(random_bytes(3)),
                'archivo_path' => $this->rutaRelativa($ruta),
            ]
        );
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

    private function crearUsuarioOperador(): int
    {
        $sufijo = bin2hex(random_bytes(3));

        $userId = $this->crear('users',
            'INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (\'Usuario Prueba Gestion\', :email, :password, 1, :institucion_id, :dependencia_id)',
            [
                'email' => "operador-gestion-$sufijo@snies.local",
                'password' => password_hash('prueba-gestion', PASSWORD_DEFAULT),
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

    private function rutaRelativa(string $rutaAbsoluta): string
    {
        return trim(str_replace('\\', '/', str_replace(base_path(), '', $rutaAbsoluta)), '/');
    }

    private function generarXlsxSimple(string $ruta, bool $conHojaVacia = false): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja1 = $spreadsheet->getActiveSheet();
        $hoja1->setTitle('DATOS');
        $hoja1->fromArray(['COL_A', 'COL_B'], null, 'A1');
        $hoja1->fromArray(['valor-1', 'valor-2'], null, 'A2');

        $hoja2 = $spreadsheet->createSheet();

        if ($conHojaVacia) {
            $hoja2->setTitle('HOJA_VACIA');
        } else {
            $hoja2->setTitle('OTRA_HOJA');
            $hoja2->fromArray(['COL_X'], null, 'A1');
        }

        (new Xlsx($spreadsheet))->save($ruta);

        return $ruta;
    }

    private function construirFixture(): void
    {
        $sufijo = bin2hex(random_bytes(3));

        $this->moduloId = $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)',
            ['nombre' => "Modulo Gestion Plantillas $sufijo", 'slug' => "modulo-gestion-plantillas-$sufijo"]
        );

        $this->institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $this->dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $this->periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($this->institucionId === 0 || $this->dependenciaId === 0 || $this->periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $this->plantillaId = $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            ['modulo_id' => $this->moduloId, 'nombre' => "Plantilla Gestion $sufijo", 'slug' => "plantilla-gestion-$sufijo"]
        );

        $this->rutaSinCargas = $this->generarXlsxSimple(storage_path('templates') . '/phpunit_gestion_a_' . uniqid() . '.xlsx');
        $this->archivosCreados[] = $this->rutaSinCargas;

        $this->versionSinCargas = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '1.0', 'sin-cargas.xlsx', :archivo_path, 1)",
            ['plantilla_id' => $this->plantillaId, 'archivo_path' => $this->rutaRelativa($this->rutaSinCargas)]
        );

        $this->rutaConCarga = $this->generarXlsxSimple(
            storage_path('templates') . '/phpunit_gestion_b_' . uniqid() . '.xlsx',
            conHojaVacia: true
        );
        $this->archivosCreados[] = $this->rutaConCarga;

        $this->versionConCarga = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '2.0', 'con-carga.xlsx', :archivo_path, 0)",
            ['plantilla_id' => $this->plantillaId, 'archivo_path' => $this->rutaRelativa($this->rutaConCarga)]
        );

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->versionConCarga,
                'periodo_id' => $this->periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'prueba-gestion.xlsx',
                'archivo_path' => 'storage/uploads/no-existe-prueba-gestion.xlsx',
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => 100,
                'hash' => hash('sha256', 'prueba-gestion-' . $sufijo),
            ]
        );
    }
}
