<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\ParticipanteDatosValidator;
use Servicio\Prevalidacion\Validators\ParticipantesValidator;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (Sprint 4N). Requiere
 * pdo_mysql y el servidor MariaDB corriendo:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=ParticipanteDatosValidatorTest
 *
 * Todo lo que crea en `participantes` se limpia en tearDown(); nunca toca
 * las filas reales del maestro (institucion_id IS NULL con id_participante
 * reales, prefijo "snies-") porque este test usa siempre un prefijo
 * distinto y propio.
 */
class ParticipanteDatosValidatorTest extends TestCase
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

    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'HOJA',
                    'columns' => [
                        ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                        ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                        ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                    ],
                ],
            ],
        ];
    }

    private function validar(array $filas): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new ParticipanteDatosValidator())->validate(['HOJA' => $filas], $this->definicion(), $resultado);

        return $resultado;
    }

    private function codigos(PrevalidationResult $resultado): array
    {
        return array_map(static fn ($e) => $e->code, $resultado->errors());
    }

    /** Nombre y apellido coincidentes → sin error. */
    public function test_nombre_y_apellido_coincidentes_no_generan_error(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    public function test_primer_nombre_diferente_genera_error_especifico(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'PEDRO', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        self::assertSame(['PARTICIPANTE_NOMBRE_DIFERENTE'], $this->codigos($resultado));
        $error = $resultado->errors()[0];
        self::assertSame('HOJA', $error->sheet);
        self::assertSame(2, $error->row);
        self::assertSame('PRIMER_NOMBRE', $error->column);
        self::assertSame('PEDRO', $error->value);
        self::assertStringContainsString('"JUAN"', $error->message);
    }

    public function test_primer_apellido_diferente_genera_error_especifico(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'GOMEZ'],
        ]);

        self::assertSame(['PARTICIPANTE_APELLIDO_DIFERENTE'], $this->codigos($resultado));
    }

    /** Diferencia de mayúsculas/minúsculas: SÍ se marca (comparación exacta, decisión Sprint 4N). */
    /** INC-003-A (D2): mayúsculas, tildes y espacios sobrantes ya no se marcan como diferentes. */
    public function test_diferencia_de_mayusculas_tildes_y_espacios_no_se_marca(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'juan', 'PRIMER_APELLIDO' => 'PÉREZ'],
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => ' Juan ', 'PRIMER_APELLIDO' => 'pérez'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /** Espacios exteriores: NO se marcan (mismo criterio de trim ya usado en el proyecto). */
    public function test_espacios_exteriores_no_se_marcan_como_diferentes(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => '  JUAN  ', 'PRIMER_APELLIDO' => ' PEREZ'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /** Documento inexistente en el maestro: sin error de nombre/apellido (ParticipantesValidator ya lo reporta). */
    public function test_documento_inexistente_no_genera_error_de_nombre_ni_apellido(): void
    {
        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => 'documento-que-no-existe-nunca', 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /** Documento con varios registros maestros: coincide si CUALQUIERA coincide (decisión Sprint 4N). */
    public function test_documento_con_multiples_registros_pasa_si_alguno_coincide(): void
    {
        $idA = 'phpunit-4n-' . bin2hex(random_bytes(3));
        $idB = 'phpunit-4n-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));

        $this->crearParticipanteConId($idA, $doc, 'GIMEREL', 'HERNANDEZ');
        $this->crearParticipanteConId($idB, $doc, 'RONALD', 'TAMARA');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'RONALD', 'PRIMER_APELLIDO' => 'TAMARA'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * Conflicto real de registros maestros reproducido con fixtures: dos
     * registros contradictorios, NINGUNO coincide con el archivo. El
     * mensaje debe listar los valores encontrados, no inventar "el
     * correcto".
     */
    public function test_documento_con_multiples_registros_contradictorios_y_ninguno_coincide(): void
    {
        $idA = 'phpunit-4n-' . bin2hex(random_bytes(3));
        $idB = 'phpunit-4n-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));

        $this->crearParticipanteConId($idA, $doc, 'JUAN', 'ZAMBRANO');
        $this->crearParticipanteConId($idB, $doc, 'DILAN', 'PERTUZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'OTRO_NOMBRE', 'PRIMER_APELLIDO' => 'PERTUZ'],
        ]);

        $codigos = $this->codigos($resultado);
        self::assertSame(['PARTICIPANTE_NOMBRE_DIFERENTE'], $codigos);
        $mensaje = $resultado->errors()[0]->message;
        self::assertStringContainsString('"JUAN"', $mensaje);
        self::assertStringContainsString('"DILAN"', $mensaje);
    }

    /**
     * Corrección verificada en esta tarea: documento con dos registros
     * reales en el maestro, cada uno con nombre/apellido distinto. El
     * archivo trae una combinación donde el NOMBRE coincide con un
     * registro y el APELLIDO coincide con el OTRO registro — ningún
     * participante real tiene esa combinación exacta. Antes de esta
     * corrección, al validarse cada campo por separado, esto pasaba como
     * válido (0 errores); debe ser inválido, y debe reportar AMBOS
     * campos porque ninguno puede certificarse contra un participante
     * real coherente.
     */
    public function test_documento_con_registros_cruzados_nombre_de_uno_y_apellido_de_otro_es_invalido(): void
    {
        $idA = 'phpunit-cruce-' . bin2hex(random_bytes(3));
        $idB = 'phpunit-cruce-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));

        $this->crearParticipanteConId($idA, $doc, 'JUAN', 'ZAMBRANO');
        $this->crearParticipanteConId($idB, $doc, 'DILAN', 'PERTUZ');

        // "JUAN" coincide con el registro A; "PERTUZ" coincide con el
        // registro B — pero NINGÚN registro tiene "JUAN" + "PERTUZ" juntos.
        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PERTUZ'],
        ]);

        $codigos = $this->codigos($resultado);
        self::assertContains('PARTICIPANTE_NOMBRE_DIFERENTE', $codigos);
        self::assertContains('PARTICIPANTE_APELLIDO_DIFERENTE', $codigos);
        self::assertCount(2, $codigos);
    }

    /**
     * Caso positivo con varios registros: cuando SÍ existe un único
     * registro que coincide en nombre+apellido a la vez (aunque haya
     * otros registros distintos para el mismo documento), la fila es
     * válida — complementa test_documento_con_multiples_registros_pasa_si_alguno_coincide
     * dejando explícito que la coincidencia se exige CONJUNTA, no solo
     * "alguno coincide en algo".
     */
    public function test_documento_con_multiples_registros_valido_cuando_uno_coincide_en_ambos_campos_a_la_vez(): void
    {
        $idA = 'phpunit-conjunto-' . bin2hex(random_bytes(3));
        $idB = 'phpunit-conjunto-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));

        $this->crearParticipanteConId($idA, $doc, 'MARIA', 'GOMEZ');
        $this->crearParticipanteConId($idB, $doc, 'JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * La validación conjunta de participantes no debe rechazar por
     * condiciones de otros campos ajenos a esta regla (AÑO, SEMESTRE,
     * ID_TIPO_DOCUMENTO, ID_SEXO_BIOLOGICO, etc.) — el validador solo
     * conoce las columnas que declaran `comparar_con_participante`;
     * cualquier otro campo presente en la fila se ignora por completo.
     */
    public function test_no_rechaza_por_campos_ajenos_a_la_regla_de_participantes(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            [
                'NUM_DOCUMENTO' => $doc,
                'PRIMER_NOMBRE' => 'JUAN',
                'PRIMER_APELLIDO' => 'PEREZ',
                'AÑO' => 'no-es-un-año-valido',
                'SEMESTRE' => 'tampoco',
                'ID_TIPO_DOCUMENTO' => 'XX',
                'ID_SEXO_BIOLOGICO' => '9',
            ],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /**
     * Varias filas con el MISMO documento deben resolverse correctamente
     * (demuestra que la memoria por documento funciona sin resultados
     * cruzados entre filas, consistente con el diseño: una sola consulta
     * por documento distinto, no por celda).
     */
    public function test_varias_filas_con_el_mismo_documento_se_resuelven_con_una_sola_consulta_por_documento(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validar([
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN', 'PRIMER_APELLIDO' => 'PEREZ'],
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'OTRO', 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        $codigos = $this->codigos($resultado);
        self::assertCount(1, $codigos);
        self::assertSame('PARTICIPANTE_NOMBRE_DIFERENTE', $codigos[0]);
        self::assertSame(4, $resultado->errors()[0]->row); // tercera fila de datos -> Excel row 4
    }

    /** Regresión: ParticipantesValidator (existencia) sigue funcionando igual, sin interferencia del nuevo validador. */
    public function test_regresion_participantes_validator_existencia_sin_cambios(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $definicionExistencia = [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento']],
            ]],
        ];

        $resultado = new PrevalidationResult();
        (new ParticipantesValidator())->validate(['HOJA' => [['NUM_DOCUMENTO' => $doc]]], $definicionExistencia, $resultado);
        self::assertSame(0, $resultado->totalErrors());

        $resultadoInexistente = new PrevalidationResult();
        (new ParticipantesValidator())->validate(['HOJA' => [['NUM_DOCUMENTO' => 'no-existe-nunca-4n']]], $definicionExistencia, $resultadoInexistente);
        self::assertSame(['PARTICIPANTE_NO_ENCONTRADO'], array_map(static fn ($e) => $e->code, $resultadoInexistente->errors()));
    }

    // ===================== Casos B/C del sprint "Ajuste funcional — validación transversal según los campos disponibles en cada plantilla" =====================
    // A diferencia de definicion() (siempre declara PRIMER_NOMBRE y
    // PRIMER_APELLIDO a la vez, caso D), estas pruebas usan definiciones
    // que SOLO declaran uno de los dos — exactamente lo que el saneador ya
    // deja pasar desde este sprint (antes los habría eliminado por "todo o
    // nada"). El validador no cambió: ya soportaba esto de forma genérica.

    private function definicionSoloNombre(): array
    {
        return [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'PRIMER_NOMBRE', 'comparar_con_participante' => 'primer_nombre'],
                ],
            ]],
        ];
    }

    private function definicionSoloApellido(): array
    {
        return [
            'sheets' => [[
                'name' => 'HOJA',
                'columns' => [
                    ['name' => 'NUM_DOCUMENTO', 'participante_ref' => 'num_documento'],
                    ['name' => 'PRIMER_APELLIDO', 'comparar_con_participante' => 'primer_apellido'],
                ],
            ]],
        ];
    }

    private function validarCon(array $definicion, array $filas): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new ParticipanteDatosValidator())->validate(['HOJA' => $filas], $definicion, $resultado);

        return $resultado;
    }

    /** Caso B, escenario 3: documento y primer nombre coincidentes, sin columna de apellido en la definición: positivo. */
    public function test_caso_b_documento_y_primer_nombre_coincidentes_es_positivo(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validarCon($this->definicionSoloNombre(), [
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'JUAN'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /** Caso B, escenario 4: documento coincidente y primer nombre diferente: error, sin exigir apellido. */
    public function test_caso_b_documento_coincidente_y_primer_nombre_diferente_es_error(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validarCon($this->definicionSoloNombre(), [
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_NOMBRE' => 'PEDRO'],
        ]);

        self::assertSame(['PARTICIPANTE_NOMBRE_DIFERENTE'], $this->codigos($resultado));
    }

    /** Caso C, escenario 5: documento y primer apellido coincidentes, sin columna de nombre en la definición: positivo. */
    public function test_caso_c_documento_y_primer_apellido_coincidentes_es_positivo(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validarCon($this->definicionSoloApellido(), [
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_APELLIDO' => 'PEREZ'],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    /** Caso C, escenario 6: documento coincidente y primer apellido diferente: error, sin exigir nombre. */
    public function test_caso_c_documento_coincidente_y_primer_apellido_diferente_es_error(): void
    {
        $doc = $this->crearParticipante('JUAN', 'PEREZ');

        $resultado = $this->validarCon($this->definicionSoloApellido(), [
            ['NUM_DOCUMENTO' => $doc, 'PRIMER_APELLIDO' => 'GOMEZ'],
        ]);

        self::assertSame(['PARTICIPANTE_APELLIDO_DIFERENTE'], $this->codigos($resultado));
    }

    /**
     * Escenarios 8-9 del sprint "Activación y cobertura real de la
     * validación transversal de participantes": segundo_nombre/
     * segundo_apellido DIFERENTES entre el maestro y el archivo no deben
     * afectar el resultado — la regla solo compara los 3 campos
     * autorizados. No se convierte en regla de validación nueva: solo se
     * confirma que el mecanismo actual (que ya no lee estas dos columnas
     * en absoluto, ver `columnasComparar()`) se comporta así con datos
     * reales poblados en ambos lados.
     */
    public function test_segundo_nombre_diferente_no_afecta_la_coincidencia_si_los_tres_autorizados_coinciden(): void
    {
        $doc = $this->crearParticipanteConSegundos('JUAN', 'CARLOS', 'PEREZ', 'GOMEZ');

        $resultado = $this->validar([
            [
                'NUM_DOCUMENTO' => $doc,
                'PRIMER_NOMBRE' => 'JUAN',
                'SEGUNDO_NOMBRE' => 'UN_SEGUNDO_NOMBRE_TOTALMENTE_DISTINTO',
                'PRIMER_APELLIDO' => 'PEREZ',
            ],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    public function test_segundo_apellido_diferente_no_afecta_la_coincidencia_si_los_tres_autorizados_coinciden(): void
    {
        $doc = $this->crearParticipanteConSegundos('JUAN', 'CARLOS', 'PEREZ', 'GOMEZ');

        $resultado = $this->validar([
            [
                'NUM_DOCUMENTO' => $doc,
                'PRIMER_NOMBRE' => 'JUAN',
                'PRIMER_APELLIDO' => 'PEREZ',
                'SEGUNDO_APELLIDO' => 'UN_SEGUNDO_APELLIDO_TOTALMENTE_DISTINTO',
            ],
        ]);

        self::assertSame([], $this->codigos($resultado));
    }

    private function crearParticipante(string $nombre, string $apellido): string
    {
        $id = 'phpunit-4n-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));
        $this->crearParticipanteConId($id, $doc, $nombre, $apellido);

        return $doc;
    }

    private function crearParticipanteConSegundos(string $nombre, string $segundoNombre, string $apellido, string $segundoApellido): string
    {
        $id = 'phpunit-4n-segundos-' . bin2hex(random_bytes(3));
        $doc = 'doc-' . bin2hex(random_bytes(4));

        $stmt = $this->pdo->prepare(
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, segundo_nombre, primer_apellido, segundo_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :segundo_nombre, :primer_apellido, :segundo_apellido)'
        );
        $stmt->execute([
            'id_participante' => $id,
            'num_documento' => $doc,
            'primer_nombre' => $nombre,
            'segundo_nombre' => $segundoNombre,
            'primer_apellido' => $apellido,
            'segundo_apellido' => $segundoApellido,
        ]);
        $this->participantesCreados[] = (int) $this->pdo->lastInsertId();

        return $doc;
    }

    private function crearParticipanteConId(string $idParticipante, string $numDocumento, string $nombre, string $apellido): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :primer_apellido)'
        );
        $stmt->execute([
            'id_participante' => $idParticipante,
            'num_documento' => $numDocumento,
            'primer_nombre' => $nombre,
            'primer_apellido' => $apellido,
        ]);
        $this->participantesCreados[] = (int) $this->pdo->lastInsertId();
    }
}
