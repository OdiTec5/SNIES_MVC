<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\PrevalidationResultService;

/**
 * INC-001 — plantilla 2629 (Proyectos de investigación) por el recorrido
 * REAL: `ejecutar()` en un subproceso, BD aislada, vista y anotador; y
 * publicación de versiones. El Excel oficial es el equivalente local, no el
 * archivo exacto de producción.
 *
 * BD aislada: versiones inactivas, cargas y un módulo desechables, borrados
 * en tearDown. Archivos y scripts en el directorio temporal.
 */
class ProyectosInvestigacionInc001Test extends TestCase
{
    use LibroOficialTrait;
    use TablaReferenciaDePruebaTrait;

    /** Sprint 6.1: advertencias de la última ejecución real del controlador. */
    private int $advertenciasUltimaEjecucion = 0;

    private \PDO $pdo;

    private string $marca;

    /** @var list<int> */
    private array $cargas = [];

    /** @var list<int> */
    private array $versiones = [];

    private ?int $moduloId = null;

    protected function setUp(): void
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        self::catalogo();
        $this->pdo = Database::getConnection();

        if ($this->pdo->query('SELECT DATABASE()')->fetchColumn() !== 'snies_mvc_test') {
            self::markTestSkipped('Solo se ejecuta contra la base aislada snies_mvc_test.');
        }

        $this->marca = 'phpunit_inc001_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();

        if (!isset($this->pdo)) {
            return;
        }

        foreach ($this->cargas as $id) {
            foreach ($this->pdo->query("SELECT id FROM prevalidaciones WHERE carga_id = {$id}")->fetchAll(\PDO::FETCH_COLUMN) as $p) {
                $this->pdo->exec("DELETE FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id = {$p}");
                $this->pdo->exec("DELETE FROM prevalidaciones WHERE id = {$p}");
            }

            $this->pdo->exec("DELETE FROM actividad_log WHERE subject_type = 'cargas' AND subject_id = {$id}");
            $this->pdo->exec("DELETE FROM cargas WHERE id = {$id}");
        }

        $this->pdo->prepare('DELETE FROM mensajes WHERE remitente_id IS NULL AND cuerpo LIKE ?')->execute(['%' . $this->marca . '%']);

        foreach ($this->versiones as $id) {
            $this->pdo->exec("DELETE FROM actividad_log WHERE subject_type = 'plantilla_versiones' AND subject_id = {$id}");
            $this->pdo->exec("DELETE FROM plantilla_versiones WHERE id = {$id}");
        }

