<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 3 — prueba de integración
 * real (no solo unitaria, ver `DuplicateHeaderDetectorTest` para esa parte):
 * mismo patrón que `NuevasReglasValidacionIntegracionTest`, usando la MISMA
 * plantilla REAL "proyectos de investigación" (su Excel oficial vigente,
 * resuelto por el catálogo; INC-007 D5: antes la fila 3216) solo como
 * referencia de lectura. Lo único
 * que esta prueba crea (y borra en tearDown) es una fila desechable en
 * `cargas` y su `prevalidaciones`/`prevalidacion_detalles` asociada.
 */
class PrevalidacionControladorColumnasDuplicadasTest extends TestCase
{
    use LibroOficialTrait;

    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    private int $proyectosVersionId = 0;

    private string $proyectosArchivo = '';

    private const PROYECTOS_INVESTIGACION_SLUG = 'proyectos de investigación';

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

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        // INC-007 (D5): versión propia y desechable de la plantilla real, con su
        // Excel oficial VIGENTE (antes, la fila 3216 de la base de pruebas, cuyo
        // archivo ya no existe). Se borra en tearDown.
        $plantillaId = $this->columnaUnica("SELECT id FROM plantillas WHERE slug = '" . self::PROYECTOS_INVESTIGACION_SLUG . "'");
        if ($plantillaId === null) {
            self::fail('La plantilla real "proyectos de investigación" no existe en la base de pruebas.');
        }
        $this->proyectosArchivo = $this->archivoOficialVigente(self::PROYECTOS_INVESTIGACION_SLUG);
        $this->proyectosVersionId = $this->crear('plantilla_versiones',
            'INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, hash, activa) VALUES (?, ?, ?, ?, ?, 0)',
            [$plantillaId, 'phpunit-' . bin2hex(random_bytes(4)), 'Proyectos de investigación.xlsx', $this->proyectosArchivo, hash_file('sha256', base_path($this->proyectosArchivo))]
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->archivosCreados as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach ($this->creados as $fila) {
            if ($fila['tabla'] === 'cargas') {
                $this->pdo->prepare('DELETE FROM prevalidacion_detalles WHERE prevalidacion_id IN (SELECT id FROM prevalidaciones WHERE carga_id = :id)')->execute(['id' => $fila['id']]);
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = :id')->execute(['id' => $fila['id']]);
            }
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    /**
     * Flujo HTTP real completo (subproceso), contra la versión REAL de la
     * plantilla: un archivo con la columna K ("ID_OBJ_SOCIO_ECONOMICO")
     * reemplazada por un segundo "CODIGO_PROYECTO" (mismo texto exacto que
     * la columna C), con un valor DISTINTO en cada una de las dos columnas
     * — para probar que, si se perdiera, sería detectable. Confirma que:
     * (1) se reporta EXACTAMENTE un error, STRUCTURE_DUPLICATE_HEADER, con
     * ambas letras reales (C y K); (2) el motor de validadores normal
     * NUNCA llega a ejecutarse (no aparece ningún otro código, en
     * particular ningún STRUCTURE_UNEXPECTED_COLUMN ni de columna
     * faltante, aunque la estructura real también los violaría) — es decir,
     * los datos nunca llegan a adaptarse ni a colapsarse.
     */
    public function test_subproceso_detecta_encabezado_duplicado_y_no_ejecuta_el_resto_del_motor(): void
    {
        $institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($institucionId === 0 || $dependenciaId === 0 || $periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $rutaDatos = $this->generarXlsxConEncabezadoDuplicado();

        $cargaId = $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->proyectosVersionId,
                'periodo_id' => $periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'proyectos-investigacion-encabezado-duplicado.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaDatos),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaDatos),
                'hash' => hash_file('sha256', $rutaDatos),
            ]
        );

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores técnicos: ' . $resultado['salida']);

        $prevalidacion = $this->pdo->prepare('SELECT id, estado, total_errores FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $prevalidacion->execute(['id' => $cargaId]);
        $fila = $prevalidacion->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($fila, 'Debió crearse un registro de prevalidación real.');
        self::assertSame('COMPLETADA', $fila['estado']);
        self::assertSame(1, (int) $fila['total_errores'], 'Debe reportarse EXACTAMENTE un error: el motor normal nunca debe llegar a ejecutarse sobre datos ya corrompidos.');

        $estadoCarga = $this->pdo->prepare(
            'SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = :id'
        );
        $estadoCarga->execute(['id' => $cargaId]);
        self::assertSame('Con errores', $estadoCarga->fetchColumn());

        $detalles = $this->pdo->prepare('SELECT codigo, hoja, fila, celda, mensaje FROM prevalidacion_detalles WHERE prevalidacion_id = :id');
        $detalles->execute(['id' => $fila['id']]);
        $filasDetalle = $detalles->fetchAll(PDO::FETCH_ASSOC);

        self::assertCount(1, $filasDetalle);
        self::assertSame('STRUCTURE_DUPLICATE_HEADER', $filasDetalle[0]['codigo']);
        self::assertSame('PROYECTOS_INVESTIGACION', $filasDetalle[0]['hoja']);
        self::assertSame(1, (int) $filasDetalle[0]['fila']);
        self::assertSame('K1', $filasDetalle[0]['celda']);
        self::assertStringContainsString('C', $filasDetalle[0]['mensaje']);
        self::assertStringContainsString('K', $filasDetalle[0]['mensaje']);

        $this->verificarDescargaAnotada($cargaId, (int) $fila['id'], $this->idUsuarioAdmin());
    }

    /**
     * El archivo anotado que el usuario descarga debe identificar
     * correctamente el problema: la celda K1 real debe quedar resaltada y
     * con un comentario con el mensaje, y la hoja "Errores" debe listar el
     * hallazgo. Se descarga vía subproceso real (termina en `exit()` tras
     * `readfile()`, mismo patrón que el resto de la suite para rutas de
     * descarga).
     */
    private function verificarDescargaAnotada(int $cargaId, int $prevalidacionId, int $userId): void
    {
        $rutaDestino = storage_path('reports') . '/prevalidacion_' . $prevalidacionId . '.xlsx';
        $this->archivosCreados[] = $rutaDestino;

        $token = 'subprocess-' . bin2hex(random_bytes(4));
        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];' . "\n"
            . 'ob_start();' . "\n"
            . '(new \Controlador\PrevalidacionController())->descargarAnotado(' . var_export((string) $cargaId, true) . ');' . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_descarga_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);
        self::assertSame(0, $codigo, 'La descarga del archivo anotado debió terminar sin errores: ' . implode("\n", $lineas));
        self::assertFileExists($rutaDestino, 'Debió generarse el archivo anotado.');

        $anotado = IOFactory::load($rutaDestino);
        $hojaPrincipal = $anotado->getSheetByName('PROYECTOS_INVESTIGACION');
        self::assertNotNull($hojaPrincipal);

        $comentario = $hojaPrincipal->getComment('K1')->getText()->getPlainText();
        self::assertStringContainsString('repetido', $comentario, 'La celda real K1 debe quedar comentada con el mensaje del hallazgo.');

        self::assertSame(
            'FFC7CE',
            $hojaPrincipal->getStyle('K1')->getFill()->getStartColor()->getRGB(),
            'La celda real K1 debe quedar resaltada en rojo (color estándar de error).'
        );

        $hojaErrores = $anotado->getSheetByName('Errores');
        self::assertNotNull($hojaErrores, 'Debe existir la hoja "Errores" con el listado completo.');
        self::assertSame('STRUCTURE_DUPLICATE_HEADER', $hojaErrores->getCell('B2')->getValue());
    }

