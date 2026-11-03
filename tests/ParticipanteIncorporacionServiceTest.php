<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Participantes\ParticipanteIncorporacionService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB de
 * `ParticipanteIncorporacionService` (sprint "Incorporación acumulativa
 * de participantes al maestro desde la plantilla oficial"). Opera
 * directamente sobre la capa de servicio con definiciones y datos
 * sintéticos — exactamente el mismo nivel que ya usan
 * ParticipantesValidatorTest/ParticipanteDatosValidatorTest para probar
 * mecanismos declarativos sin depender de un archivo Excel real. No
 * requiere que exista la plantilla oficial "Participante" subida (no
 * existe todavía — ver informe del sprint): el servicio es agnóstico de
 * slug/plantilla, solo lee `incorporar_participantes`/
 * `incorporar_participante` de la definición que se le pase.
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipanteIncorporacionServiceTest
 */
class ParticipanteIncorporacionServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{id_participante:string,num_documento:string}> */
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

        foreach ($this->creados as $clave) {
            $this->pdo->prepare(
                'DELETE FROM participantes WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento'
            )->execute($clave);
        }
    }

    /** 1. Incorporación inicial: participantes nuevos se incorporan una sola vez y son consultables. */
    public function test_incorporacion_inicial_de_participantes_nuevos(): void
    {
        $sufijo = $this->sufijo();
        $filaA = $this->fila($sufijo . '-A', 'doc-' . $sufijo . '-A', 'JUAN', 'PEREZ');
        $filaB = $this->fila($sufijo . '-B', 'doc-' . $sufijo . '-B', 'MARIA', 'GOMEZ');

        $resumen = $this->incorporar([$filaA, $filaB]);

        self::assertTrue($resumen['aplica']);
        self::assertSame(2, $resumen['nuevos']);
        self::assertSame(0, $resumen['ya_existentes']);
        self::assertSame([], $resumen['conflictos']);
        self::assertTrue($this->existe($sufijo . '-A', 'doc-' . $sufijo . '-A'));
        self::assertTrue($this->existe($sufijo . '-B', 'doc-' . $sufijo . '-B'));
    }

    /** 2. Incorporación acumulativa: los participantes previos se conservan y los nuevos se agregan. */
    public function test_incorporacion_acumulativa_conserva_previos_y_agrega_nuevos(): void
    {
        $sufijo = $this->sufijo();
        $previo = $this->fila($sufijo . '-PREVIO', 'doc-' . $sufijo . '-PREVIO', 'ANA', 'LOPEZ');
        $this->incorporar([$previo]);

        $nuevo = $this->fila($sufijo . '-NUEVO', 'doc-' . $sufijo . '-NUEVO', 'CARLOS', 'DIAZ');
        $resumen = $this->incorporar([$nuevo]);

        self::assertSame(1, $resumen['nuevos']);
        self::assertTrue($this->existe($sufijo . '-PREVIO', 'doc-' . $sufijo . '-PREVIO'), 'El participante previo debe conservarse.');
        self::assertTrue($this->existe($sufijo . '-NUEVO', 'doc-' . $sufijo . '-NUEVO'));
    }

    /** 3. Participante ya existente: no se duplica ni se sobrescriben sus datos. */
    public function test_participante_ya_existente_no_se_duplica_ni_se_sobrescribe(): void
    {
        $sufijo = $this->sufijo();
        $original = $this->fila($sufijo, 'doc-' . $sufijo, 'PEDRO', 'RAMIREZ');
        $this->incorporar([$original]);

        // Mismo id_participante + num_documento, pero con un nombre
        // DISTINTO en el archivo — no debe sobrescribir el ya persistido.
        $conNombreDistinto = $this->fila($sufijo, 'doc-' . $sufijo, 'PEDRO MODIFICADO', 'RAMIREZ MODIFICADO');
        $resumen = $this->incorporar([$conNombreDistinto]);

        self::assertSame(0, $resumen['nuevos']);
        self::assertSame(1, $resumen['ya_existentes']);

        $stmt = $this->pdo->prepare(
            'SELECT primer_nombre, primer_apellido FROM participantes WHERE id_participante = :id_participante AND num_documento = :num_documento'
        );
        $stmt->execute(['id_participante' => $sufijo, 'num_documento' => 'doc-' . $sufijo]);
        $fila = $stmt->fetch();

        self::assertSame('PEDRO', $fila['primer_nombre'], 'El nombre original no debe sobrescribirse.');
        self::assertSame('RAMIREZ', $fila['primer_apellido']);
    }

    /** 4. Repetición de una carga: procesar el mismo archivo dos veces no duplica los participantes ya incorporados. */
    public function test_repetir_la_misma_carga_no_duplica(): void
    {
        $sufijo = $this->sufijo();
        $filas = [
            $this->fila($sufijo . '-A', 'doc-' . $sufijo . '-A', 'JUAN', 'PEREZ'),
            $this->fila($sufijo . '-B', 'doc-' . $sufijo . '-B', 'MARIA', 'GOMEZ'),
        ];

        $primeraVez = $this->incorporar($filas);
        $segundaVez = $this->incorporar($filas);

        self::assertSame(2, $primeraVez['nuevos']);
        self::assertSame(0, $segundaVez['nuevos']);
        self::assertSame(2, $segundaVez['ya_existentes']);

        $total = $this->pdo->prepare(
            'SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL AND id_participante IN (:a, :b)'
        );
        $total->execute(['a' => $sufijo . '-A', 'b' => $sufijo . '-B']);
        self::assertSame(2, (int) $total->fetchColumn());
    }

    /**
     * 5. Conflicto de identidad: el mismo id_participante + num_documento
     * aparece en el archivo con nombres incompatibles — no se incorpora
     * ninguna versión, se informa el conflicto, y no se inventa una
     * resolución automática.
     */
    public function test_conflicto_de_identidad_dentro_del_archivo_no_incorpora_ninguna_version(): void
    {
        $sufijo = $this->sufijo();
        $version1 = $this->fila($sufijo, 'doc-' . $sufijo, 'JUAN', 'PEREZ');
        $version2 = $this->fila($sufijo, 'doc-' . $sufijo, 'PEDRO', 'GOMEZ');

        $resumen = $this->incorporar([$version1, $version2]);

        self::assertSame(0, $resumen['nuevos']);
        self::assertCount(1, $resumen['conflictos']);
        self::assertSame($sufijo, $resumen['conflictos'][0]['id_participante']);
        self::assertSame('doc-' . $sufijo, $resumen['conflictos'][0]['num_documento']);
        self::assertFalse($this->existe($sufijo, 'doc-' . $sufijo), 'Ninguna de las dos versiones conflictivas debe quedar incorporada.');
    }

    /**
     * Caso real documentado en schema.sql (Sprint 4F): un mismo
     * id_participante con VARIOS num_documento distintos es un patrón
     * legítimo (tránsito de tipo de documento), no un conflicto — ambos
     * deben incorporarse.
     */
    public function test_mismo_id_participante_con_documentos_distintos_no_es_conflicto(): void
    {
        $sufijo = $this->sufijo();
        $documentoAnterior = $this->fila($sufijo, 'doc-anterior-' . $sufijo, 'JUAN', 'PEREZ');
        $documentoNuevo = $this->fila($sufijo, 'doc-nuevo-' . $sufijo, 'JUAN', 'PEREZ');

        $resumen = $this->incorporar([$documentoAnterior, $documentoNuevo]);

        self::assertSame(2, $resumen['nuevos']);
        self::assertSame([], $resumen['conflictos']);
        self::assertTrue($this->existe($sufijo, 'doc-anterior-' . $sufijo));
        self::assertTrue($this->existe($sufijo, 'doc-nuevo-' . $sufijo));
    }

    /** 8 (aplicabilidad). Una definición que NO declara incorporar_participantes no incorpora nada, aunque las columnas coincidan en nombre. */
    public function test_definicion_sin_el_flag_no_incorpora_nada(): void
    {
        $sufijo = $this->sufijo();
        $definicionSinFlag = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'ID_PARTICIPANTE', 'incorporar_participante' => 'id_participante'],
                    ['name' => 'NUM_DOCUMENTO', 'incorporar_participante' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'incorporar_participante' => 'primer_nombre'],
                    ['name' => 'PRIMER_APELLIDO', 'incorporar_participante' => 'primer_apellido'],
                ],
            ]],
        ];

        $resultado = new ParticipanteIncorporacionService();
        $resumen = $resultado->incorporar(
            ['HOJA' => [$this->fila($sufijo, 'doc-' . $sufijo, 'JUAN', 'PEREZ')]],
            $definicionSinFlag
        );

        self::assertFalse($resumen['aplica']);
        self::assertSame(0, $resumen['nuevos']);
        self::assertFalse($this->existe($sufijo, 'doc-' . $sufijo));
    }

    /** 7 (archivo sin participantes válidos). Filas sin los campos obligatorios no se incorporan ni cuentan como nuevas. */
    public function test_filas_sin_campos_obligatorios_no_se_incorporan(): void
    {
        $sufijo = $this->sufijo();
        $filaIncompleta = $this->fila($sufijo, 'doc-' . $sufijo, 'JUAN', 'PEREZ');
        $filaIncompleta['NUM_DOCUMENTO'] = '';

        $resumen = $this->incorporar([$filaIncompleta]);

        self::assertTrue($resumen['aplica']);
        self::assertSame(0, $resumen['nuevos']);
        self::assertSame(1, $resumen['omitidos_incompletos']);
        self::assertFalse($this->existe($sufijo, 'doc-' . $sufijo));
    }

    /**
     * 9. Después de incorporar un participante nuevo, la validación
     * transversal (ParticipantesValidator / ParticipanteDatosValidator)
     * reconoce el registro recién incorporado — mismo mecanismo de
     * consulta directa a `participantes`, sin ninguna caché persistente
     * entre ejecuciones (cada request construye validadores nuevos, ver
     * PrevalidacionController::construirMotor()).
     */
    public function test_participante_recien_incorporado_se_reconoce_en_la_validacion_transversal(): void
    {
        $sufijo = $this->sufijo();
        $this->incorporar([$this->fila($sufijo, 'doc-' . $sufijo, 'JUAN', 'PEREZ')]);

        $definicionInscritos = [
            'sheets' => [[
                'name' => 'INSCRITO',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                    ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                ],
            ]],
        ];

        $datosArchivo = [
            'INSCRITO' => [[
                'NUM_DOCUMENTO' => 'doc-' . $sufijo,
                'PRIMER_NOMBRE' => 'JUAN',
                'PRIMER_APELLIDO' => 'PEREZ',
            ]],
        ];

        $resultado = new \Servicio\Prevalidacion\PrevalidationResult();
        (new \Servicio\Prevalidacion\Validators\ParticipantesValidator())->validate($datosArchivo, $definicionInscritos, $resultado);
        (new \Servicio\Prevalidacion\Validators\ParticipanteDatosValidator())->validate($datosArchivo, $definicionInscritos, $resultado);

        self::assertSame(0, $resultado->totalErrors(), 'El participante recién incorporado debe reconocerse sin errores.');
    }

    /**
     * 10. Fallo de persistencia dentro de la transacción: no deja
     * inserciones parciales. Se fuerza un fallo REAL de base de datos
     * (no un mock): se activa STRICT_TRANS_TABLES para esta sesión y se
     * envía un num_documento más largo que el límite real de la columna
     * (VARCHAR(30), ver database/schema.sql) — sin modo estricto,
     * MariaDB trunca en silencio en vez de fallar (confirmado
     * consultando @@sql_mode antes de escribir esta prueba), así que
     * activarlo es necesario para reproducir un fallo genuino de
     * persistencia a mitad de lote.
     */
    public function test_fallo_durante_la_transaccion_no_deja_insertados_parciales(): void
    {
        $sufijo = $this->sufijo();
        $modoOriginal = $this->pdo->query('SELECT @@sql_mode')->fetchColumn();
        $this->pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");

        try {
            $filaValida = $this->fila($sufijo . '-OK', 'doc-' . $sufijo . '-OK', 'JUAN', 'PEREZ');
            $filaQueFalla = $this->fila($sufijo . '-MALA', str_repeat('9', 40), 'MARIA', 'GOMEZ');

            $lanzo = false;

            try {
                $this->incorporar([$filaValida, $filaQueFalla]);
            } catch (\Throwable $e) {
                $lanzo = true;
            }

            self::assertTrue($lanzo, 'Se esperaba que la operación lanzara una excepción real de base de datos.');
            self::assertFalse(
                $this->existe($sufijo . '-OK', 'doc-' . $sufijo . '-OK'),
                'La fila válida procesada ANTES de la que falla tampoco debe quedar insertada: la transacción debe revertirse completa.'
            );
        } finally {
            $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote((string) $modoOriginal));
        }
    }

    // ===================== Fallback: ID_PARTICIPANTE generado internamente =====================
    // Sprint "Ajuste funcional — validación transversal según los campos
    // disponibles en cada plantilla", sección 5: el archivo oficial real
    // de la plantilla maestra "Participante" no tiene columna
    // ID_PARTICIPANTE. Estas pruebas usan una definición SINTÉTICA que
    // reproduce exactamente esa ausencia (nunca el archivo real, nunca
    // datos reales) para confirmar que el servicio genera el identificador
    // internamente con el prefijo 'web-', sin tocar el esquema.

    /** @return array<string, mixed> */
    private function definicionSinIdParticipante(): array
    {
        return [
            'incorporar_participantes' => true,
            'sheets' => [[
                'name' => 'PARTICIPANTE',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'incorporar_participante' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'incorporar_participante' => 'primer_nombre'],
                    ['name' => 'PRIMER_APELLIDO', 'incorporar_participante' => 'primer_apellido'],
                ],
            ]],
        ];
    }

    public function test_sin_columna_id_participante_el_servicio_lo_genera_desde_num_documento(): void
    {
        $sufijo = $this->sufijo();
        $doc = 'doc-' . $sufijo;
        $this->creados[] = ['id_participante' => 'web-' . $doc, 'num_documento' => $doc];

        $resumen = (new ParticipanteIncorporacionService())->incorporar(
            ['PARTICIPANTE' => [['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'LUIS', 'PRIMER_APELLIDO' => 'MARTINEZ']]],
            $this->definicionSinIdParticipante()
        );

        self::assertTrue($resumen['aplica']);
        self::assertSame(1, $resumen['nuevos']);
        self::assertTrue($this->existe('web-' . $doc, $doc), "Debe existir con id_participante generado 'web-$doc'.");
    }

    /** El prefijo 'web-' nunca debe confundirse con los id_participante reales de la fuente nacional ('snies-'). */
    public function test_el_id_generado_usa_el_prefijo_web_distinto_de_la_fuente_nacional(): void
    {
        $sufijo = $this->sufijo();
        $doc = 'doc-' . $sufijo;
        $this->creados[] = ['id_participante' => 'web-' . $doc, 'num_documento' => $doc];

        (new ParticipanteIncorporacionService())->incorporar(
            ['PARTICIPANTE' => [['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'LUIS', 'PRIMER_APELLIDO' => 'MARTINEZ']]],
            $this->definicionSinIdParticipante()
        );

        $stmt = $this->pdo->prepare('SELECT id_participante FROM participantes WHERE num_documento = :doc');
        $stmt->execute(['doc' => $doc]);

        self::assertStringStartsWith('web-', (string) $stmt->fetchColumn());
    }

    /** Si la definición SÍ mapea una columna a id_participante, el fallback nunca se aplica — el valor del archivo se respeta. */
    public function test_con_columna_id_participante_mapeada_el_fallback_no_se_aplica(): void
    {
        $sufijo = $this->sufijo();
        $doc = 'doc-' . $sufijo;
        $this->creados[] = ['id_participante' => $sufijo, 'num_documento' => $doc];

        (new ParticipanteIncorporacionService())->incorporar(
            ['HOJA' => [$this->fila($sufijo, $doc, 'JUAN', 'PEREZ')]],
            $this->definicion()
        );

        self::assertTrue($this->existe($sufijo, $doc));
        self::assertFalse($this->existe('web-' . $doc, $doc), 'No debe generarse un id_participante alterno cuando el archivo ya trae uno.');
    }

    /** Sin NUM_DOCUMENTO tampoco hay nada que generar: la fila se omite como incompleta, igual que antes de este sprint. */
    public function test_sin_num_documento_no_se_genera_nada_y_la_fila_se_omite(): void
    {
        $resumen = (new ParticipanteIncorporacionService())->incorporar(
            ['PARTICIPANTE' => [['NUM_DOCUMENTO' => '', 'PRIMER_NOMBRE' => 'LUIS', 'PRIMER_APELLIDO' => 'MARTINEZ']]],
            $this->definicionSinIdParticipante()
        );

        self::assertSame(0, $resumen['nuevos']);
        self::assertSame(1, $resumen['omitidos_incompletos']);
    }

    // ===================== Helpers =====================

    /**
     * Deliberadamente corto: `num_documento` real es VARCHAR(30) (ver
     * database/schema.sql) y varias pruebas concatenan prefijos/sufijos
     * sobre este valor — un sufijo largo desbordaba ese límite y MariaDB
     * lo truncaba en silencio (sql_mode real sin STRICT_TRANS_TABLES,
     * confirmado antes de escribir esta prueba), haciendo que
     * existe() comparara contra un valor distinto al realmente
     * persistido.
     */
    private function sufijo(): string
    {
        return 'i' . bin2hex(random_bytes(3));
    }

    /** @return array<string, ?string> */
    private function fila(string $idParticipante, string $numDocumento, string $nombre, string $apellido): array
    {
        return [
            'ID_PARTICIPANTE' => $idParticipante,
            'NUM_DOCUMENTO' => $numDocumento,
            'PRIMER_NOMBRE' => $nombre,
            'SEGUNDO_NOMBRE' => null,
            'PRIMER_APELLIDO' => $apellido,
            'SEGUNDO_APELLIDO' => null,
        ];
    }

    /** @param list<array<string, ?string>> $filas */
    private function incorporar(array $filas): array
    {
        foreach ($filas as $fila) {
            if (($fila['ID_PARTICIPANTE'] ?? null) !== null && ($fila['NUM_DOCUMENTO'] ?? null) !== null) {
                $this->creados[] = ['id_participante' => $fila['ID_PARTICIPANTE'], 'num_documento' => $fila['NUM_DOCUMENTO']];
            }
        }

        return (new ParticipanteIncorporacionService())->incorporar(['HOJA' => $filas], $this->definicion());
    }

    private function definicion(): array
    {
        return [
            'incorporar_participantes' => true,
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'ID_PARTICIPANTE', 'incorporar_participante' => 'id_participante'],
                    ['name' => 'NUM_DOCUMENTO', 'incorporar_participante' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'incorporar_participante' => 'primer_nombre'],
                    ['name' => 'SEGUNDO_NOMBRE', 'incorporar_participante' => 'segundo_nombre'],
                    ['name' => 'PRIMER_APELLIDO', 'incorporar_participante' => 'primer_apellido'],
                    ['name' => 'SEGUNDO_APELLIDO', 'incorporar_participante' => 'segundo_apellido'],
                ],
            ]],
        ];
    }

    private function existe(string $idParticipante, string $numDocumento): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM participantes WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento'
        );
        $stmt->execute(['id_participante' => $idParticipante, 'num_documento' => $numDocumento]);

        return $stmt->fetchColumn() !== false;
    }
}
