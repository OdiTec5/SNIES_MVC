<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\ParticipantesValidator;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (Sprint 4F — validación
 * transversal por documento). Requiere pdo_mysql y el servidor MariaDB
 * corriendo; bajo el PHP del sistema se omite automáticamente:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipantesValidatorTest
 *
 * Solo prueba ParticipantesValidator de forma aislada (arrays de datos +
 * definición controlados), sin leer ningún Excel — la lectura/adaptación
 * ya está cubierta por ExcelToDataAdapterTest (Sprint 4D). Todo lo que
 * este test crea en `participantes` se limpia en tearDown(); NUNCA borra
 * las filas reales del maestro (institucion_id IS NULL) importadas en
 * Sprint 4F, porque esas filas tienen id_participante reales (prefijo
 * "snies-"), y este test usa siempre un prefijo de prueba distinto.
 */
class ParticipantesValidatorTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<int> */
    private array $participantesCreados = [];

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

        foreach ($this->participantesCreados as $id) {
            $this->pdo->prepare('DELETE FROM participantes WHERE id = :id')->execute(['id' => $id]);
        }
    }

    /** Caso 1: documento existente → válido, sin errores. */
    public function test_documento_existente_en_el_maestro_es_valido(): void
    {
        $doc = $this->crearParticipante('phpunit-caso1', '11111111');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            'PLANTILLA' => [['NUM_DOCUMENTO' => $doc]],
        ]);

        self::assertTrue($resultado->isValid());
        self::assertSame(0, $resultado->totalErrors());
    }

    /** Caso 2: documento inexistente → error de participante. */
    public function test_documento_inexistente_genera_error_de_participante(): void
    {
        // INC-003-A: con el maestro vacío el resultado es PARTICIPANTES_MAESTRO_VACIO
        // (ver MaestroParticipantesConsultaTest); aquí el maestro tiene registros.
        $this->crearParticipante('phpunit-caso2', '22222222');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            'PLANTILLA' => [['NUM_DOCUMENTO' => '99999999-no-existe']],
        ]);

        self::assertFalse($resultado->isValid());
        self::assertSame(1, $resultado->totalErrors());
        self::assertSame('PARTICIPANTE_NO_ENCONTRADO', $resultado->errors()[0]->code);
    }

    /** Caso 3: un mismo participante con varios documentos — ambos deben encontrarse. */
    public function test_participante_con_varios_documentos_ambos_se_encuentran(): void
    {
        $idParticipante = 'phpunit-caso3-' . bin2hex(random_bytes(3));
        $doc1 = $this->crearParticipante($idParticipante, '22222222');
        $doc2 = $this->crearParticipante($idParticipante, '33333333');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            'PLANTILLA' => [
                ['NUM_DOCUMENTO' => $doc1],
                ['NUM_DOCUMENTO' => $doc2],
            ],
        ]);

        self::assertTrue($resultado->isValid());
    }

    /** Caso 4: un NUM_DOCUMENTO no puramente numérico debe poder buscarse como texto. */
    public function test_documento_textual_no_numerico_se_busca_como_texto(): void
    {
        $doc = $this->crearParticipante('phpunit-caso4', 'PASAPORTE-AX192837');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            'PLANTILLA' => [['NUM_DOCUMENTO' => $doc]],
        ]);

        self::assertTrue($resultado->isValid());
    }

    /** Caso 5: el valor de la fila llega como int (tipo nativo de Excel) y debe compararse igual que el texto guardado. */
    public function test_valor_entero_y_valor_string_equivalente_se_comparan_igual(): void
    {
        $doc = $this->crearParticipante('phpunit-caso5', '44444444');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            // Simula lo que llega de ExcelReader para una celda numérica de
            // formato General SIN read_as=text: PHP int nativo.
            'PLANTILLA' => [['NUM_DOCUMENTO' => 44444444]],
        ]);

        self::assertTrue($resultado->isValid());
    }

    /** Caso 6: el error generado debe tener exactamente el código/categoría transversal definidos, con fila/columna/valor correctos. */
    public function test_error_de_participante_tiene_estructura_exacta(): void
    {
        $doc = $this->crearParticipante('phpunit-caso6', '55555555');

        $resultado = $this->validar($this->definicionNumDocumento(), [
            'PLANTILLA' => [
                ['NUM_DOCUMENTO' => $doc], // fila índice 0 -> excel row 2
                ['NUM_DOCUMENTO' => 'no-existe-nunca'], // fila índice 1 -> excel row 3
            ],
        ]);

        self::assertSame(1, $resultado->totalErrors());
        $error = $resultado->errors()[0];

        self::assertSame('PARTICIPANTE_NO_ENCONTRADO', $error->code);
        self::assertSame('participante', $error->category);
        self::assertSame('error', $error->severity);
        self::assertSame('PLANTILLA', $error->sheet);
        self::assertSame(3, $error->row);
        self::assertSame('NUM_DOCUMENTO', $error->column);
        self::assertSame('no-existe-nunca', $error->value);
    }

    /** No debe validar columnas que la definición no marca con participante_ref. */
    public function test_columna_sin_participante_ref_no_se_valida(): void
    {
        $resultado = $this->validar([
            'sheets' => [
                ['name' => 'PLANTILLA', 'columns' => [['name' => 'OTRO_CAMPO']]],
            ],
        ], [
            'PLANTILLA' => [['OTRO_CAMPO' => 'cualquier-cosa-no-registrada']],
        ]);

        self::assertTrue($resultado->isValid());
    }

    private function definicionNumDocumento(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'PLANTILLA',
                    'columns' => [
                        ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ],
                ],
            ],
        ];
    }

    private function validar(array $definicion, array $data): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new ParticipantesValidator())->validate($data, $definicion, $resultado);

        return $resultado;
    }

    private function crearParticipante(string $idParticipante, string $numDocumento): string
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :primer_apellido)'
        );
        $stmt->execute([
            'id_participante' => $idParticipante,
            'num_documento' => $numDocumento,
            'primer_nombre' => 'PARTICIPANTE',
            'primer_apellido' => 'PHPUNIT',
        ]);
        $this->participantesCreados[] = (int) $this->pdo->lastInsertId();

        return $numDocumento;
    }
}