    /**
     * Confirma, sin servidor HTTP ni base de datos, la causa raíz exacta
     * documentada en `DuplicateHeaderDetector`: si dos columnas de la
     * misma hoja comparten el mismo texto de encabezado, el adaptador
     * (`ExcelToDataAdapter`) SÍ las colapsa, perdiendo en silencio el valor
     * de la primera — exactamente el defecto que el controlador ahora
     * evita, al nunca llegar a llamar `adapt()` cuando hay duplicados.
     */
    public function test_el_adaptador_realmente_colapsaria_los_datos_sin_esta_proteccion(): void
    {
        $hojasCrudas = [
            'H' => [
                'headers' => ['CODIGO', 'NOMBRE', 'CODIGO'],
                'rows' => [['PRIMERO', 'Juan', 'SEGUNDO']],
            ],
        ];

        $datos = (new ExcelToDataAdapter())->adapt($hojasCrudas, [
            'sheets' => [
                ['name' => 'H', 'columns' => [
                    ['name' => 'CODIGO'],
                    ['name' => 'NOMBRE'],
                ]],
            ],
        ]);

        self::assertSame('SEGUNDO', $datos['H'][0]['CODIGO'], 'Confirma la pérdida real: el valor de la primera columna CODIGO ("PRIMERO") se perdió sin ningún aviso.');
    }

