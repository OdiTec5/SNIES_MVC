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
 * Prueba de INTEGRACIÓN real contra MariaDB del flujo HTTP COMPLETO
 * (`PrevalidacionController::ejecutar()`) para la incorporación de
 * participantes (sprint "Incorporación acumulativa de participantes al
 * maestro desde la plantilla oficial"). Complementa a
 * ParticipanteIncorporacionServiceTest.php (que prueba el servicio de
 * forma aislada): aquí se verifica que el PUNTO DE INTEGRACIÓN real
 * dentro del controlador se comporta correctamente — en particular, que
 * una carga con errores bloqueantes NUNCA incorpora participantes
 * (caso 6 del sprint), usando una plantilla DEMO (ver
 * ParticipanteIncorporacionDemoTemplate — NO es la plantilla oficial
 * «Participante», que todavía no tiene archivo real cargado).
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipanteIncorporacionFlujoTest
 *
 * `ejecutar()` siempre termina en `redirect()`/`exit()` — se ejecuta en
 * un subproceso PHP real, mismo patrón ya usado en
 * PlantillaVersionGestionTest.php.
 */
class ParticipanteIncorporacionFlujoTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    /** @var list<array{id_participante:string,num_documento:string}> Registrados por existeParticipante() en cuanto se encuentran, para limpiarlos en tearDown(). */
    private array $creadosParticipantes = [];

    private int $plantillaVersionId = 0;

    private int $periodoId = 0;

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

        $this->construirFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->archivosCreados as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        // El subproceso (ejecutar()) crea su propia fila en
        // `prevalidaciones` (y sus `prevalidacion_detalles` en cascada)
        // para cada carga — fk_prevalidaciones_carga es ON DELETE
        // RESTRICT, así que hay que borrarlas antes de poder borrar la
        // carga en el bucle de $this->creados de abajo.
        foreach ($this->creados as $fila) {
            if ($fila['tabla'] === 'cargas') {
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = :id')->execute(['id' => $fila['id']]);
            }
        }

        // Los participantes los inserta el SUBPROCESO (ver
        // ejecutarEnSubproceso()), no $this->pdo directamente, así que no
        // quedan en $this->creados — existeParticipante() los registra
        // aparte en cuanto los encuentra, para poder limpiarlos aquí.
        foreach ($this->creadosParticipantes as $clave) {
            $this->pdo->prepare(
                'DELETE FROM participantes WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento'
            )->execute($clave);
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    /**
     * 6. Una carga con errores bloqueantes (PRIMER_APELLIDO vacío, campo
     * obligatorio) NO incorpora participantes, aunque el resto de la
     * fila sea válida.
     */
    public function test_carga_con_errores_bloqueantes_no_incorpora_participantes(): void
    {
        $sufijo = $this->sufijo();
        $ruta = $this->generarXlsx([
            ['ID_PARTICIPANTE' => $sufijo, 'NUM_DOCUMENTO' => 'doc-' . $sufijo, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => ''],
        ]);
        $cargaId = $this->crearCarga($ruta);

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        self::assertFalse(
            $this->existeParticipante($sufijo, 'doc-' . $sufijo),
            'Una carga con errores bloqueantes no debe incorporar ningún participante.'
        );
    }

    /**
     * Caso positivo de control: una carga válida de la plantilla demo SÍ
     * incorpora el participante — confirma que el punto de integración
     * dentro de ejecutar() realmente funciona de extremo a extremo (no
     * solo en la capa de servicio aislada).
     */
    public function test_carga_valida_incorpora_el_participante_vía_el_flujo_real(): void
    {
        $sufijo = $this->sufijo();
        $ruta = $this->generarXlsx([
            ['ID_PARTICIPANTE' => $sufijo, 'NUM_DOCUMENTO' => 'doc-' . $sufijo, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);
        $cargaId = $this->crearCarga($ruta);

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        self::assertTrue($this->existeParticipante($sufijo, 'doc-' . $sufijo));

        $this->creadosParticipantes[] = ['id_participante' => $sufijo, 'num_documento' => 'doc-' . $sufijo];
    }

    // ===================== Helpers =====================

    private function sufijo(): string
    {
        return 'i' . bin2hex(random_bytes(3));
    }

    private function existeParticipante(string $idParticipante, string $numDocumento): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM participantes WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento'
        );
        $stmt->execute(['id_participante' => $idParticipante, 'num_documento' => $numDocumento]);

        $existe = $stmt->fetchColumn() !== false;

        if ($existe) {
            $this->creadosParticipantes[] = ['id_participante' => $idParticipante, 'num_documento' => $numDocumento];
        }

        return $existe;
    }

    /** @param list<array<string,string>> $filas */
    private function generarXlsx(array $filas): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('PARTICIPANTES_DEMO');
        $hoja->fromArray(['ID_PARTICIPANTE', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'PRIMER_APELLIDO'], null, 'A1');

        foreach ($filas as $i => $fila) {
            $hoja->fromArray(
                [$fila['ID_PARTICIPANTE'], $fila['NUM_DOCUMENTO'], $fila['PRIMER_NOMBRE'], $fila['PRIMER_APELLIDO']],
                null,
                'A' . ($i + 2)
            );
        }

        $ruta = storage_path('uploads') . '/phpunit_incorporacion_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    private function crearCarga(string $rutaArchivo): int
    {
        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        return $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->plantillaVersionId,
                'periodo_id' => $this->periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $this->institucionId,
                'dependencia_id' => $this->dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'demo-incorporacion.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaArchivo),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaArchivo),
                'hash' => hash_file('sha256', $rutaArchivo),
            ]
        );
    }

    /**
     * Ejecuta `(new PrevalidacionController())->ejecutar($cargaId)` en un
     * subproceso PHP real e independiente del proceso de PHPUnit — ver
     * docblock de PlantillaVersionGestionTest::ejecutarEnSubproceso()
     * para la justificación completa (redirect()/exit() real en el
     * camino de éxito).
     *
     * @return array{codigo:int,salida:string}
     */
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

    private function construirFixture(): void
    {
        $sufijo = bin2hex(random_bytes(3));

        $moduloId = $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)',
            ['nombre' => "Modulo Incorporacion Demo $sufijo", 'slug' => "modulo-incorporacion-demo-$sufijo"]
        );

        $this->institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $this->dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $this->periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($this->institucionId === 0 || $this->dependenciaId === 0 || $this->periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $plantillaId = $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            [
                'modulo_id' => $moduloId,
                'nombre' => "Plantilla Incorporacion Demo $sufijo",
                'slug' => 'participante-incorporacion-demo',
            ]
        );

        // archivo_path de la VERSIÓN (la plantilla oficial "vacía" como
        // modelo) no se usa para ejecutar(): esa lee el archivo propio de
        // la CARGA. Se deja un valor no inexistente a propósito, no
        // afecta esta prueba.
        $this->plantillaVersionId = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '1.0', 'demo.xlsx', 'storage/templates/no-aplica-demo-incorporacion.xlsx', 1)",
            ['plantilla_id' => $plantillaId]
        );
    }
}
