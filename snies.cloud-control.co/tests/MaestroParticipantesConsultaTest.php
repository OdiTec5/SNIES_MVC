<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Participantes\MaestroParticipantesNoDisponible;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\ParticipanteDatosValidator;
use Servicio\Prevalidacion\Validators\ParticipantesValidator;

/**
 * INC-003-A: consulta compartida al maestro de Participantes y los dos
 * validadores transversales (casos A3-A11 del diagnóstico y los ampliados
 * de la autorización: modos, normalización, instituciones, lotes, maestro
 * vacío, fallos y celdas). Todo lo creado lleva el prefijo
 * `phpunit-inc003c-` y se borra al terminar (solo `snies_mvc_test`).
 */
class MaestroParticipantesConsultaTest extends TestCase
{
    private ?PDO $pdo = null;

    private int $institucionPropia = 0;

    private int $institucionAjena = 0;

    /** @var list<int> */
    private array $participantes = [];

    protected function setUp(): void
    {
        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        if (getenv('DB_DATABASE') !== 'snies_mvc_test') {
            self::markTestSkipped('Solo se ejecuta contra la base aislada snies_mvc_test.');
        }

        $this->institucionPropia = (int) $this->pdo->query('SELECT id FROM instituciones ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare('INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (?, ?, 1)')
            ->execute(['PHPU3-' . bin2hex(random_bytes(3)), 'Institución ajena de prueba INC-003']);
        $this->institucionAjena = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach ($this->participantes as $id) {
            $this->pdo->prepare("DELETE FROM participantes WHERE id = ? AND id_participante LIKE 'phpunit-inc003c-%'")->execute([$id]);
        }

        if ($this->institucionAjena > 0) {
            $this->pdo->prepare("DELETE FROM instituciones WHERE id = ? AND codigo_snies LIKE 'PHPU3-%'")->execute([$this->institucionAjena]);
        }
    }

    // ===================== Existencia, alcance institucional y varios documentos =====================

    /** A3/A6: globales y de la institución propia se encuentran; los de otra institución, nunca. */
    public function test_alcance_institucional_y_registros_globales(): void
    {
        $this->participante(null, 'P1', 'G-100', 'ANA', 'ROJAS');
        $this->participante($this->institucionPropia, 'P2', 'I-200', 'LUIS', 'MORA');
        $this->participante($this->institucionAjena, 'P3', 'X-300', 'EVA', 'SOTO');

        $propia = new MaestroParticipantesConsulta($this->institucionPropia);
        self::assertTrue($propia->existeDocumento('G-100'), 'Global autorizado.');
        self::assertTrue($propia->existeDocumento('I-200'), 'Institución propia.');
        self::assertFalse($propia->existeDocumento('X-300'), 'Nunca otra institución.');

        $ajena = new MaestroParticipantesConsulta($this->institucionAjena);
        self::assertTrue($ajena->existeDocumento('X-300'));
        self::assertFalse($ajena->existeDocumento('I-200'), 'Sin coincidencias falsas entre instituciones.');

        $sinInstitucion = new MaestroParticipantesConsulta(null);
        self::assertTrue($sinInstitucion->existeDocumento('G-100'));
        self::assertFalse($sinInstitucion->existeDocumento('I-200'), 'Sin institución: solo globales.');
    }

    /** A5: un participante con varios documentos se encuentra por cualquiera de ellos. */
    public function test_varios_documentos_de_un_mismo_participante(): void
    {
        $this->participante(null, 'MULTI', 'TI-555', 'SARA', 'LEON');
        $this->participante(null, 'MULTI', 'CC-555', 'SARA', 'LEON');

        $r = $this->validar([['NUM_DOCUMENTO' => 'TI-555'], ['NUM_DOCUMENTO' => 'CC-555']]);

        self::assertSame([], $this->claves($r));
    }

    /** A4 + celdas: documento inexistente, con hoja, fila y celda física (columna C por un encabezado previo). */
    public function test_documento_inexistente_con_celda_fisica(): void
    {
        $this->participante(null, 'P1', 'EXISTE-1', 'ANA', 'ROJAS');
        $mapa = MapaColumnas::desdeHojasCrudas(['HOJA' => ['headers' => ['AÑO', 'OTRA', 'NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'PRIMER_APELLIDO'], 'rows' => []]]);

        $r = $this->validar([['NUM_DOCUMENTO' => 'EXISTE-1'], ['NUM_DOCUMENTO' => 'NO-EXISTE-1']], mapa: $mapa);

        self::assertSame(['PARTICIPANTE_NO_ENCONTRADO|HOJA|3|C3|NO-EXISTE-1'], $this->claves($r));
    }

    /** A11: vacío -> sin error transversal (es de completitud); documento con espacios se encuentra. */
    public function test_vacios_y_espacios_del_documento(): void
    {
        $this->participante(null, 'P1', '123456', 'ANA', 'ROJAS');

        $r = $this->validar([['NUM_DOCUMENTO' => ''], ['NUM_DOCUMENTO' => " \u{00A0} "], ['NUM_DOCUMENTO' => ' 123 456 '], ['NUM_DOCUMENTO' => 123456]]);

        self::assertSame([], $this->claves($r));
    }

    // ===================== Nombres: normalización, diferencias y coincidencia conjunta =====================

    /** D2: mayúsculas, tildes (incluida la de la Ñ) y espacios sobrantes no son diferencias. */
    public function test_normalizacion_de_tildes_mayusculas_y_espacios(): void
    {
        $this->participante(null, 'P1', 'N-1', 'MARIA JOSE', 'NUNEZ');

        $r = $this->validar([
            ['NUM_DOCUMENTO' => 'N-1', 'PRIMER_NOMBRE' => 'maría  josé', 'PRIMER_APELLIDO' => ' Núñez '],
            ['NUM_DOCUMENTO' => 'n-1', 'PRIMER_NOMBRE' => "MARÍA\u{00A0}JOSÉ", 'PRIMER_APELLIDO' => 'NUÑEZ'],
        ]);

        self::assertSame([], $this->claves($r));
        self::assertSame('MARIA JOSE', MaestroParticipantesConsulta::normalizar(" maría \t josé "));
        self::assertSame('123456', MaestroParticipantesConsulta::normalizarDocumento(' 123 456 '));
    }

    /** D2: sin coincidencias aproximadas ni parciales. */
    public function test_sin_coincidencias_parciales_ni_aproximadas(): void
    {
        $this->participante(null, 'P1', 'N-2', 'JUAN', 'PEREZ');

        $r = $this->validar([
            ['NUM_DOCUMENTO' => 'N-2', 'PRIMER_NOMBRE' => 'JUAN CARLOS', 'PRIMER_APELLIDO' => 'PEREZ'],
            ['NUM_DOCUMENTO' => 'N-2', 'PRIMER_NOMBRE' => 'JUAM', 'PRIMER_APELLIDO' => 'PEREZ'],
            ['NUM_DOCUMENTO' => 'N-2', 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PERES'],
        ]);

        self::assertSame([
            'PARTICIPANTE_APELLIDO_DIFERENTE|HOJA|4|-|PERES',
            'PARTICIPANTE_NOMBRE_DIFERENTE|HOJA|2|-|JUAN CARLOS',
            'PARTICIPANTE_NOMBRE_DIFERENTE|HOJA|3|-|JUAM',
        ], $this->claves($r));
        self::assertStringContainsString('"JUAN"', $r->errors()[0]->message, 'El mensaje muestra el valor del maestro.');
    }

    /** A8: documento con dos registros; nombre de uno y apellido del otro es inválido (coincidencia conjunta). */
    public function test_varios_registros_y_coincidencia_conjunta(): void
    {
        $this->participante(null, 'R1', 'DUP-1', 'JUAN', 'ZAMBRANO');
        $this->participante(null, 'R2', 'DUP-1', 'DILAN', 'PERTUZ');

        $r = $this->validar([
            ['NUM_DOCUMENTO' => 'DUP-1', 'PRIMER_NOMBRE' => 'Dilan', 'PRIMER_APELLIDO' => 'Pertuz'],
            ['NUM_DOCUMENTO' => 'DUP-1', 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PERTUZ'],
        ]);

        self::assertSame([
            'PARTICIPANTE_APELLIDO_DIFERENTE|HOJA|3|-|PERTUZ',
            'PARTICIPANTE_NOMBRE_DIFERENTE|HOJA|3|-|JUAN',
        ], $this->claves($r));
    }

    // ===================== Modos =====================

    /** Modo 1 (obligatorio): existencia + nombres. */
    public function test_modo_obligatorio(): void
    {
        $this->participante(null, 'P1', 'M1-OK', 'ANA', 'ROJAS');

        $r = $this->validar([
            ['NUM_DOCUMENTO' => 'M1-OK', 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'ROJAS'],
            ['NUM_DOCUMENTO' => 'M1-NO', 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'ROJAS'],
            ['NUM_DOCUMENTO' => 'M1-OK', 'PRIMER_NOMBRE' => 'EVA', 'PRIMER_APELLIDO' => 'ROJAS'],
        ]);

        self::assertSame([
            'PARTICIPANTE_NOMBRE_DIFERENTE|HOJA|4|-|EVA',
            'PARTICIPANTE_NO_ENCONTRADO|HOJA|3|-|M1-NO',
        ], $this->claves($r));
    }

    /** Modo 2 (si existe): sin error de inexistencia; si está registrado, se comparan nombre y apellido. */
    public function test_modo_comparacion_cuando_existe(): void
    {
        $this->participante(null, 'P1', 'M2-OK', 'ANA', 'ROJAS');

        $r = $this->validar([
            ['NUM_DOCUMENTO' => 'M2-OK', 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'ROJAS'],
            ['NUM_DOCUMENTO' => 'M2-NO', 'PRIMER_NOMBRE' => 'CUALQUIERA', 'PRIMER_APELLIDO' => 'OTRO'],
            ['NUM_DOCUMENTO' => 'M2-OK', 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'SOTO'],
        ], modo: 'si_existe');

        self::assertSame(['PARTICIPANTE_APELLIDO_DIFERENTE|HOJA|4|-|SOTO'], $this->claves($r));
    }

    /** Modo 3 (excluido): sin `participante_ref` no se ejecuta ninguna comprobación ni consulta. */
    public function test_modo_excluido_no_consulta(): void
    {
        $maestro = new MaestroParticipantesConsulta($this->institucionPropia);
        $definicion = ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'NUM_DOCUMENTO'], ['name' => 'PRIMER_NOMBRE']]]]];
        $r = new PrevalidationResult();

        (new ParticipantesValidator($maestro))->validate(['HOJA' => [['NUM_DOCUMENTO' => 'NADA', 'PRIMER_NOMBRE' => 'X']]], $definicion, $r);
        (new ParticipanteDatosValidator($maestro))->validate(['HOJA' => [['NUM_DOCUMENTO' => 'NADA', 'PRIMER_NOMBRE' => 'X']]], $definicion, $r);

        self::assertSame([], $r->errors());
        self::assertSame(0, $maestro->consultas());
    }

    // ===================== Maestro vacío y fallos =====================

    /** Maestro sin registros en el alcance: un único error por columna, distinto de «no encontrado», en ambos modos. */
    public function test_maestro_vacio_se_distingue_de_no_encontrado(): void
    {
        // Solo hay un registro de OTRA institución: para la propia, el maestro está vacío.
        $this->participante($this->institucionAjena, 'P1', 'AJENO-1', 'EVA', 'SOTO');
        $vacio = (int) $this->pdo->query("SELECT COUNT(*) FROM participantes WHERE institucion_id IS NULL OR institucion_id = {$this->institucionPropia}")->fetchColumn();

        if ($vacio !== 0) {
            self::markTestSkipped('El maestro de snies_mvc_test tiene registros globales o propios: el caso exige un alcance vacío.');
        }

        $mapa = MapaColumnas::desdeHojasCrudas(['HOJA' => ['headers' => ['NUM_DOCUMENTO', 'PRIMER_NOMBRE', 'PRIMER_APELLIDO'], 'rows' => []]]);

        foreach (['obligatorio', 'si_existe'] as $modo) {
            $r = $this->validar([['NUM_DOCUMENTO' => 'AJENO-1'], ['NUM_DOCUMENTO' => 'OTRO-2']], $modo, $mapa);

            self::assertSame(['PARTICIPANTES_MAESTRO_VACIO|HOJA|1|A1|-'], $this->claves($r), $modo);
            self::assertStringContainsString('no tiene registros disponibles', $r->errors()[0]->message);
            self::assertFalse($r->isValid(), 'Nunca se da por válida sin comprobar.');
        }
    }

    /** Fallo de conexión o de consulta: excepción explícita, nunca un resultado válido. */
    public function test_fallo_de_consulta_lanza_excepcion_explicita(): void
    {
        $roto = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); // sin tabla participantes
        $maestro = new MaestroParticipantesConsulta($this->institucionPropia, $roto);

        try {
            (new ParticipantesValidator($maestro))->validate(
                ['HOJA' => [['NUM_DOCUMENTO' => '1']]],
                ['sheets' => [['name' => 'HOJA', 'columns' => [['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento']]]]],
                new PrevalidationResult()
            );
            self::fail('Debió lanzar MaestroParticipantesNoDisponible.');
        } catch (MaestroParticipantesNoDisponible $e) {
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $this->expectException(MaestroParticipantesNoDisponible::class);
        (new ParticipanteDatosValidator(new MaestroParticipantesConsulta(null, $roto)))->validate(
            ['HOJA' => [['NUM_DOCUMENTO' => '1', 'PRIMER_NOMBRE' => 'A']]],
            $this->definicion('obligatorio'),
            new PrevalidationResult()
        );
    }

    // ===================== Lotes y documentos repetidos =====================

    /** D5/A10: 1.201 documentos distintos = 3 lotes, compartidos por los dos validadores; los repetidos no consultan de nuevo. */
    public function test_consultas_por_lotes_compartidas_y_documentos_repetidos(): void
    {
        $this->participante(null, 'P1', 'LOTE-0', 'ANA', 'ROJAS');
        $filas = [];
        for ($i = 0; $i < 1201; $i++) {
            $filas[] = ['NUM_DOCUMENTO' => "LOTE-{$i}", 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'ROJAS'];
            $filas[] = ['NUM_DOCUMENTO' => " lote-{$i} ", 'PRIMER_NOMBRE' => 'ANA', 'PRIMER_APELLIDO' => 'ROJAS']; // repetido
        }

        $maestro = new MaestroParticipantesConsulta($this->institucionPropia);
        $r = $this->validar($filas, maestro: $maestro);

        // 1 (¿maestro vacío?) + 3 lotes; ParticipanteDatosValidator no consulta nada nuevo.
        self::assertSame(4, $maestro->consultas());
        self::assertSame(1200 * 2, $r->totalErrors(), 'Cada fila con documento inexistente se reporta.');
        self::assertGreaterThanOrEqual(0.0, $maestro->segundosSql());
    }

    // ===================== Apoyo =====================

    private function definicion(string $modo): array
    {
        $documento = ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento', 'max_length' => 30];

        if ($modo === 'si_existe') {
            $documento['participante_modo'] = 'si_existe';
        }

        return ['sheets' => [['name' => 'HOJA', 'columns' => [
            $documento,
            ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
            ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
        ]]]];
    }

    private function validar(array $filas, string $modo = 'obligatorio', ?MapaColumnas $mapa = null, ?MaestroParticipantesConsulta $maestro = null): PrevalidationResult
    {
        $maestro ??= new MaestroParticipantesConsulta($this->institucionPropia);
        $definicion = $this->definicion($modo);
        $r = new PrevalidationResult();

        (new ParticipantesValidator($maestro, $mapa))->validate(['HOJA' => $filas], $definicion, $r);
        (new ParticipanteDatosValidator($maestro, $mapa))->validate(['HOJA' => $filas], $definicion, $r);

        return $r;
    }

    /** @return list<string> "CODIGO|hoja|fila|celda|valor" ordenados */
    private function claves(PrevalidationResult $r): array
    {
        $claves = array_map(static fn ($e) => "{$e->code}|{$e->sheet}|{$e->row}|" . ($e->cell ?? '-') . '|' . ($e->value === null ? '-' : trim((string) $e->value)), $r->errors());
        sort($claves);

        return $claves;
    }

    private function participante(?int $institucion, string $id, string $documento, string $nombre, string $apellido): void
    {
        $this->pdo->prepare('INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido) VALUES (?, ?, ?, ?, ?)')
            ->execute([$institucion, 'phpunit-inc003c-' . $id . '-' . bin2hex(random_bytes(3)), $documento, $nombre, $apellido]);
        $this->participantes[] = (int) $this->pdo->lastInsertId();
    }
}