    /**
     * Sin falsos positivos: ninguna plantilla OFICIAL real con un archivo
     * de referencia ya sembrado debe reportar ningún encabezado duplicado.
     */
    public function test_ninguna_plantilla_oficial_real_reporta_falsos_positivos(): void
    {
        // INC-007 (D5): los Excel oficiales vigentes del catálogo (las rutas de
        // plantilla_versiones de la base de pruebas pueden estar desfasadas).
        $archivos = array_values(array_filter(array_column(self::catalogo(), 'archivo')));

        if ($archivos === []) {
            self::markTestSkipped('No hay plantillas oficiales con archivo de referencia sembradas.');
        }

        $detector = new DuplicateHeaderDetector();
        $reader = new ExcelReader();
        $revisados = 0;

        foreach ($archivos as $rutaRelativa) {
            $rutaAbsoluta = base_path($rutaRelativa);

            if (!is_file($rutaAbsoluta)) {
                continue;
            }

            $errores = $detector->detectar($reader->read($rutaAbsoluta));
            self::assertSame([], $errores, "Falso positivo en la plantilla oficial real: {$rutaRelativa}");
            $revisados++;
        }

        self::assertGreaterThan(0, $revisados, 'Debió revisarse al menos un archivo oficial real.');
    }

    // ===================== Helpers =====================

    /**
     * Reproduce la hoja principal real "PROYECTOS_INVESTIGACION" (mismos
     * encabezados reales, mismo orden) pero con la última columna
     * ("ID_OBJ_SOCIO_ECONOMICO", K) reemplazada por un segundo
     * "CODIGO_PROYECTO" — mismo texto exacto que la columna C — con un
     * valor DISTINTO en cada una, para que una posible pérdida silenciosa
     * sea detectable si llegara a ocurrir.
     */
    private function generarXlsxConEncabezadoDuplicado(): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('PROYECTOS_INVESTIGACION');

        $encabezados = [
            'AÑO', 'SEMESTRE', 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO',
            'OBJETIVO_PROYECTO', 'RESUMEN_PROYECTO', 'RESULTADO_ESPERADO_PROYECTO',
            'FECHA_INICIO', 'ID_TIPO_PROY_INVESTIGACION', 'CODIGO_PROYECTO',
        ];
        $hoja->fromArray($encabezados, null, 'A1');

        $hoja->fromArray(
            [2024, 1, 'PI-PRIMERA-COLUMNA', 'Proyecto válido', '12', 'Objetivo', 'Resumen', 'Resultado esperado', '01/01/2024', '1', 'PI-SEGUNDA-COLUMNA'],
            null,
            'A2'
        );

        $ruta = storage_path('uploads') . '/phpunit_columnas_duplicadas_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    /** Mismo patrón que `NuevasReglasValidacionIntegracionTest::ejecutarEnSubproceso()`. */
    private function ejecutarEnSubproceso(int $cargaId, int $userId): array
    {
        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];' . "\n"
            . '(new \Controlador\PrevalidacionController())->ejecutar(' . var_export((string) $cargaId, true) . ');' . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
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
}