        if ($this->moduloId !== null) {
            $this->pdo->exec("DELETE FROM plantillas WHERE modulo_id = {$this->moduloId}");
            $this->pdo->exec("DELETE FROM modulos WHERE id = {$this->moduloId}");
        }
    }

    private function relativa(string $ruta): string
    {
        return str_repeat('../', count(explode('/', trim(base_path(), '/')))) . ltrim((string) realpath($ruta), '/');
    }

    private function version(int $plantillaId, ?string $archivo, int $n = 1): int
    {
        $this->pdo->prepare('INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa) VALUES (?, ?, ?, ?, 0)')
            ->execute([$plantillaId, "i{$n}-" . substr($this->marca, -8), $this->marca . '.xlsx', $archivo]);

        return $this->versiones[] = (int) $this->pdo->lastInsertId();
    }

    private function carga(int $versionId, string $ruta): int
    {
        $uno = fn (string $sql) => $this->pdo->query($sql)->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO cargas (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id,
                nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash) VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $versionId, $uno('SELECT id FROM periodos WHERE anio = 2026 AND semestre = 1'), $this->admin(),
            $uno('SELECT id FROM instituciones ORDER BY id LIMIT 1'), $uno('SELECT id FROM dependencias ORDER BY id LIMIT 1'),
            $uno("SELECT id FROM estados WHERE nombre = 'Pendiente'"), $this->marca . '.xlsx', $this->relativa($ruta),
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', filesize($ruta), hash_file('sha256', $ruta),
        ]);

        return $this->cargas[] = (int) $this->pdo->lastInsertId();
    }

    private function admin(): int
    {
        return (int) $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();
    }

    /** @return array{salida: string, http: int} */
    private function subproceso(string $controlador, string $metodo, int $id, array $post = []): array
    {
        $script = $this->temporal('php');
        file_put_contents($script, "<?php\n"
            . 'error_reporting(E_ALL & ~E_DEPRECATED);'
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';'
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');'
            . 'if (getenv("DB_DATABASE") !== "snies_mvc_test") { exit(3); }'
            . '$_SERVER += ["REQUEST_URI" => "/", "HTTP_HOST" => "localhost", "REQUEST_METHOD" => "GET"];'
            . '$_SESSION = ["auth_user" => ["id" => ' . $this->admin() . ', "nombre" => "Prueba", "email" => "prueba@snies.local"], "_csrf_token" => "t"];'
            . '$_POST = ' . var_export($post + ['_csrf_token' => 't'], true) . ';'
            . 'register_shutdown_function(static function () { echo "[[HTTP=" . (int) http_response_code() . "]]"; });'
            . "(new \\Controlador\\{$controlador}())->{$metodo}('{$id}');");
        // INC-003-A: los documentos del archivo están en el maestro (participantes globales de prueba).
        // INC-004-A: y la tabla de referencia CINE está registrada (2629 declara ID_CINE_CAMPO_DETALLADO).
        try {
            if ($metodo === 'ejecutar') {
                $this->registrarTablaCine();
                $stmt = $this->pdo->prepare('SELECT archivo_path FROM cargas WHERE id = ?');
                $stmt->execute([$id]);
                $this->sembrarMaestroDesdeArchivo(base_path((string) $stmt->fetchColumn()));
            }

            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas);
        } finally {
            $this->limpiarMaestroDePrueba();
            $this->eliminarTablasDePrueba();
        }
        $salida = implode("\n", $lineas);
        self::assertSame(1, preg_match('/\[\[HTTP=(\d+)\]\]/', $salida, $m), $salida);

        return ['salida' => str_replace($m[0], '', $salida), 'http' => (int) $m[1]];
    }

    private function ultimaPrevalidacion(int $cargaId): array|false
    {
        return $this->pdo->query("SELECT id, estado, total_errores FROM prevalidaciones WHERE carga_id = {$cargaId} ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    }

    private function estado(int $cargaId): string
    {
        return (string) $this->pdo->query("SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = {$cargaId}")->fetchColumn();
    }

    /** @return list<string> */
    private function ejecutarYLeer(array $libro, int $versionId): array
    {
        $carga = $this->carga($versionId, $this->escribir($libro));
        $this->subproceso('PrevalidacionController', 'ejecutar', $carga);
        $p = $this->ultimaPrevalidacion($carga);
        self::assertNotFalse($p);
        self::assertSame('COMPLETADA', $p['estado']);
        $detalles = (new PrevalidationResultService())->detalles((int) $p['id']);
        // Sprint 6.1: las advertencias se cuentan aparte y no cambian el estado.
        $advertencias = array_values(array_filter($detalles, static fn ($d) => $d['tipo'] === 'advertencia'));
        $claves = array_map(
            static fn ($d) => "{$d['codigo']}|{$d['hoja']}|" . ($d['fila'] ?? '-') . '|' . ($d['columna'] ?? '-'),
            array_values(array_filter($detalles, static fn ($d) => $d['tipo'] === 'error'))
        );
        self::assertSame(count($claves), (int) $p['total_errores']);
        self::assertSame(count($advertencias), (int) $this->pdo->query("SELECT total_advertencias FROM prevalidaciones WHERE id = {$p['id']}")->fetchColumn());
        self::assertSame($advertencias === [] ? [] : ['ADV_PERIODO_ABIERTO_HECAA'], array_values(array_unique(array_column($advertencias, 'codigo'))));
        $this->advertenciasUltimaEjecucion = count($advertencias);
        self::assertSame($claves === [] ? 'Prevalidada' : 'Con errores', $this->estado($carga));
        sort($claves);

        return $claves;
    }

    public function test_diez_hojas_e_info_por_el_controlador_real(): void
    {
        $p = self::catalogo()[2629];
        $def = $this->definicionOficial($p);
        $version = $this->version(2629, $p['archivo']);
        $base = $this->libroValido($def);
        $hojas = $this->hojasDeDatos($def);
        self::assertCount(10, $hojas);

        self::assertSame([], $this->ejecutarYLeer($base, $version), 'Una definición válida no rechaza sus hojas.');
        self::assertSame(8, $this->advertenciasUltimaEjecucion, 'Sprint 6.1: cero errores y 8 advertencias (hojas del piloto): Prevalidada.');

        $obligatoria = static fn (array $h) => array_values(array_filter($h['columns'], static fn ($c) => ($c['required'] ?? false) && !($c['unique_within_sheet'] ?? false)))[0]['name'];
        $todas = $base;
        $esperadas = [];

        foreach ($hojas as $nombre => $hoja) {
            $libro = $base;
            $libro[$nombre]['f'][0][$obligatoria($hoja)] = '';
            $clave = "COMPLETENESS_REQUIRED_EMPTY|{$nombre}|2|{$obligatoria($hoja)}";
            self::assertSame([$clave], $this->ejecutarYLeer($libro, $version), $nombre);
            $todas[$nombre]['f'][0][$obligatoria($hoja)] = '';
            $esperadas[] = $clave;
        }

        sort($esperadas);
        self::assertSame($esperadas, $this->ejecutarYLeer($todas, $version), 'Errores simultáneos en las diez hojas.');

        $ultima = (string) array_key_last($hojas);
        $libro = $base;
        unset($libro[$ultima]);
        self::assertSame(["STRUCTURE_MISSING_SHEET|{$ultima}|-|-"], $this->ejecutarYLeer($libro, $version));

        $libro = $base;
        $libro['PROY_INVEST_CENTRO']['h'] = array_values(array_diff($libro['PROY_INVEST_CENTRO']['h'], ['AÑO']));
        self::assertSame(['STRUCTURE_MISSING_COLUMN|PROY_INVEST_CENTRO|-|AÑO'], $this->ejecutarYLeer($libro, $version));

        $libro = $base;
        unset($libro['INFO']);
        self::assertSame(['STRUCTURE_MISSING_SHEET|INFO|-|-'], $this->ejecutarYLeer($libro, $version));

        self::assertCount(10, $this->ejecutarYLeer(['INFO' => $base['INFO']], $version), 'Solo INFO nunca queda prevalidado.');

        // Anotado a partir de los detalles persistidos: resalta en las diez hojas y conserva INFO.
        $ruta = $this->escribir($todas);
        $carga = $this->carga($version, $ruta);
        $this->subproceso('PrevalidacionController', 'ejecutar', $carga);
        $detalles = (new PrevalidationResultService())->detalles((int) $this->ultimaPrevalidacion($carga)['id']);
        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $detalles, $anotado);
        $wb = IOFactory::load($anotado);
        self::assertSame([...array_keys($base), 'Errores'], $wb->getSheetNames());

        foreach ($detalles as $d) {
            if ($d['tipo'] === 'advertencia') {
                // Sprint 6.1: advertencia general de hoja, sin coordenadas inventadas.
                self::assertSame([null, null], [$d['fila'], $d['celda']]);
                continue;
            }

            self::assertNotNull($d['celda']);
            self::assertSame(Fill::FILL_SOLID, $wb->getSheetByName($d['hoja'])->getStyle($d['celda'])->getFill()->getFillType(), $d['hoja']);
        }

        self::assertSame(
            count($detalles),
            count(array_filter(array_slice($wb->getSheetByName('Errores')->toArray(null, false, false, false), 1), static fn ($f) => $f[0] !== null)),
            'Errores y advertencias en la única hoja Errores.'
        );

        self::assertSame('123', (string) $wb->getSheetByName('INFO')->getCell('B4')->getValue());

        $vista = $this->subproceso('PrevalidacionController', 'verResultado', $carga)['salida'];

        foreach (array_keys($hojas) as $nombre) {
            self::assertStringContainsString("<td>{$nombre}</td>", $vista);
        }
    }

    public function test_definicion_oficial_invalida_detiene_sin_mensaje_enganoso_ni_resultado_satisfactorio(): void
    {
        $p = self::catalogo()[2629];
        $base = $this->libroValido($this->definicionOficial($p));
        $alterado = function (callable $alterar) use ($p): string {
            $wb = IOFactory::load(base_path($p['archivo']));
            $alterar($wb);
            $ruta = $this->temporal();
            (new Xlsx($wb))->save($ruta);

            return $this->relativa($ruta);
        };
        $corrupto = $this->temporal();
        file_put_contents($corrupto, random_bytes(2000));
        $casos = [
            'identidad de otra plantilla' => self::catalogo()[2625]['archivo'],
            'fila 1 en blanco' => $alterado(static function ($wb): void {
                foreach ($wb->getAllSheets() as $s) {
                    if ($s->getTitle() !== 'INFO') {
                        $s->insertNewRowBefore(1, 1);
                    }
                }
            }),
            'solo INFO' => $alterado(static function ($wb): void {
                foreach ($wb->getSheetNames() as $n) {
                    if ($n !== 'INFO') {
                        $wb->removeSheetByIndex($wb->getIndex($wb->getSheetByName($n)));
                    }
                }
            }),
            'sin INFO' => $alterado(static fn ($wb) => $wb->removeSheetByIndex($wb->getIndex($wb->getSheetByName('INFO')))),
            'inexistente' => 'storage/templates/no_existe_inc001.xlsx',
            'corrupto' => $this->relativa($corrupto),
        ];
        $n = 0;

        foreach ($casos as $caso => $archivo) {
            $carga = $this->carga($this->version(2629, $archivo, ++$n), $this->escribir($base));
            $r = $this->subproceso('PrevalidacionController', 'ejecutar', $carga);

            self::assertSame(422, $r['http'], $caso);
            self::assertStringContainsString('la configuración de la plantilla oficial presenta inconsistencias', $r['salida'], $caso);
            self::assertStringNotContainsString('Elimine esta hoja', $r['salida'], $caso);
            self::assertStringNotContainsString('storage', $r['salida'], 'No expone rutas.');
            self::assertFalse($this->ultimaPrevalidacion($carga), $caso);
            self::assertSame('Pendiente', $this->estado($carga), $caso);
        }
    }

    /** Documenta el estado cuando el oficial deja de ser válido después de una prevalidación correcta. */
    public function test_ejecucion_fallida_posterior_no_crea_un_nuevo_resultado(): void
    {
        $p = self::catalogo()[2629];
        $version = $this->version(2629, $p['archivo']);
        $carga = $this->carga($version, $this->escribir($this->libroValido($this->definicionOficial($p))));
        $this->subproceso('PrevalidacionController', 'ejecutar', $carga);
        $primera = $this->ultimaPrevalidacion($carga);
        $this->pdo->prepare('UPDATE plantilla_versiones SET archivo_path = ? WHERE id = ?')->execute([self::catalogo()[2625]['archivo'], $version]);

        self::assertSame(422, $this->subproceso('PrevalidacionController', 'ejecutar', $carga)['http']);
        self::assertSame($primera, $this->ultimaPrevalidacion($carga), 'No hay resultado nuevo: el visible es el anterior.');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM actividad_log WHERE accion = 'prevalidacion_definicion_invalida' AND subject_id = {$carga}")->fetchColumn());
    }

    public function test_publicar_una_version_exige_el_archivo_de_esa_plantilla(): void
    {
        $this->pdo->prepare('INSERT INTO modulos (nombre, slug, activo) VALUES (?, ?, 1)')->execute([$this->marca, $this->marca]);
        $this->moduloId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (?, ?, ?, 1)')->execute([$this->moduloId, 'Proyectos de investigación', $this->marca]);
        $plantilla = (int) $this->pdo->lastInsertId();
        $buena = $this->version($plantilla, self::catalogo()[2629]['archivo'], 1);
        $ajena = $this->version($plantilla, self::catalogo()[2625]['archivo'], 2);
        $activa = fn (int $id) => (int) $this->pdo->query("SELECT activa FROM plantilla_versiones WHERE id = {$id}")->fetchColumn();

        $r = $this->subproceso('PlantillaVersionController', 'toggleActivo', $ajena);
        self::assertSame(0, $activa($ajena));
        self::assertStringContainsString('Centros de investigación', $r['salida']);

        $this->subproceso('PlantillaVersionController', 'update', $ajena, ['activa' => '1', 'fecha_publicacion' => '', 'notas' => '']);
        self::assertSame(0, $activa($ajena));

        $this->subproceso('PlantillaVersionController', 'toggleActivo', $buena);
        self::assertSame(1, $activa($buena));
        $this->subproceso('PlantillaVersionController', 'toggleActivo', $buena);
        self::assertSame(0, $activa($buena), 'Desactivar sigue permitido.');
        $this->subproceso('PlantillaVersionController', 'update', $buena, ['activa' => '1', 'fecha_publicacion' => '', 'notas' => '']);
        self::assertSame(1, $activa($buena));
    }

    /** INC-001, 5.4. */
    public function test_descargas_sucesivas_conservan_una_unica_hoja_errores(): void
    {
        $p = self::catalogo()[2629];
        $def = $this->definicionOficial($p);
        $libro = $this->libroValido($def);
        $libro['PROY_INVEST_CENTRO']['f'][0]['CODIGO_PROYECTO'] = '';
        $ruta = $this->escribir($libro);

        for ($i = 0; $i < 2; $i++) {
            $anotado = $this->temporal();
            (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($this->prevalidarRuta($ruta, $def)), $anotado);
            $ruta = $anotado;
        }

        self::assertSame([...array_keys($libro), 'Errores'], IOFactory::load($ruta)->getSheetNames());
        self::assertSame(['COMPLETENESS_REQUIRED_EMPTY|PROY_INVEST_CENTRO|2|CODIGO_PROYECTO'], $this->claves($this->prevalidarRuta($ruta, $def)));
    }
}
