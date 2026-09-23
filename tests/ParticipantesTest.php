<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (Sprint 4C — esquema de
 * `participantes`). Requiere pdo_mysql y el servidor MariaDB corriendo;
 * bajo el PHP del sistema se omite automáticamente. Para ejecutarla:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipantesTest
 *
 * Solo verifica la RESTRICCIÓN de integridad del esquema (unicidad
 * compuesta institucion_id+id_participante+num_documento, aislamiento
 * por institución, preservación de num_documento como texto exacto).
 * No hay todavía Servicio\ParticipanteService ni ParticipantesValidator
 * — eso pertenece a sprints posteriores; aquí se prueba directamente
 * contra la tabla, igual que AdministracionTest hace con `instituciones`.
 * Todo lo que crea se elimina en tearDown().
 */
class ParticipantesTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int}> */
    private array $filasCreadas = [];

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

        foreach (array_reverse($this->filasCreadas) as $fila) {
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE id = :id")->execute(['id' => $fila['id']]);
        }
    }

    public function test_mismo_participante_admite_dos_documentos_distintos_en_la_misma_institucion(): void
    {
        $institucionId = $this->crearInstitucion();
        $idParticipante = 'snies-phpunit-' . bin2hex(random_bytes(3));

        $this->crearParticipante($institucionId, $idParticipante, '1140821923');
        $this->crearParticipante($institucionId, $idParticipante, '89062753006');

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM participantes WHERE institucion_id = :inst AND id_participante = :id'
        );
        $stmt->execute(['inst' => $institucionId, 'id' => $idParticipante]);

        self::assertSame(2, (int) $stmt->fetchColumn());
    }

    public function test_duplicado_exacto_del_mismo_par_en_la_misma_institucion_es_rechazado(): void
    {
        $institucionId = $this->crearInstitucion();
        $idParticipante = 'snies-phpunit-' . bin2hex(random_bytes(3));

        $this->crearParticipante($institucionId, $idParticipante, '1140821923');

        $this->expectException(PDOException::class);

        $stmt = $this->pdo->prepare(
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (:institucion_id, :id_participante, :num_documento, :primer_nombre, :primer_apellido)'
        );
        $stmt->execute([
            'institucion_id' => $institucionId,
            'id_participante' => $idParticipante,
            'num_documento' => '1140821923',
            'primer_nombre' => 'HAROLD',
            'primer_apellido' => 'FLOREZ',
        ]);
    }

    public function test_mismo_par_id_documento_es_valido_en_dos_instituciones_distintas(): void
    {
        $institucionA = $this->crearInstitucion();
        $institucionB = $this->crearInstitucion();
        $idParticipante = 'snies-phpunit-' . bin2hex(random_bytes(3));

        $this->crearParticipante($institucionA, $idParticipante, '1140821923');
        $this->crearParticipante($institucionB, $idParticipante, '1140821923');

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM participantes WHERE id_participante = :id AND num_documento = :doc'
        );
        $stmt->execute(['id' => $idParticipante, 'doc' => '1140821923']);

        self::assertSame(2, (int) $stmt->fetchColumn());
    }

    public function test_num_documento_largo_con_ceros_a_la_izquierda_se_conserva_como_texto_exacto(): void
    {
        $institucionId = $this->crearInstitucion();
        $idParticipante = 'snies-phpunit-' . bin2hex(random_bytes(3));
        $documentoTexto = '000123456789012345';

        $participanteId = $this->crearParticipante($institucionId, $idParticipante, $documentoTexto);

        $stmt = $this->pdo->prepare('SELECT num_documento FROM participantes WHERE id = :id');
        $stmt->execute(['id' => $participanteId]);

        self::assertSame($documentoTexto, $stmt->fetchColumn());
    }

    private function crearInstitucion(): int
    {
        $codigo = 'T4C' . substr(bin2hex(random_bytes(4)), 0, 6);
        $stmt = $this->pdo->prepare(
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)'
        );
        $stmt->execute(['codigo' => $codigo, 'nombre' => 'Institucion PHPUnit Sprint4C ' . $codigo]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'instituciones', 'id' => $id];

        return $id;
    }

    private function crearParticipante(int $institucionId, string $idParticipante, string $numDocumento): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (:institucion_id, :id_participante, :num_documento, :primer_nombre, :primer_apellido)'
        );
        $stmt->execute([
            'institucion_id' => $institucionId,
            'id_participante' => $idParticipante,
            'num_documento' => $numDocumento,
            'primer_nombre' => 'PARTICIPANTE',
            'primer_apellido' => 'PHPUNIT',
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'participantes', 'id' => $id];

        return $id;
    }
}
