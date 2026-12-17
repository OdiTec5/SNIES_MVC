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
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\PrevalidationResultService;

/**
 * INC-003-A, recorrido HTTP real (`PrevalidacionController::ejecutar()` y
 * `verResultado()` en un subproceso, base aislada `snies_mvc_test`) sobre una
 * carga con el archivo oficial real de «Admitidos» (hoja ADMITIDO, modo
 * obligatorio): caso A13 (resultado persistido, celda física, anotado y
 * aviso), maestro vacío y caso A9 (fallo de la consulta al maestro).
 */
class TransversalFlujoRealTest extends TestCase
{
    use LibroOficialTrait;

    // INC-007 (D5): Excel oficial vigente de «Admitidos», resuelto por el catálogo.
    private string $admitidos = '';

    private ?PDO $pdo = null;

    /** @var list<array{tabla: string, id: int}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivos = [];

    private string $marca = '';

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        if (getenv('DB_DATABASE') !== 'snies_mvc_test' || (glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('Requiere snies_mvc_test y los Excel oficiales en storage/templates.');
        }

        $this->admitidos = $this->archivoOficialVigente('admitidos');

        $this->marca = 'phpunit_inc003_' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        $this->limpiarMaestroDePrueba();

        foreach ($this->archivos as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach ($this->creados as $fila) {
            if ($fila['tabla'] === 'cargas') {
                $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id IN (SELECT id FROM prevalidaciones WHERE carga_id = ?)")->execute([$fila['id']]);
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = ?')->execute([$fila['id']]);
                $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'cargas' AND subject_id = ?")->execute([$fila['id']]);
            }
        }

        foreach (array_reverse($this->creados) as $fila) {
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE id = ?")->execute([$fila['id']]);
        }
    }

    /** A13 + A12: documento registrado válido, inexistente con su celda física; resultado, aviso y anotado. */
    public function test_flujo_real_documento_inexistente_resultado_aviso_y_anotado(): void
    {
        [$cargaId, $ruta] = $this->cargaAdmitidos(['DOC-INC003-SI', 'DOC-INC003-NO']);
        $huella = hash_file('sha256', $ruta);
        $this->sembrarCentinela();
        $this->insertarParticipante('DOC-INC003-SI', 'PRUEBA', 'PRUEBA');

        $this->subproceso('ejecutar', $cargaId);

        $prevalidacion = $this->prevalidacion($cargaId);
        self::assertSame(['COMPLETADA', 1, '1.2.4'], [$prevalidacion['estado'], (int) $prevalidacion['total_errores'], $prevalidacion['version_motor']]);
        self::assertSame('Con errores', $this->estadoCarga($cargaId), 'Nunca «Prevalidada» con un documento inexistente.');

        $detalles = (new PrevalidationResultService())->detalles((int) $prevalidacion['id']);
        self::assertSame(
            [['PARTICIPANTE_NO_ENCONTRADO', 'participante', 'ADMITIDO', 3, 'D3', 'NUM_DOCUMENTO', 'DOC-INC003-NO']],
            array_map(static fn ($d) => [$d['codigo'], $d['categoria'], $d['hoja'], (int) $d['fila'], $d['celda'], $d['columna'], $d['valor_actual']], $detalles)
        );

        $vista = (string) preg_replace('/\s+/', ' ', $this->subproceso('verResultado', $cargaId));
        self::assertStringContainsString('ejecutó la validación transversal contra el maestro de Participantes', $vista);
        self::assertStringContainsString('ADMITIDO</strong>: NUM_DOCUMENTO debe existir en el maestro.', $vista);
        self::assertStringNotContainsString('no contó con validación transversal', $vista);

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);
        $wb = IOFactory::load($anotado);
        self::assertSame($huella, hash_file('sha256', $ruta), 'El archivo cargado no se modifica.');
        self::assertStringContainsString('maestro de Participantes', $wb->getSheetByName('ADMITIDO')->getComment('D3')->getText()->getPlainText());
        self::assertSame('', trim($wb->getSheetByName('ADMITIDO')->getComment('D2')->getText()->getPlainText()), 'El documento registrado no se anota.');
        self::assertSame('PARTICIPANTE_NO_ENCONTRADO', $this->valorEnErrores($wb, 'PARTICIPANTE_NO_ENCONTRADO'));
        $wb->disconnectWorksheets();
    }

    /**
     * INC-004 / INC-007: resultados históricos. Cada prevalidación conserva su versión; un resultado 1.1.0
     * sigue mostrando las comprobaciones transversales que ejecutó y uno anterior a 1.1.0 no se
     * las atribuye. La vista no atribuye a ninguna versión las reglas de INC-004 (no las enumera).
     */
    public function test_presentacion_de_resultados_historicos_por_version(): void
    {
        [$cargaId] = $this->cargaAdmitidos(['DOC-INC004-SI']);
        $this->sembrarCentinela();
        $this->insertarParticipante('DOC-INC004-SI', 'PRUEBA', 'PRUEBA');
        $this->subproceso('ejecutar', $cargaId);
        $id = (int) $this->prevalidacion($cargaId)['id'];
        $ver = fn () => (string) preg_replace('/\s+/', ' ', $this->subproceso('verResultado', $cargaId));

        self::assertSame('1.2.4', $this->prevalidacion($cargaId)['version_motor'], 'La ejecución nueva registra 1.2.4 (INC-PROD-002).');
        self::assertStringContainsString('ejecutó la validación transversal', $ver());
        self::assertStringContainsString('<td>1.2.4</td>', $ver());

        // INC-007 / INC-009 / INC-PROD-001 / INC-PROD-002: las versiones históricas 1.2.3, 1.2.2, 1.2.1, 1.2.0, 1.1.0 y 1.0.0 conservan su presentación.
        foreach (['1.2.3' => true, '1.2.2' => true, '1.2.1' => true, '1.2.0' => true, '1.1.0' => true, '1.0.0' => false, '1.10.0' => true] as $version => $conTransversal) {
            $this->pdo->prepare('UPDATE prevalidaciones SET version_motor = ? WHERE id = ?')->execute([$version, $id]);
            $html = $ver();
            self::assertStringContainsString("<td>{$version}</td>", $html, 'Se muestra la versión histórica guardada.');
            self::assertSame($conTransversal, str_contains($html, 'ejecutó la validación transversal'), "{$version}: comprobaciones transversales");
            self::assertSame(!$conTransversal, str_contains($html, 'versión anterior del motor'), "{$version}: aviso de versión anterior");
        }
    }

    /** Maestro vacío en el alcance de la carga: error propio (no «no encontrado» ni validación satisfactoria). */
    public function test_flujo_real_maestro_vacio(): void
    {
        $alcance = (int) $this->pdo->query('SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL OR institucion_id = (SELECT id FROM instituciones ORDER BY id LIMIT 1)')->fetchColumn();

        if ($alcance !== 0) {
            self::markTestSkipped('El maestro de snies_mvc_test tiene registros en el alcance de la carga.');
        }

        [$cargaId] = $this->cargaAdmitidos(['DOC-INC003-A', 'DOC-INC003-B']);
        $this->subproceso('ejecutar', $cargaId);

        $prevalidacion = $this->prevalidacion($cargaId);
        $detalles = (new PrevalidationResultService())->detalles((int) $prevalidacion['id']);
        self::assertSame('Con errores', $this->estadoCarga($cargaId));
        self::assertSame(
            [['PARTICIPANTES_MAESTRO_VACIO', 'ADMITIDO', 1, 'D1']],
            array_map(static fn ($d) => [$d['codigo'], $d['hoja'], (int) $d['fila'], $d['celda']], $detalles)
        );
    }

    /** A9: la consulta al maestro falla -> ERROR_TECNICO, carga Pendiente; nunca validada. */
    public function test_flujo_real_fallo_de_consulta_al_maestro(): void
    {
        [$cargaId] = $this->cargaAdmitidos(['DOC-INC003-A']);
        $this->sembrarCentinela();

        $this->subproceso('ejecutar', $cargaId, fallarMaestro: true);

        $prevalidacion = $this->prevalidacion($cargaId);
        self::assertSame('ERROR_TECNICO', $prevalidacion['estado']);
        self::assertStringContainsString('No fue posible consultar el maestro de Participantes', (string) $prevalidacion['mensaje_error']);
        self::assertSame('Pendiente', $this->estadoCarga($cargaId), 'La carga no se da por validada.');
    }

    // ===================== Apoyo =====================

    /** @return array{0: int, 1: string} carga y ruta del archivo (ADMITIDO con un documento por fila + INFO oficial) */
    private function cargaAdmitidos(array $documentos): array
    {
        $periodo = $this->pdo->query('SELECT id, anio, semestre FROM periodos WHERE activo = 1 ORDER BY anio, semestre, id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $institucion = (int) $this->pdo->query('SELECT id FROM instituciones ORDER BY id LIMIT 1')->fetchColumn();
        $dependencia = (int) $this->pdo->query('SELECT id FROM dependencias ORDER BY id LIMIT 1')->fetchColumn();

        if ($periodo === false || $institucion === 0 || $dependencia === 0) {
            self::markTestSkipped('Requiere catálogos base sembrados.');
        }

        $modulo = $this->crear('modulos', 'INSERT INTO modulos (nombre, slug, activo) VALUES (?, ?, 1)', ["Modulo {$this->marca}", "modulo-{$this->marca}"]);
        // Nombre de la hoja INFO oficial; slug ajeno a las definiciones curadas (ruta automática real).
        $plantilla = $this->crear('plantillas', 'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (?, ?, ?, 1)', [$modulo, 'Admitidos', "admitidos-{$this->marca}"]);
        $version = $this->crear('plantilla_versiones', "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa) VALUES (?, '1.0', 'Admitidos.xlsx', ?, 1)", [$plantilla, $this->admitidos]);

        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('ADMITIDO');
        $hoja->fromArray(['AÑO', 'SEMESTRE', 'ID_TIPO_DOCUMENTO', 'NUM_DOCUMENTO', 'PRO_CONSECUTIVO', 'ID_MUNICIPIO', 'TELEFONO_CONTACTO', 'EMAIL_PERSONAL', 'FECHA_NACIMIENTO', 'ID_ESTRATO', 'ID_BENEFICIARIO_LEY_VETERANOS'], null, 'A1');
        foreach (array_values($documentos) as $i => $documento) {
            $hoja->fromArray([(int) $periodo['anio'], (int) $periodo['semestre'], 'CC', $documento, 123456, 8001, '3000000000', 'prueba@example.com', '01/01/2000', 2, 1], null, 'A' . ($i + 2));
        }
        $oficial = IOFactory::load(base_path($this->admitidos));
        $libro->createSheet()->setTitle('INFO')->fromArray($oficial->getSheetByName('INFO')->toArray(null, true, true, false));
        $ruta = storage_path('uploads') . "/{$this->marca}_" . uniqid() . '.xlsx';
        (new Xlsx($libro))->save($ruta);
        $this->archivos[] = $ruta;

        $carga = $this->crear('cargas',
            'INSERT INTO cargas (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES (?, ?, ?, ?, ?, (SELECT id FROM estados WHERE nombre = \'Pendiente\'), ?, ?, ?, ?, ?)',
            [$version, (int) $periodo['id'], $this->admin(), $institucion, $dependencia, "{$this->marca}.xlsx",
                trim(str_replace(base_path(), '', $ruta), '/'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', filesize($ruta), hash_file('sha256', $ruta)]
        );

        return [$carga, $ruta];
    }

    /** Subproceso con sesión de administrador; `fallarMaestro` sustituye la conexión por una cuyas consultas al maestro fallan. */
    private function subproceso(string $metodo, int $cargaId, bool $fallarMaestro = false): string
    {
        $script = $this->temporal('php');
        $falla = $fallarMaestro
            ? 'final class PdoConMaestroCaido extends \PDO { public function prepare(string $query, array $options = []): \PDOStatement|false { if (str_contains($query, "FROM participantes")) { throw new \PDOException("Conexión perdida (simulada)"); } return parent::prepare($query, $options); } }'
              . '$c = config("database"); $pdo = new PdoConMaestroCaido(sprintf("%s:host=%s;port=%s;dbname=%s;charset=%s", $c["driver"], $c["host"], $c["port"], $c["database"], $c["charset"]), $c["username"], $c["password"], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_EMULATE_PREPARES => false]);'
              . '(new \ReflectionProperty(\Nucleo\Database::class, "connection"))->setValue(null, $pdo);'
            : '';
        file_put_contents($script, "<?php\n"
            . 'error_reporting(E_ALL & ~E_DEPRECATED);'
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';'
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');'
            . 'if (getenv("DB_DATABASE") !== "snies_mvc_test") { exit(3); }'
            . $falla
            . '$_SERVER += ["REQUEST_URI" => "/", "HTTP_HOST" => "localhost", "REQUEST_METHOD" => "GET"];'
            . '$_SESSION = ["auth_user" => ["id" => ' . $this->admin() . ', "nombre" => "Prueba", "email" => "prueba@snies.local"], "_csrf_token" => "t"];'
            . '$_POST = ["_csrf_token" => "t"];'
            . "(new \\Controlador\\PrevalidacionController())->{$metodo}('{$cargaId}');");
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas);

        return implode("\n", $lineas);
    }

    private function prevalidacion(int $cargaId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM prevalidaciones WHERE carga_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$cargaId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($fila, 'Debió crearse la prevalidación real.');

        return $fila;
    }

    private function estadoCarga(int $cargaId): string
    {
        $stmt = $this->pdo->prepare('SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = ?');
        $stmt->execute([$cargaId]);

        return (string) $stmt->fetchColumn();
    }

    private function valorEnErrores(\PhpOffice\PhpSpreadsheet\Spreadsheet $wb, string $codigo): ?string
    {
        foreach ($wb->getSheetByName('Errores')->toArray() as $fila) {
            if (in_array($codigo, $fila, true)) {
                return $codigo;
            }
        }

        return null;
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }

    private function admin(): int
    {
        return (int) $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();
    }

    private function temporal(string $extension = 'xlsx'): string
    {
        $ruta = sys_get_temp_dir() . "/{$this->marca}_" . uniqid() . ".{$extension}";
        $this->archivos[] = $ruta;

        return $ruta;
    }
}
