<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB para el "AJUSTE
 * ADMINISTRATIVO — Asociar módulos con dependencias":
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ModuloDependenciaTest
 *
 * Mismo criterio que SolicitudRegistroTest.php: lo que no termina en
 * exit() (los rechazos de ModuloController::store()/update(), que
 * `return` antes de redirect()) se prueba directo, en el mismo proceso;
 * lo que sí termina en exit() (redirect() de éxito) se prueba en un
 * subproceso PHP real, verificando el efecto en la base de datos.
 */
class ModuloDependenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    private int $institucionId = 0;

    private int $dependenciaId = 0;

    private int $institucionAjenaId = 0;

    private int $dependenciaAjenaId = 0;

    /**
     * LIB-C: instantánea `id => dependencia_id` de los módulos existentes,
     * tomada UNA sola vez antes de la primera prueba de esta clase (las
     * pruebas que crean/actualizan módulos se ejecutan antes de la
     * comprobación B.6 y eliminan lo que crean en tearDown()).
     *
     * @var array<int, int|null>|null
     */
    private static ?array $instantaneaModulos = null;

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

        self::$instantaneaModulos ??= $this->dependenciasDeModulos();

        $this->institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $this->dependenciaId = (int) $this->columnaUnica(
            'SELECT id FROM dependencias WHERE institucion_id = ' . $this->institucionId . ' LIMIT 1'
        );

        if ($this->institucionId === 0 || $this->dependenciaId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias).');
        }

        // Segunda institución/dependencia, SOLO para probar el rechazo
        // "dependencia de otra institución" (B.3/D.5 del encargo) — el
        // dato real sembrado solo tiene una institución, así que esta es
        // la única forma de ejercer ese caso sin inventar nada sobre los
        // catálogos reales.
        $sufijo = bin2hex(random_bytes(4));
        $this->institucionAjenaId = $this->crear(
            'instituciones',
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)',
            ['codigo' => 'TEST-' . $sufijo, 'nombre' => 'Institución Ajena de Prueba ' . $sufijo]
        );
        $this->dependenciaAjenaId = $this->crear(
            'dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)',
            ['institucion_id' => $this->institucionAjenaId, 'nombre' => 'Dependencia Ajena de Prueba ' . $sufijo]
        );
    }

    protected function tearDown(): void
    {
        unset($_SESSION['auth_user'], $_SESSION['_csrf_token']);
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

    // ===================== Rechazo en el servidor (directo, sin exit) =====================

    public function test_store_rechaza_dependencia_de_otra_institucion(): void
    {
        $this->comoAdmin();

        $nombre = 'Módulo Prueba ' . bin2hex(random_bytes(4));
        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => $nombre,
            'slug' => 'modulo-prueba-' . bin2hex(random_bytes(4)),
            'orden' => '0',
            'activo' => '1',
            // Institución REAL seleccionada en el formulario, pero la
            // dependencia enviada pertenece a la institución AJENA: el
            // filtrado visual del navegador no debe sustituir esta
            // comprobación en el servidor.
            'institucion_id' => (string) $this->institucionId,
            'dependencia_id' => (string) $this->dependenciaAjenaId,
        ];

        ob_start();
        (new \Controlador\ModuloController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('Seleccione una dependencia válida', $salida);

        $existe = $this->pdo->prepare('SELECT 1 FROM modulos WHERE nombre = :nombre');
        $existe->execute(['nombre' => $nombre]);
        self::assertFalse($existe->fetchColumn(), 'No debió crearse ningún módulo con la dependencia rechazada.');
    }

    public function test_store_rechaza_dependencia_inexistente(): void
    {
        $this->comoAdmin();

        $nombre = 'Módulo Prueba ' . bin2hex(random_bytes(4));
        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => $nombre,
            'slug' => 'modulo-prueba-' . bin2hex(random_bytes(4)),
            'orden' => '0',
            'activo' => '1',
            'institucion_id' => (string) $this->institucionId,
            'dependencia_id' => '999999999',
        ];

        ob_start();
        (new \Controlador\ModuloController())->store();
        $salida = ob_get_clean();

        self::assertStringContainsString('Seleccione una dependencia válida', $salida);

        $existe = $this->pdo->prepare('SELECT 1 FROM modulos WHERE nombre = :nombre');
        $existe->execute(['nombre' => $nombre]);
        self::assertFalse($existe->fetchColumn(), 'No debió crearse ningún módulo con una dependencia inexistente.');
    }

    public function test_update_rechaza_dependencia_de_otra_institucion_y_conserva_el_valor_anterior(): void
    {
        $moduloId = $this->crearModulo(dependenciaId: null);

        $this->comoAdmin();
        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => 'Módulo Prueba Editado',
            'slug' => 'modulo-prueba-editado-' . bin2hex(random_bytes(4)),
            'orden' => '0',
            'activo' => '1',
            'institucion_id' => (string) $this->institucionAjenaId,
            'dependencia_id' => (string) $this->dependenciaId,
        ];

        ob_start();
        (new \Controlador\ModuloController())->update((string) $moduloId);
        $salida = ob_get_clean();

        self::assertStringContainsString('Seleccione una dependencia válida', $salida);

        $dependenciaActual = $this->pdo->prepare('SELECT dependencia_id FROM modulos WHERE id = :id');
        $dependenciaActual->execute(['id' => $moduloId]);
        self::assertNull($dependenciaActual->fetchColumn(), 'El valor anterior (NULL) no debió modificarse.');
    }

    public function test_store_permite_modulo_sin_ninguna_dependencia(): void
    {
        $this->comoAdmin();

        $nombre = 'Módulo Prueba ' . bin2hex(random_bytes(4));
        $_POST = [
            '_csrf_token' => csrf_token(),
            'nombre' => $nombre,
            'slug' => 'modulo-prueba-' . bin2hex(random_bytes(4)),
            'orden' => '0',
            'activo' => '1',
            'institucion_id' => '',
            'dependencia_id' => '',
        ];

        [$valores, $errores] = $this->invocarValidar($_POST);

        self::assertSame([], $errores, 'Una dependencia vacía es válida: nunca es obligatoria.');
        self::assertNull($valores['dependencia_id']);
    }

    // ===================== Frontera HTTP real (subproceso) =====================

    public function test_subproceso_crea_modulo_con_dependencia_valida_y_aparece_en_el_listado(): void
    {
        $nombre = 'Módulo Prueba ' . bin2hex(random_bytes(4));
        $slug = 'modulo-prueba-' . bin2hex(random_bytes(4));

        $resultado = $this->ejecutarEnSubproceso(
            '$_POST += ['
                . '"nombre" => ' . var_export($nombre, true) . ', '
                . '"slug" => ' . var_export($slug, true) . ', '
                . '"orden" => "0", "activo" => "1", '
                . '"institucion_id" => ' . var_export((string) $this->institucionId, true) . ', '
                . '"dependencia_id" => ' . var_export((string) $this->dependenciaId, true) . '];'
                . '(new \Controlador\ModuloController())->store();'
        );

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $fila = $this->pdo->prepare(
            "SELECT m.id, m.dependencia_id, d.nombre AS dependencia_nombre, i.nombre AS institucion_nombre
             FROM modulos m
             LEFT JOIN dependencias d ON d.id = m.dependencia_id
             LEFT JOIN instituciones i ON i.id = d.institucion_id
             WHERE m.nombre = :nombre"
        );
        $fila->execute(['nombre' => $nombre]);
        $modulo = $fila->fetch();

        self::assertNotFalse($modulo, 'El módulo debió persistirse.');
        self::assertSame($this->dependenciaId, (int) $modulo['dependencia_id']);
        self::assertNotNull($modulo['dependencia_nombre'], 'El listado debe poder mostrar el nombre de la dependencia asociada.');
        self::assertNotNull($modulo['institucion_nombre'], 'El listado debe poder mostrar la institución de esa dependencia.');

        $this->creados[] = ['tabla' => 'modulos', 'id' => (int) $modulo['id']];
    }

    public function test_subproceso_actualiza_modulo_existente_asignandole_una_dependencia(): void
    {
        $moduloId = $this->crearModulo(dependenciaId: null);

        $resultado = $this->ejecutarEnSubproceso(
            '$_POST += ['
                . '"nombre" => "Módulo Prueba Actualizado", '
                . '"slug" => "modulo-prueba-actualizado-' . bin2hex(random_bytes(4)) . '", '
                . '"orden" => "0", "activo" => "1", '
                . '"institucion_id" => ' . var_export((string) $this->institucionId, true) . ', '
                . '"dependencia_id" => ' . var_export((string) $this->dependenciaId, true) . '];'
                . '(new \Controlador\ModuloController())->update(' . var_export((string) $moduloId, true) . ');'
        );

        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $dependenciaActual = $this->pdo->prepare('SELECT dependencia_id FROM modulos WHERE id = :id');
        $dependenciaActual->execute(['id' => $moduloId]);
        self::assertSame($this->dependenciaId, (int) $dependenciaActual->fetchColumn());
    }

    // ===================== Integridad de datos reales / esquema =====================

    /**
     * B.6 del encargo: nunca se inventa (ni se altera o pierde) la dependencia
     * de un módulo ya existente. LIB-C: se compara contra la instantánea
     * tomada antes de la primera prueba de la clase, en lugar de exigir NULL
     * (los módulos reales ya tienen dependencias asignadas legítimamente).
     */
    public function test_modulos_no_creados_por_esta_prueba_conservan_dependencia_nula(): void
    {
        self::assertNotNull(self::$instantaneaModulos);

        $cambios = self::cambiosDeDependencia(self::$instantaneaModulos, $this->dependenciasDeModulos());

        self::assertSame([], $cambios, 'Ningún módulo preexistente debió recibir, cambiar ni perder su dependencia.');
    }

    /** LIB-C: la comprobación B.6 sigue detectando cambios incorrectos (datos sintéticos en memoria). */
    public function test_la_comprobacion_b6_detecta_dependencias_inventadas_cambiadas_o_perdidas(): void
    {
        $antes = [1 => null, 2 => 10, 3 => 20];

        self::assertSame([], self::cambiosDeDependencia($antes, $antes));
        self::assertSame(['1: null -> 99'], self::cambiosDeDependencia($antes, [1 => 99, 2 => 10, 3 => 20]), 'Dependencia inventada.');
        self::assertSame(['2: 10 -> 11'], self::cambiosDeDependencia($antes, [1 => null, 2 => 11, 3 => 20]), 'Dependencia cambiada.');
        self::assertSame(['3: 20 -> null'], self::cambiosDeDependencia($antes, [1 => null, 2 => 10, 3 => null]), 'Dependencia perdida.');
        self::assertSame(['3: eliminado'], self::cambiosDeDependencia($antes, [1 => null, 2 => 10]), 'Módulo preexistente eliminado.');
        self::assertSame([], self::cambiosDeDependencia($antes, $antes + [4 => 30]), 'Un módulo nuevo no es un cambio de los preexistentes.');
    }

    /** @return array<int, int|null> id => dependencia_id */
    private function dependenciasDeModulos(): array
    {
        $filas = $this->pdo->query('SELECT id, dependencia_id FROM modulos ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map(static fn ($v) => $v === null ? null : (int) $v, $filas);
    }

    /**
     * @param array<int, int|null> $antes
     * @param array<int, int|null> $despues
     * @return list<string>
     */
    private static function cambiosDeDependencia(array $antes, array $despues): array
    {
        $cambios = [];

        foreach ($antes as $id => $dependencia) {
            if (!array_key_exists($id, $despues)) {
                $cambios[] = "{$id}: eliminado";
            } elseif ($despues[$id] !== $dependencia) {
                $cambios[] = $id . ': ' . ($dependencia ?? 'null') . ' -> ' . ($despues[$id] ?? 'null');
            }
        }

        return $cambios;
    }

    /** B.7 del encargo: el cambio de esquema no debe permitir perder la referencia de forma silenciosa. */
    public function test_fk_impide_eliminar_una_dependencia_referenciada_por_un_modulo(): void
    {
        $moduloId = $this->crearModulo($this->dependenciaAjenaId);

        $this->expectException(PDOException::class);

        try {
            $this->pdo->prepare('DELETE FROM dependencias WHERE id = :id')->execute(['id' => $this->dependenciaAjenaId]);
        } finally {
            $dependenciaActual = $this->pdo->prepare('SELECT dependencia_id FROM modulos WHERE id = :id');
            $dependenciaActual->execute(['id' => $moduloId]);
            self::assertSame($this->dependenciaAjenaId, (int) $dependenciaActual->fetchColumn());
        }
    }

    // ===================== Helpers =====================

    private function comoAdmin(): void
    {
        $_SESSION['auth_user'] = ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Admin Real', 'email' => 'admin@snies.local'];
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

    private function crearModulo(?int $dependenciaId): int
    {
        return $this->crear(
            'modulos',
            'INSERT INTO modulos (nombre, slug, descripcion, orden, activo, dependencia_id)
             VALUES (:nombre, :slug, NULL, 0, 1, :dependencia_id)',
            [
                'nombre' => 'Módulo Prueba ' . bin2hex(random_bytes(4)),
                'slug' => 'modulo-prueba-' . bin2hex(random_bytes(4)),
                'dependencia_id' => $dependenciaId,
            ]
        );
    }

    /**
     * Invoca el método privado ModuloController::validar() directamente
     * (no persiste nada ni redirige) — solo para el caso "dependencia
     * vacía es válida", que no tiene ningún efecto observable distinto
     * en la base de datos que valga la pena probar vía store() real.
     *
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function invocarValidar(array $input): array
    {
        $metodo = new \ReflectionMethod(\Controlador\ModuloController::class, 'validar');
        $metodo->setAccessible(true);

        return $metodo->invoke(new \Controlador\ModuloController(), $input);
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
     * autenticado como admin, con un token CSRF válido ya colocado en
     * sesión y en $_POST['_csrf_token'] (mismo patrón que
     * SolicitudRegistroTest::ejecutarEnSubproceso()).
     *
     * @return array{codigo:int,salida:string}
     */
    private function ejecutarEnSubproceso(string $instruccion): array
    {
        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $lineas = [
            'require ' . var_export(base_path('vendor/autoload.php'), true) . ';',
            '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');',
            '\Nucleo\Session::start();',
            '$_SESSION["auth_user"] = ' . var_export(
                ['id' => $this->idUsuarioAdmin(), 'nombre' => 'Subproceso de prueba', 'email' => 'subproceso@snies.local'],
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
