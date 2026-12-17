<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;
use Servicio\Participantes\BloqueoMaestroParticipantes;
use Servicio\Participantes\ImportacionMaestroBloqueada;
use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Participantes\MaestroParticipantesOcupado;
use Servicio\Participantes\ParticipanteImportService;
use Servicio\Participantes\ParticipanteIncorporacionService;
use Servicio\Prevalidacion\Excel\ExcelLimiteException;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;

/**
 * INC-PROD-002: incorporación de participantes nuevos al maestro desde la
 * plantilla oficial «Participante» (decisiones D1 a D7). Archivos .xlsx
 * generados desde la definición oficial, datos ficticios y base aislada
 * `snies_mvc_test`. Cada prueba usa documentos con una marca propia y los
 * borra al terminar.
 */
class IncProd002IncorporacionParticipantesTest extends TestCase
{
    use LibroOficialTrait;

    private const HOJA = 'PARTICIPANTE';

    private PDO $pdo;

    private string $m = '';

    /** @var list<array{0: string, 1: int}> */
    private array $creados = [];

    protected function setUp(): void
    {
        $this->pdo = Database::getConnection();

        if (getenv('DB_DATABASE') !== 'snies_mvc_test' || (glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('Requiere snies_mvc_test y los Excel oficiales en storage/templates.');
        }

        $this->m = 'Q' . strtoupper(bin2hex(random_bytes(3)));
    }

    protected function tearDown(): void
    {
        $this->borrarTemporales();

        if ($this->m === '') {
            return;
        }

        foreach (array_reverse($this->creados) as [$tabla, $id]) {
            if ($tabla === 'users') {
                $this->pdo->prepare('DELETE FROM usuario_rol WHERE user_id = ?')->execute([$id]);
            }

            if ($tabla === 'cargas') {
                $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id IN (SELECT id FROM prevalidaciones WHERE carga_id = ?)")->execute([$id]);
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = ?')->execute([$id]);
                $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'cargas' AND subject_id = ?")->execute([$id]);
            }

            $this->pdo->prepare("DELETE FROM {$tabla} WHERE id = ?")->execute([$id]);
        }

        $this->pdo->prepare('DELETE FROM participantes WHERE num_documento LIKE ? OR id_participante LIKE ?')->execute(["%{$this->m}%", "%{$this->m}%"]);
        $this->pdo->prepare("DELETE FROM actividad_log WHERE subject_type = 'participantes' AND subject_id NOT IN (SELECT id FROM participantes)")->execute();
        $this->pdo->prepare('DELETE FROM mensajes WHERE cuerpo LIKE ?')->execute(["%{$this->m}%"]);
    }

    /** Matriz principal: nuevos, existentes (nacional, web, manual), nombres distintos, varios ids, ceros y normalización. */
    public function test_matriz_de_identificacion_por_documento(): void
    {
        $m = $this->m;
        $this->sembrar("snies-{$m}1", "{$m}01", 'ANA', 'PEREZ');
        $this->sembrar("web-{$m}02", "{$m}02", 'LUIS', 'GOMEZ');
        $this->sembrar("MAN-{$m}3", "{$m}03", 'EVA', 'DIAZ');
        $this->sembrar("snies-{$m}4", "{$m}04", 'SOL', 'RUIZ');
        $this->sembrar("snies-{$m}5a", "{$m}05", 'JUAN', 'VEGA');
        $this->sembrar("snies-{$m}5b", "{$m}05", 'JUANA', 'VEGA');
        $this->sembrar("snies-{$m}6", "AB{$m}06", 'TEO', 'LARA');

        $resumen = $this->incorporar([
            ['0099' . $m, 'NOELIA', 'NUEVA'],          // 2 nueva, con ceros iniciales
            ["{$m}01", 'Ána', 'Pérez'],                 // 3 nacional existente (mayúsculas y tildes)
            ["{$m}02", 'LUIS', 'GOMEZ'],                // 4 web existente
            ["{$m}03", 'EVA', 'DIAZ'],                  // 5 manual existente
            ["{$m}04", 'SOFIA', 'RUIZ'],                // 6 existente con otro nombre
            ["{$m}05", 'JUANA', 'VEGA'],                // 7 documento con dos ids: coincide con uno
            [" ab{$m} 06 ", 'TEO', 'LARA'],             // 8 normalización (espacios y minúsculas)
            ['0099' . $m, 'NOELIA', 'NUEVA'],           // 9 repetido idéntico
            ["77{$m}", 'Marta', 'Sosa'],                // 10 nueva
        ]);

        self::assertSame(ParticipanteIncorporacionService::ESTADO_COMPLETADA, $resumen['estado']);
        self::assertSame(9, $resumen['filas_leidas']);
        self::assertSame(2, $resumen['nuevos']);
        self::assertSame(6, $resumen['ya_existentes']);
        self::assertSame([6], $resumen['discrepancias'], 'Solo la fila con un nombre que no coincide con ningún registro.');
        self::assertSame([], $resumen['conflictos']);
        self::assertSame(['0099' . $m => 'web-0099' . $m, "77{$m}" => "web-77{$m}"], $this->registrosNuevos());
        self::assertSame(['SOL'], $this->nombres("{$m}04"), 'El registro existente no se sobrescribe.');
        self::assertSame(2, $this->contar("{$m}05"), 'Los dos ids históricos se conservan.');
        self::assertSame(1, $this->contar("AB{$m}06"));
        $ids = $this->pdo->query("SELECT id FROM participantes WHERE id_participante IN ('web-0099{$m}', 'web-77{$m}') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([[(int) $ids[0], (int) $ids[1]]], $resumen['ids_insertados'], 'Tramo exacto de esta incorporación.');
    }

    public function test_reprocesar_el_mismo_archivo_no_duplica(): void
    {
        $filas = [["{$this->m}1", 'ANA', 'PEREZ'], ["{$this->m}2", 'LUIS', 'GOMEZ']];
        self::assertSame(2, $this->incorporar($filas)['nuevos']);
        $segunda = $this->incorporar($filas);

        self::assertSame([0, 2, []], [$segunda['nuevos'], $segunda['ya_existentes'], $segunda['discrepancias']]);
        self::assertSame(2, (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE num_documento LIKE ?', ["%{$this->m}%"]));
    }

    /** D3: un conflicto interno rechaza el archivo completo; no hay incorporación parcial. */
    public function test_conflicto_interno_rechaza_todo_el_archivo(): void
    {
        $resumen = $this->incorporar([
            ["{$this->m}1", 'ANA', 'PEREZ'],
            ["{$this->m}2", 'LUIS', 'GOMEZ'],
            [" {$this->m}2", 'LUISA', 'GOMEZ'],
        ]);

        self::assertSame(ParticipanteIncorporacionService::ESTADO_RECHAZADA, $resumen['estado']);
        self::assertSame(0, $resumen['nuevos']);
        self::assertSame([3, 4], $resumen['conflictos'][0]['filas']);
        self::assertSame([], $this->registrosNuevos());
    }

    /** El `web-` que se generaría ya existe con otro documento: rechazo sin escribir. */
    public function test_colision_del_identificador_generado(): void
    {
        $this->sembrar("web-{$this->m}9", "OTRO{$this->m}", 'ANA', 'PEREZ');
        $resumen = $this->incorporar([["{$this->m}1", 'LUZ', 'MAR'], ["{$this->m}9", 'EVA', 'DIAZ']]);

        self::assertSame(ParticipanteIncorporacionService::ESTADO_RECHAZADA, $resumen['estado']);
        self::assertSame([3], $resumen['conflictos'][0]['filas']);
        self::assertSame(0, $this->contar("{$this->m}1"));
    }

    /** Fallo dentro de la transacción: nada insertado y bloqueo liberado. */
    public function test_fallo_durante_la_transaccion_revierte_y_libera_el_bloqueo(): void
    {
        $modo = $this->pdo->query('SELECT @@sql_mode')->fetchColumn();
        $this->pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");

        try {
            $definicion = $this->definicion();
            $datos = [self::HOJA => [
                ['NUM_DOCUMENTO' => "{$this->m}1", 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'PEREZ'],
                ['NUM_DOCUMENTO' => "{$this->m}" . str_repeat('9', 40), 'PRIMER_NOMBRE' => 'EVA', 'PRIMER_APELLIDO' => 'DIAZ'],
            ]];
            $lanzo = false;

            try {
                (new ParticipanteIncorporacionService())->incorporar($datos, $definicion);
            } catch (\PDOException) {
                $lanzo = true;
            }

            self::assertTrue($lanzo);
            self::assertSame(0, $this->contar("{$this->m}1"));
            self::assertFalse($this->pdo->inTransaction());
            self::assertSame(1, (int) $this->valor('SELECT IS_FREE_LOCK(?)', [BloqueoMaestroParticipantes::NOMBRE]));
        } finally {
            $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote((string) $modo));
        }
    }

    /** Sin el bloqueo no se consulta ni se escribe nada. */
    public function test_sin_bloqueo_no_se_escribe(): void
    {
        $otra = $this->otraConexion();
        self::assertSame(1, (int) $otra->query("SELECT GET_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "', 0)")->fetchColumn());

        try {
            $ejecuto = false;

            try {
                BloqueoMaestroParticipantes::ejecutar($this->pdo, function () use (&$ejecuto) {
                    $ejecuto = true;
                }, 0);
                self::fail('Debió lanzar MaestroParticipantesOcupado.');
            } catch (MaestroParticipantesOcupado $e) {
                self::assertSame(BloqueoMaestroParticipantes::MENSAJE_OCUPADO, $e->getMessage());
            }

            self::assertFalse($ejecuto);
            self::assertFalse($this->pdo->inTransaction());
        } finally {
            $otra->query("SELECT RELEASE_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "')");
        }
    }

    /** Dos incorporaciones simultáneas del mismo archivo y un registro manual del mismo documento: un solo registro. */
    public function test_concurrencia_entre_incorporaciones_y_registro_manual(): void
    {
        $doc = "{$this->m}55";
        $codigo = '$def = ' . var_export($this->definicion(), true) . ';'
            . '$datos = ["' . self::HOJA . '" => [["NUM_DOCUMENTO" => "' . $doc . '", "PRIMER_NOMBRE" => "ANA", "PRIMER_APELLIDO" => "PEREZ"]]];'
            . 'usleep(random_int(0, 50000)); echo json_encode((new \Servicio\Participantes\ParticipanteIncorporacionService())->incorporar($datos, $def)["nuevos"]);';
        $manual = '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ["_csrf_token" => "t", "id_participante" => "web-' . $doc . '", "num_documento" => "' . $doc . '", "primer_nombre" => "ANA", "primer_apellido" => "PEREZ"];'
            . 'ob_start(); (new \Controlador\ParticipanteController())->store(); ob_end_clean(); echo "manual";';

        $procesos = [$this->lanzar($codigo), $this->lanzar($codigo), $this->lanzar($manual)];
        $salidas = array_map(fn ($p) => $this->esperar($p), $procesos);

        self::assertSame(1, $this->contar($doc), 'Salidas: ' . implode(' | ', $salidas));
        self::assertSame(1, (int) $this->valor('SELECT IS_FREE_LOCK(?)', [BloqueoMaestroParticipantes::NOMBRE]));
    }

    /** D4: la importación nacional se detiene si borraría registros locales o dejaría el maestro vacío. */
    public function test_importacion_nacional_protegida(): void
    {
        $this->sembrar("web-{$this->m}1", "{$this->m}1", 'ANA', 'PEREZ');
        $antes = (int) $this->valor('SELECT COUNT(*) FROM participantes', []);
        $archivo = $this->archivoNacional([["snies-{$this->m}N", "{$this->m}N", 'LUZ', 'MAR']]);

        try {
            (new ParticipanteImportService())->importar($archivo);
            self::fail('La importación debió detenerse.');
        } catch (ImportacionMaestroBloqueada $e) {
            self::assertStringContainsString('registro(s) locales', $e->getMessage());
        }

        self::assertSame($antes, (int) $this->valor('SELECT COUNT(*) FROM participantes', []));
        self::assertSame(1, $this->contar("{$this->m}1"));
        self::assertSame(0, $this->contar("{$this->m}N"));

        try {
            (new ParticipanteImportService())->importar($this->archivoNacional([]));
            self::fail('Un archivo sin participantes no debe vaciar el maestro.');
        } catch (ImportacionMaestroBloqueada $e) {
            self::assertStringContainsString('dejaría vacío', $e->getMessage());
        }

        // El script de consola: sin --confirmar solo simula; con --confirmar se detiene (código 2). Nunca escribe.
        [$codigo, $salida] = $this->script($archivo);
        self::assertSame(0, $codigo, $salida);
        self::assertStringContainsString('Simulación (no se escribió nada)', $salida);
        self::assertStringContainsString('locales: 1', $salida);
        [$codigo, $salida] = $this->script($archivo, '--confirmar');
        self::assertSame(2, $codigo, $salida);
        self::assertSame($antes, (int) $this->valor('SELECT COUNT(*) FROM participantes', []));
    }

    /**
     * Fase 2: un registro creado o editado a mano queda protegido aunque use el prefijo
     * nacional; un `web-` manual no puede colisionar en silencio con uno generado.
     */
    public function test_registros_manuales_protegidos_con_cualquier_prefijo(): void
    {
        $guardar = fn (array $post, string $metodo = 'store', string $id = '') => $this->ejecutarScript($this->cabecera()
            . '$_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ' . var_export(['_csrf_token' => 't'] + $post, true) . ';'
            . "ob_start(); (new \\Controlador\\ParticipanteController())->{$metodo}(" . ($id === '' ? '' : var_export($id, true)) . '); ob_end_clean();');
        $base = ['primer_nombre' => 'ANA', 'primer_apellido' => 'PEREZ'];

        $guardar(['id_participante' => "snies-{$this->m}M", 'num_documento' => "{$this->m}M"] + $base);
        self::assertSame(1, $this->contar("{$this->m}M"));
        self::assertSame(1, ParticipanteImportService::registrosLocales($this->pdo) - $this->localesAjenos());

        // Un registro nacional editado a mano también pasa a estar protegido.
        $this->sembrar("snies-{$this->m}E", "{$this->m}E", 'LUZ', 'MAR');
        $id = (string) $this->valor('SELECT id FROM participantes WHERE num_documento = ?', ["{$this->m}E"]);
        $guardar(['id_participante' => "snies-{$this->m}E", 'num_documento' => "{$this->m}E", 'primer_nombre' => 'LUZ', 'primer_apellido' => 'MARIN'], 'update', $id);
        self::assertSame(['MARIN'], $this->pdo->query("SELECT primer_apellido FROM participantes WHERE id = {$id}")->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(2, ParticipanteImportService::registrosLocales($this->pdo) - $this->localesAjenos());

        try {
            (new ParticipanteImportService())->importar($this->archivoNacional([["snies-{$this->m}N", "{$this->m}N", 'EVA', 'DIAZ']]));
            self::fail('La importación debió detenerse.');
        } catch (ImportacionMaestroBloqueada) {
        }

        // Un `web-` creado a mano con otro documento hace que la incorporación de ese documento se rechace (sin escribir).
        $guardar(['id_participante' => "web-{$this->m}W", 'num_documento' => "OTRO{$this->m}"] + $base);
        $resumen = $this->incorporar([["{$this->m}W", 'EVA', 'DIAZ']]);
        self::assertSame(ParticipanteIncorporacionService::ESTADO_RECHAZADA, $resumen['estado']);
        self::assertSame(0, $this->contar("{$this->m}W"));
    }

    /** Fase 4: simulación frente a un maestro de 147.437 registros, archivo parcial, incorrecto e incompleto. */
    public function test_simulacion_de_importacion_nacional(): void
    {
        if ((int) $this->valor('SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL', []) !== 0) {
            self::markTestSkipped('Requiere el maestro global vacío en snies_mvc_test.');
        }

        $valores = [];
        for ($i = 0; $i < 147437; $i++) {
            $valores[] = "(NULL, 'snies-{$this->m}-{$i}', '{$this->m}{$i}', 'A', 'B')";
            if (count($valores) === 1000 || $i === 147436) {
                $this->pdo->exec('INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido) VALUES ' . implode(',', $valores));
                $valores = [];
            }
        }

        // 100 participantes que ya están en el maestro: el reemplazo borraría 147.337.
        $cien = array_map(fn (int $i) => ["snies-{$this->m}-{$i}", "{$this->m}{$i}", 'A', 'B'], range(0, 99));
        $simulacion = (new ParticipanteImportService())->simular($this->archivoNacional($cien));
        self::assertSame(['actuales' => 147437, 'recibidos' => 100, 'se_conservarian' => 100, 'desaparecerian' => 147337, 'nuevos' => 0, 'locales' => 0, 'recibidos_sin_prefijo_nacional' => 0], array_slice($simulacion, 0, 7, true));
        [$codigo, $salida] = $this->script($this->archivoNacional($cien));
        self::assertSame(0, $codigo);
        self::assertStringContainsString('desaparecerian: 147337', $salida);
        self::assertSame(147437, (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL', []), 'La simulación no escribe.');

        // Estructura aparentemente válida, pero con identificadores que no son de la fuente nacional.
        $incorrecto = (new ParticipanteImportService())->simular($this->archivoNacional([['123', '456', 'A', 'B'], ['', '789', 'C', 'D']]));
        self::assertSame([1, 1, 147437], [$incorrecto['recibidos_sin_prefijo_nacional'], $incorrecto['filas_omitidas_identidad_vacia'], $incorrecto['desaparecerian']]);

        // Archivo incompleto (falta una columna obligatoria): detención con código 2, sin escribir.
        $libro = new Spreadsheet();
        $libro->getActiveSheet()->setTitle('UnoAUno_Participantes_1202_1')->fromArray(['ID_PARTICIPANTE', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE']);
        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);
        [$codigo, $salida] = $this->script($ruta, '--confirmar');
        self::assertSame(2, $codigo, $salida);
        self::assertSame(147437, (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL', []));
    }

    /** Fase 4: la importación espera al mismo bloqueo que la incorporación y el registro manual. */
    public function test_importacion_respeta_el_bloqueo(): void
    {
        $otra = $this->otraConexion();
        $otra->query("SELECT GET_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "', 0)");

        try {
            (new ParticipanteImportService())->importar($this->archivoNacional([["snies-{$this->m}N", "{$this->m}N", 'EVA', 'DIAZ']]));
            self::fail('Debió esperar el bloqueo y detenerse.');
        } catch (MaestroParticipantesOcupado) {
            self::assertSame(0, $this->contar("{$this->m}N"));
        } finally {
            $otra->query("SELECT RELEASE_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "')");
        }
    }

    /** Fase 3: si falla la bitácora, la incorporación se revierte por completo. */
    public function test_fallo_de_la_bitacora_revierte_la_incorporacion(): void
    {
        $definicion = $this->definicion();
        $datos = [self::HOJA => [['NUM_DOCUMENTO' => "{$this->m}1", 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'PEREZ']]];

        try {
            (new ParticipanteIncorporacionService())->incorporar($datos, $definicion, static function (): void {
                throw new \RuntimeException('bitácora no disponible (simulado)');
            });
            self::fail('Debió propagar el fallo.');
        } catch (\RuntimeException $e) {
            self::assertSame('bitácora no disponible (simulado)', $e->getMessage());
        }

        self::assertSame(0, $this->contar("{$this->m}1"));
        self::assertSame(1, (int) $this->valor('SELECT IS_FREE_LOCK(?)', [BloqueoMaestroParticipantes::NOMBRE]));
    }

    /** Fase 3: 9.373 participantes (el máximo) en el flujo real; ids exactos, descripción dentro de TEXT y reparto en partes. */
    public function test_trazabilidad_exacta_con_el_maximo_de_filas(): void
    {
        $personas = array_map(fn (int $i) => [$this->m . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'ANA', 'PEREZ'], range(1, 9373));
        $carga = $this->carga($personas);
        $this->subproceso('ejecutar', $carga);

        $prevalidacion = $this->prevalidacion($carga);
        self::assertSame(['COMPLETADA', 0, 9373], [$prevalidacion['estado'], (int) $prevalidacion['total_errores'], (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE num_documento LIKE ?', ["{$this->m}%"])]);
        $descripcion = (string) $this->valor("SELECT descripcion FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id = ? AND accion = 'participantes_incorporados'", [(int) $prevalidacion['id']]);
        self::assertLessThan(ParticipanteIncorporacionService::MAX_DESCRIPCION, strlen($descripcion));
        $tramos = json_decode($descripcion, true)['ids_insertados'];
        $ids = [];
        foreach ($tramos as [$desde, $hasta]) {
            array_push($ids, ...range($desde, $hasta));
        }
        $insertados = array_map('intval', $this->pdo->query("SELECT id FROM participantes WHERE num_documento LIKE '{$this->m}%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame($insertados, $ids, 'Los tramos registrados son exactamente los ids insertados.');

        // Peor caso: 9.374 ids no contiguos se reparten en partes que caben en la columna.
        $dispersos = array_map(static fn (int $i) => [$i * 3, $i * 3], range(1000000, 1009373));
        $partes = ParticipanteIncorporacionService::partesDeIds($dispersos);
        self::assertGreaterThan(1, count($partes));
        self::assertSame($dispersos, array_merge(...$partes));
        foreach ($partes as $parte) {
            self::assertLessThan(ParticipanteIncorporacionService::MAX_DESCRIPCION, strlen((string) json_encode(['parte' => 99, 'de' => 99, 'ids_insertados' => $parte])));
        }
    }

    /**
     * Fase 5: autenticación, permiso `prevalidacion.ejecutar`, acceso a la carga (módulo y
     * plantilla) e institución. Un operador de otra institución no incorpora; uno de la
     * misma sí (el módulo Participante es de acceso universal para su institución).
     */
    public function test_autorizacion_por_rol_e_institucion(): void
    {
        $operador = (int) $this->valor("SELECT id FROM roles WHERE slug = 'operador'", []);
        $autorizacion = new AuthorizationService();
        $otraInstitucion = $this->insertar('instituciones', ['codigo_snies' => $this->m, 'nombre' => "Institución {$this->m}"]);
        $propia = (int) $this->valor('SELECT id FROM instituciones ORDER BY id LIMIT 1', []);
        [$ajeno, $mismo] = array_map(function (int $institucion, string $sufijo) use ($operador): int {
            $id = $this->insertar('users', ['institucion_id' => $institucion, 'nombre' => "Operador {$sufijo}", 'email' => strtolower($this->m . $sufijo) . '@example.com', 'password' => password_hash('x', PASSWORD_DEFAULT)]);
            $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (?, ?)')->execute([$id, $operador]);

            return $id;
        }, [$otraInstitucion, $propia], ['a', 'm']);

        foreach ([$ajeno, $mismo] as $usuario) {
            self::assertTrue($autorizacion->hasPermission($usuario, 'prevalidacion.ejecutar'));
        }

        $carga = $this->carga([["{$this->m}01", 'ANA', 'PEREZ']]);
        self::assertStringContainsString('No tiene permiso para prevalidar esta carga.', $this->subproceso('ejecutar', $carga, $ajeno));
        self::assertSame(0, $this->contar("{$this->m}01"));

        $this->subproceso('ejecutar', $carga, $mismo);
        self::assertSame(1, $this->contar("{$this->m}01"));
        self::assertFalse($autorizacion->plantillaPermitidaPorModulo('participante', 'empresa'), 'Plantillas fuera de la lista cerrada del módulo siguen denegadas.');
    }

    /**
     * D5: máximo efectivo de 9.373 filas de datos en la plantilla Participante: el límite de
     * 150.000 celdas cuenta todas las hojas (PARTICIPANTE, 16 columnas, más encabezado; INFO, 4 × 2).
     */
    public function test_limite_de_filas(): void
    {
        $columnas = count($this->hojasDeDatos($this->definicion())[self::HOJA]['columns']);
        self::assertSame(16, $columnas);
        $info = 4 * 2;
        self::assertSame(9373, intdiv(ExcelReader::MAX_CELDAS - $info, $columnas) - 1);

        foreach ([9373 => true, 9374 => false] as $filas => $aceptado) {
            $libro = new Spreadsheet();
            $libro->getActiveSheet()->setTitle(self::HOJA)->fromArray(array_fill(0, $filas + 1, array_fill(0, $columnas, 'x')));
            $libro->createSheet()->setTitle('INFO')->fromArray(array_fill(0, 4, ['x', 'x']));
            $ruta = $this->temporal();
            (new Xlsx($libro))->save($ruta);

            try {
                (new ExcelReader())->comprobarLimites($ruta);
                self::assertTrue($aceptado, "{$filas} filas debieron rechazarse.");
            } catch (ExcelLimiteException) {
                self::assertFalse($aceptado, "{$filas} filas debieron aceptarse.");
            }
        }
    }

    /** Solo la plantilla Participante incorpora; «Actualizar documento participante» y las demás no. */
    public function test_alcance_exacto_de_la_incorporacion(): void
    {
        $con = [];

        foreach (self::catalogo() as $plantilla) {
            if (($this->definicionOficial($plantilla)['incorporar_participantes'] ?? false) === true) {
                $con[] = $plantilla['modulo'] . '|' . $plantilla['slug'];
            }
        }

        self::assertSame(['participante|participante'], $con);

        $definicion = $this->definicion();
        self::assertSame(ParticipanteIncorporacionService::IDENTIDAD_POR_DOCUMENTO, $definicion['identidad_participante']);
        self::assertSame(
            ['NUM_DOCUMENTO' => 'num_documento', 'PRIMER_NOMBRE' => 'primer_nombre', 'SEGUNDO_NOMBRE' => 'segundo_nombre', 'PRIMER_APELLIDO' => 'primer_apellido', 'SEGUNDO_APELLIDO' => 'segundo_apellido'],
            array_column(array_filter($this->hojasDeDatos($definicion)[self::HOJA]['columns'], static fn ($c) => isset($c['incorporar_participante'])), 'incorporar_participante', 'name')
        );

        $base = ['sheets' => [['name' => self::HOJA, 'columns' => array_map(static fn ($n) => ['name' => $n], ['NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'SEGUNDO_NOMBRE', 'PRIMER_APELLIDO', 'SEGUNDO_APELLIDO'])]]];
        foreach ([['participante', 'actualizar'], ['estudiantil', 'participante'], [null, 'participante'], ['participante', null]] as [$modulo, $slug]) {
            self::assertArrayNotHasKey('incorporar_participantes', ReglasNegocioDefinicion::aplicar($base, $modulo, $slug));
        }
    }

    /** Flujo real completo: resultado, advertencias, bitácora sin datos personales, mensaje, vista y consulta posterior. */
    public function test_flujo_real_incorpora_y_deja_trazabilidad(): void
    {
        $this->sembrar("snies-{$this->m}1", "{$this->m}01", 'ANA', 'PEREZ');
        $carga = $this->carga([["{$this->m}01", 'ANITA', 'PEREZ'], ["{$this->m}02", 'LUIS', 'GOMEZ']]);
        $this->subproceso('ejecutar', $carga);

        $prevalidacion = $this->prevalidacion($carga);
        self::assertSame(['COMPLETADA', 0, '1.2.4'], [$prevalidacion['estado'], (int) $prevalidacion['total_errores'], $prevalidacion['version_motor']]);
        self::assertGreaterThan(0, (int) $prevalidacion['total_advertencias'], 'Las advertencias no bloquean la incorporación.');
        self::assertSame(1, $this->contar("{$this->m}02"));

        $log = $this->fila("SELECT user_id, accion, descripcion, created_at FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id = ? AND accion LIKE 'participantes_%'", [(int) $prevalidacion['id']]);
        self::assertSame('participantes_incorporados', $log['accion']);
        self::assertSame($this->admin(), (int) $log['user_id']);
        $resumen = json_decode($log['descripcion'], true);
        self::assertSame(['carga_id' => $carga, 'procesados' => 2, 'nuevos' => 1, 'existentes_omitidos' => 1, 'incompletos_omitidos' => 0, 'discrepancias' => 1, 'filas_discrepancia' => [2], 'conflictos' => 0, 'filas_conflicto' => []], array_diff_key($resumen, ['ids_insertados' => 1]));
        self::assertStringNotContainsString('ANITA', $log['descripcion']);
        self::assertStringNotContainsString($this->m, $log['descripcion'], 'La bitácora no guarda documentos ni nombres.');
        self::assertSame([[(int) $this->valor('SELECT id FROM participantes WHERE num_documento = ?', ["{$this->m}02"]), (int) $this->valor('SELECT id FROM participantes WHERE num_documento = ?', ["{$this->m}02"])]], $resumen['ids_insertados'], 'Ids exactos.');

        $vista = $this->subproceso('verResultado', $carga);
        self::assertStringContainsString('Incorporación completada: 1 participante(s) nuevo(s)', $vista);
        self::assertStringContainsString('(filas 2)', $vista);

        $mensaje = (string) $this->valor("SELECT cuerpo FROM mensajes WHERE cuerpo LIKE ? ORDER BY id DESC LIMIT 1", ['%' . $this->m . '%']);
        self::assertStringContainsString('1 participante(s) nuevo(s) incorporado(s)', $mensaje);

        // Los demás módulos encuentran al participante incorporado (validación transversal y búsqueda).
        $consulta = new MaestroParticipantesConsulta((int) $this->valor('SELECT id FROM instituciones ORDER BY id LIMIT 1', []));
        self::assertTrue($consulta->existeDocumento("{$this->m}02"));
        $_GET['q'] = "{$this->m}02";
        self::assertStringContainsString("web-{$this->m}02", $this->subprocesoParticipantes('index'));
        self::assertStringContainsString("web-{$this->m}02", $this->subprocesoParticipantes('descargarMaestro'));
        unset($_GET['q']);

        // Reprocesar la misma carga no duplica.
        $this->subproceso('ejecutar', $carga);
        self::assertSame(1, $this->contar("{$this->m}02"));
        self::assertStringContainsString('El archivo no tenía participantes nuevos', $this->subproceso('verResultado', $carga));
    }

    /** Errores bloqueantes (dato obligatorio vacío): no se incorpora nada y la pantalla lo dice. */
    public function test_flujo_real_con_errores_no_incorpora(): void
    {
        $carga = $this->carga([["{$this->m}01", 'ANA', ''], ["{$this->m}02", 'LUIS', 'GOMEZ']]);
        $this->subproceso('ejecutar', $carga);

        self::assertGreaterThan(0, (int) $this->prevalidacion($carga)['total_errores']);
        self::assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE num_documento LIKE ?', ["%{$this->m}%"]));
        self::assertStringContainsString('No se incorporaron participantes al maestro porque el archivo tiene errores', $this->subproceso('verResultado', $carga));
    }

    /** Conflicto interno en el flujo real: rechazada, visible y trazada. */
    public function test_flujo_real_conflicto_rechazado(): void
    {
        $carga = $this->carga([["{$this->m}01", 'ANA', 'PEREZ'], ["{$this->m}01", 'ANAIS', 'PEREZ']]);
        $this->subproceso('ejecutar', $carga);

        self::assertSame(0, $this->contar("{$this->m}01"));
        self::assertStringContainsString('No se incorporó ningún participante: el archivo tiene 1 participante(s) con datos contradictorios (filas 2, 3)', $this->subproceso('verResultado', $carga));
        self::assertSame('participantes_incorporacion_rechazada', $this->valor("SELECT accion FROM actividad_log WHERE subject_type = 'prevalidaciones' AND subject_id = ? AND accion LIKE 'participantes_%'", [(int) $this->prevalidacion($carga)['id']]));
    }

    /** Maestro ocupado durante la prevalidación: incorporación fallida, visible y sin escrituras. */
    public function test_flujo_real_maestro_ocupado(): void
    {
        $carga = $this->carga([["{$this->m}01", 'ANA', 'PEREZ']]);
        $otra = $this->otraConexion();
        $otra->query("SELECT GET_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "', 0)");

        try {
            $this->subproceso('ejecutar', $carga);
        } finally {
            $otra->query("SELECT RELEASE_LOCK('" . BloqueoMaestroParticipantes::NOMBRE . "')");
        }

        self::assertSame(0, $this->contar("{$this->m}01"));
        self::assertSame('Prevalidada', $this->valor('SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = ?', [$carga]));
        self::assertStringContainsString('la incorporación al maestro de participantes falló', $this->subproceso('verResultado', $carga));
    }

    /**
     * D7: incorporan solo quienes pueden ejecutar la prevalidación de la carga:
     * administradores y operadores (permiso `prevalidacion.ejecutar`) de la misma
     * institución. El módulo Participante es universal para consultar, no para ejecutar.
     */
    public function test_usuario_no_autorizado(): void
    {
        $carga = $this->carga([["{$this->m}01", 'ANA', 'PEREZ']]);
        $usuario = $this->insertar('users', [
            'institucion_id' => $this->valor('SELECT id FROM instituciones ORDER BY id LIMIT 1', []),
            'nombre' => 'Prueba sin modulo', 'email' => strtolower($this->m) . '@example.com', 'password' => password_hash('x', PASSWORD_DEFAULT),
        ]);

        $autorizacion = new AuthorizationService();
        self::assertFalse($autorizacion->hasPermission($usuario, 'prevalidacion.ejecutar'));
        self::assertTrue($autorizacion->hasPermission($this->admin(), 'prevalidacion.ejecutar'));
        self::assertStringContainsString('No tiene permisos para acceder a este recurso.', $this->subproceso('ejecutar', $carga, $usuario));
        self::assertSame(0, $this->contar("{$this->m}01"));
        self::assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM prevalidaciones WHERE carga_id = ?', [$carga]));
    }

    // ===================== Apoyo =====================

    private function definicion(): array
    {
        foreach (self::catalogo() as $plantilla) {
            if ($plantilla['slug'] === 'participante' && $plantilla['modulo'] === 'participante') {
                return $this->definicionOficial($plantilla) + ['plantilla' => $plantilla];
            }
        }

        self::fail('La plantilla Participante no está en el catálogo de pruebas.');
    }

    /** @param list<array{0: string, 1: string, 2: string}> $personas [documento, primer nombre, primer apellido] */
    private function archivo(array $personas): string
    {
        $definicion = $this->definicion();
        $libro = $this->libroValido($definicion);
        $hoja = $this->hojasDeDatos($definicion)[self::HOJA];
        $libro[self::HOJA]['f'] = array_map(function (array $p) use ($hoja): array {
            $fila = $this->filaValida($hoja);
            [$fila['NUM_DOCUMENTO'], $fila['PRIMER_NOMBRE'], $fila['PRIMER_APELLIDO']] = $p;
            $fila['SEGUNDO_NOMBRE'] = $fila['SEGUNDO_APELLIDO'] = '';
            $fila['EMAIL_INSTITUCIONAL'] = $fila['DIRECCION_INSTITUCIONAL'] = '';

            return $fila;
        }, $personas);

        return $this->escribir($libro);
    }

    /** Recorrido real: lectura del .xlsx, prevalidación sin errores e incorporación. */
    private function incorporar(array $personas): array
    {
        $definicion = $this->definicion();
        $ruta = $this->archivo($personas);
        self::assertSame([], array_values(array_filter($this->claves($this->prevalidarRuta($ruta, $definicion)), static fn ($c) => !str_starts_with($c, 'ADV_'))), 'El archivo de prueba debe prevalidarse sin errores.');

        return (new ParticipanteIncorporacionService())->incorporar((new ExcelToDataAdapter())->adapt((new ExcelReader())->read($ruta), $definicion), $definicion);
    }

    private function archivoNacional(array $filas): string
    {
        $libro = new Spreadsheet();
        $libro->getActiveSheet()->setTitle('UnoAUno_Participantes_1202_1')->fromArray(['ID_PARTICIPANTE', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'SEGUNDO_NOMBRE', 'PRIMER_APELLIDO', 'SEGUNDO_APELLIDO']);

        foreach ($filas as $i => [$id, $doc, $nombre, $apellido]) {
            $libro->getActiveSheet()->fromArray([$id, $doc, $nombre, null, $apellido, null], null, 'A' . ($i + 2));
        }

        $ruta = $this->temporal();
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    private function sembrar(string $id, string $doc, string $nombre, string $apellido): void
    {
        $this->pdo->prepare('INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido) VALUES (NULL, ?, ?, ?, ?)')
            ->execute([$id, $doc, $nombre, $apellido]);
    }

    /** @return array<string, string> documento => id de los registros `web-` creados en esta prueba */
    private function registrosNuevos(): array
    {
        $stmt = $this->pdo->prepare("SELECT num_documento, id_participante FROM participantes WHERE id_participante LIKE 'web-%' AND num_documento LIKE ? AND id_participante NOT LIKE ? ORDER BY id");
        $stmt->execute(["%{$this->m}%", "web-{$this->m}02"]);

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function contar(string $doc): int
    {
        return (int) $this->valor('SELECT COUNT(*) FROM participantes WHERE num_documento = ?', [$doc]);
    }

    /** @return list<string> */
    private function nombres(string $doc): array
    {
        $stmt = $this->pdo->prepare('SELECT primer_nombre FROM participantes WHERE num_documento = ?');
        $stmt->execute([$doc]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function valor(string $sql, array $parametros): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametros);

        return $stmt->fetchColumn();
    }

    private function fila(string $sql, array $parametros): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parametros);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($fila);

        return $fila;
    }

    /** @return array{0: int, 1: string} código de salida y salida del script de importación */
    private function script(string $archivo, string ...$opciones): array
    {
        $comando = array_map('escapeshellarg', [PHP_BINARY, base_path('scripts/importar_participantes.php'), $archivo, ...$opciones]);
        exec(implode(' ', $comando) . ' 2>&1', $salida, $codigo);

        return [$codigo, implode("\n", $salida)];
    }

    /** Registros locales que no crea esta prueba (otras pruebas del entorno). */
    private function localesAjenos(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM participantes p WHERE p.institucion_id IS NULL AND p.num_documento NOT LIKE ? AND p.id_participante NOT LIKE ?
             AND (p.id_participante NOT LIKE 'snies-%' OR EXISTS (SELECT 1 FROM actividad_log a WHERE a.subject_type = 'participantes' AND a.subject_id = p.id AND a.accion IN ('participante_creado', 'participante_actualizado')))"
        );
        $stmt->execute(["%{$this->m}%", "%{$this->m}%"]);

        return (int) $stmt->fetchColumn();
    }

    private function otraConexion(): PDO
    {
        $c = config('database');

        return new PDO(sprintf('%s:host=%s;port=%s;dbname=%s;charset=%s', $c['driver'], $c['host'], $c['port'], $c['database'], $c['charset']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function insertar(string $tabla, array $datos): int
    {
        $this->pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $tabla, implode(', ', array_keys($datos)), implode(', ', array_fill(0, count($datos), '?'))))->execute(array_values($datos));
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = [$tabla, $id];

        return $id;
    }

    private function admin(): int
    {
        return (int) $this->valor("SELECT id FROM users WHERE email = 'admin@snies.local'", []);
    }

    private function prevalidacion(int $carga): array
    {
        return $this->fila('SELECT * FROM prevalidaciones WHERE carga_id = ? ORDER BY id DESC LIMIT 1', [$carga]);
    }

    /** Carga real de la plantilla Participante del catálogo (versión temporal con el Excel oficial local). */
    private function carga(array $personas): int
    {
        $plantilla = $this->definicion()['plantilla'];
        $periodo = $this->fila('SELECT id FROM periodos WHERE activo = 1 ORDER BY anio, semestre, id LIMIT 1', []);
        $ruta = storage_path('uploads') . "/phpunit_incprod002_{$this->m}_" . uniqid() . '.xlsx';
        copy($this->archivo($personas), $ruta);
        $this->temporales[] = $ruta;
        $version = $this->insertar('plantilla_versiones', ['plantilla_id' => $plantilla['id'], 'version' => 'p2-' . $this->m . '-' . count($this->creados), 'archivo_path' => $plantilla['archivo'], 'activa' => 0]);

        return $this->insertar('cargas', [
            'plantilla_version_id' => $version,
            'periodo_id' => $periodo['id'],
            'user_id' => $this->admin(),
            'institucion_id' => $this->valor('SELECT id FROM instituciones ORDER BY id LIMIT 1', []),
            'dependencia_id' => $this->valor('SELECT id FROM dependencias ORDER BY id LIMIT 1', []),
            'estado_id' => $this->valor("SELECT id FROM estados WHERE nombre = 'Pendiente'", []),
            'nombre_archivo_original' => "participante_{$this->m}.xlsx",
            'archivo_path' => 'storage/uploads/' . basename($ruta),
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'tamano_bytes' => filesize($ruta),
            'hash' => hash_file('sha256', $ruta),
        ]);
    }

    private function cabecera(?int $usuario = null): string
    {
        $usuario ??= $this->admin();

        return "<?php\n"
            . 'error_reporting(E_ALL & ~E_DEPRECATED);'
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';'
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');'
            . 'if (getenv("DB_DATABASE") !== "snies_mvc_test") { exit(3); }'
            . '$_SERVER += ["REQUEST_URI" => "/", "HTTP_HOST" => "localhost", "REQUEST_METHOD" => "GET"];'
            . '$_SESSION = ["auth_user" => ["id" => ' . $usuario . ', "nombre" => "Prueba", "email" => "prueba@snies.local"], "_csrf_token" => "t"];'
            . '$_POST = ["_csrf_token" => "t"];';
    }

    private function subproceso(string $metodo, int $carga, ?int $usuario = null): string
    {
        return $this->ejecutarScript($this->cabecera($usuario) . "(new \\Controlador\\PrevalidacionController())->{$metodo}('{$carga}');");
    }

    private function subprocesoParticipantes(string $metodo): string
    {
        return $this->ejecutarScript($this->cabecera() . '$_GET = ' . var_export($_GET, true) . ";(new \\Controlador\\ParticipanteController())->{$metodo}();");
    }

    private function ejecutarScript(string $codigo): string
    {
        $script = $this->temporal('php');
        file_put_contents($script, $codigo);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lineas);

        return (string) preg_replace('/\s+/', ' ', implode("\n", $lineas));
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function lanzar(string $codigo): array
    {
        $script = $this->temporal('php');
        file_put_contents($script, $this->cabecera() . $codigo);
        $proceso = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias);

        return [$proceso, $tuberias];
    }

    private function esperar(array $lanzado): string
    {
        [$proceso, $tuberias] = $lanzado;
        $salida = stream_get_contents($tuberias[1]) . stream_get_contents($tuberias[2]);
        proc_close($proceso);

        return trim($salida);
    }
}
