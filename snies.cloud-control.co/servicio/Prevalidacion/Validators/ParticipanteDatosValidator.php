<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Compara PRIMER_NOMBRE/PRIMER_APELLIDO del archivo contra el registro del
 * maestro de Participantes identificado por el documento de la misma fila
 * (Sprint 4N).
 *
 * Deliberadamente SEPARADO de `ParticipantesValidator` (que solo comprueba
 * existencia) — no lo modifica, no comparte su caché, no cambia su
 * comportamiento. Se agrega como un validador adicional al motor.
 *
 * Mecanismo declarativo: una columna declara `'comparar_con_participante'
 * => 'primer_nombre'` (o `'primer_apellido'`). Para resolver el documento
 * de la fila, busca en la MISMA hoja la columna que declare
 * `'participante_ref' => 'num_documento'` (el mismo mecanismo que ya usa
 * ParticipantesValidator) — no inventa un segundo lugar para esa
 * información.
 *
 * Decisiones tomadas explícitamente con el usuario (Sprint 4N, evidencia
 * real sobre las 3.220 filas de "Inscritos" que sí existen en el maestro):
 *
 * - Comparación EXACTA tras `trim()` únicamente — el mismo criterio que ya
 *   usan `ConsistencyValidator::buildKey()` y
 *   `ParticipantesValidator::normalizar()`. No se ignoran mayúsculas ni
 *   tildes. Esto significa que ~8% de las coincidencias reales (150 por
 *   tildes que el maestro no tiene + 113 por la corrupción de codificación
 *   ya documentada en Sprint 4F) se reportarán como "diferente" — es una
 *   consecuencia conocida y aceptada, no un error de esta implementación.
 * - Cuando el maestro tiene VARIOS registros para el mismo documento con
 *   valores contradictorios (44 documentos reales confirmados), se acepta
 *   si CUALQUIERA de esos registros coincide con el archivo — no se elige
 *   arbitrariamente "el primero". Si ninguno coincide, el mensaje de error
 *   lista todos los valores distintos encontrados en el maestro, para no
 *   afirmar un único "valor correcto" que no existe.
 *
 * Si el documento no existe en el maestro, `ParticipantesValidator` ya
 * reporta `PARTICIPANTE_NO_ENCONTRADO` — este validador no agrega un
 * segundo error redundante para esa misma fila.
 *
 * IMPORTANTE — coincidencia CONJUNTA, no por campo aislado (corrección
 * posterior a la verificación de esta lógica): "cualquiera de esos
 * registros coincide" significa que debe existir UN ÚNICO registro del
 * maestro que coincida en TODOS los campos comparados A LA VEZ, no que
 * cada campo coincida con algún registro distinto. Ejemplo real
 * reproducido: documento con dos registros en el maestro, uno
 * "JUAN ZAMBRANO" y otro "DILAN PERTUZ"; un archivo con "JUAN PERTUZ" no
 * corresponde a NINGUNO de los dos participantes reales, aunque "JUAN"
 * coincida con el primero y "PERTUZ" con el segundo por separado — debe
 * rechazarse. Validar cada campo de forma independiente (como hacía una
 * versión anterior de este método) dejaba pasar exactamente este caso.
 *
 * INC-003-A (decisión D2 del propietario, sustituye el criterio exacto del
 * Sprint 4N): la comparación ignora mayúsculas, tildes y espacios sobrantes
 * (`MaestroParticipantesConsulta::normalizar()`), sin coincidencias
 * aproximadas ni parciales y sin modificar el archivo ni el maestro. Los
 * registros llegan de la consulta compartida (lotes, alcance de la
 * institución de la carga + globales) y el error lleva su celda física.
 * Funciona igual en los dos modos (`obligatorio` y `si_existe`): si el
 * documento no está en el maestro, nunca genera error de nombre o apellido.
 */
class ParticipanteDatosValidator implements ValidatorInterface
{
    private const CAMPOS_COMPARABLES = ['primer_nombre', 'primer_apellido'];

    private const ETIQUETAS = [
        'primer_nombre' => 'primer nombre',
        'primer_apellido' => 'primer apellido',
    ];

    private const CODIGOS = [
        'primer_nombre' => 'PARTICIPANTE_NOMBRE_DIFERENTE',
        'primer_apellido' => 'PARTICIPANTE_APELLIDO_DIFERENTE',
    ];

    private readonly MaestroParticipantesConsulta $maestro;

    public function __construct(?MaestroParticipantesConsulta $maestro = null, private readonly ?MapaColumnas $mapa = null)
    {
        $this->maestro = $maestro ?? new MaestroParticipantesConsulta();
    }

    public function validate(array $data, array $definition, PrevalidationResult $result): void
    {
        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {
            $sheetName = $sheetDefinition['name'] ?? null;

            if ($sheetName === null || !array_key_exists($sheetName, $data)) {
                continue;
            }

            $columns = $sheetDefinition['columns'] ?? [];
            $columnaDocumento = $this->columnaDocumento($columns);
            $columnasComparar = $this->columnasComparar($columns);

            if ($columnaDocumento === null || $columnasComparar === []) {
                continue;
            }

            // Una sola lectura por lotes para toda la hoja (compartida con ParticipantesValidator).
            $this->maestro->cargarDocumentos(array_map(static fn ($fila) => $fila[$columnaDocumento] ?? null, $data[$sheetName]));

            foreach ($data[$sheetName] as $index => $fila) {
                $this->validarFila($fila, $index + 2, $sheetName, $columnaDocumento, $columnasComparar, $result);
            }
        }
    }

    /**
     * @param array<string, mixed> $fila
     * @param array<string, string> $columnasComparar nombre de columna => campo de participantes
     */
    private function validarFila(
        array $fila,
        int $excelRow,
        string $sheetName,
        string $columnaDocumento,
        array $columnasComparar,
        PrevalidationResult $result
    ): void {
        $documento = self::normalizar($fila[$columnaDocumento] ?? null);

        // Documento vacío: responsabilidad de CompletenessValidator. Nunca
        // intentamos resolver un participante sin documento.
        if ($documento === null) {
            return;
        }

        $registros = $this->maestro->registros($documento);

        // Documento inexistente en el maestro: ParticipantesValidator ya
        // reporta PARTICIPANTE_NO_ENCONTRADO para esta misma fila/columna.
        // No hay ningún nombre/apellido con el que comparar.
        if ($registros === []) {
            return;
        }

        // Solo las columnas comparables que realmente tienen valor en esta
        // fila (un valor vacío es responsabilidad de CompletenessValidator,
        // no se compara contra el maestro).
        $comparaciones = [];

        foreach ($columnasComparar as $columnName => $campoParticipante) {
            $valorArchivo = self::normalizar($fila[$columnName] ?? null);

            if ($valorArchivo === null) {
                continue;
            }

            $comparaciones[$columnName] = ['campo' => $campoParticipante, 'valor' => $valorArchivo];
        }

        if ($comparaciones === []) {
            return;
        }

        // 1) ¿Existe UN ÚNICO registro del maestro que coincida en TODOS
        // los campos comparados a la vez? Si sí, la fila es válida —
        // corresponde de verdad al mismo participante.
        foreach ($registros as $registro) {
            if ($this->registroCoincideEnTodo($registro, $comparaciones)) {
                return;
            }
        }

        // 2) Ningún registro coincide en conjunto. Para cada campo
        // comparado, se determina si coincide con ALGÚN registro de forma
        // aislada — sirve para distinguir el caso simple ("este campo no
        // coincide con nada") del caso de documento con varios registros
        // contradictorios donde cada campo, por separado, SÍ aparece en
        // algún registro, pero nunca los dos juntos en el mismo
        // participante real (ver docblock de la clase). En ambos casos el
        // resultado debe ser negativo; la diferencia es solo qué columnas
        // se reportan.
        $coincideAislado = [];
        $valoresPorColumna = [];

        foreach ($comparaciones as $columnName => $datos) {
            $valoresMaestro = [];
            $coincide = false;

            foreach ($registros as $registro) {
                $valorMaestro = self::normalizar($registro[$datos['campo']] ?? null);

                if ($valorMaestro === null) {
                    continue;
                }

                // El mensaje muestra el valor tal como está en el maestro (sin normalizar).
                $valoresMaestro[$valorMaestro] = trim((string) $registro[$datos['campo']]);

                if ($valorMaestro === $datos['valor']) {
                    $coincide = true;
                }
            }

            $coincideAislado[$columnName] = $coincide;
            $valoresPorColumna[$columnName] = array_values($valoresMaestro);
        }

        $todosCoincidenAislados = !in_array(false, $coincideAislado, true);

        foreach ($comparaciones as $columnName => $datos) {
            // Si cada campo coincide con ALGÚN registro por separado pero
            // ninguno coincide en conjunto, se reportan TODOS los campos
            // comparados: no se puede certificar ninguno como verificado
            // contra un participante real coherente. Si no es ese caso,
            // se reporta únicamente el/los campo(s) que de verdad no
            // coinciden con nada (comportamiento simple ya probado).
            if (!$todosCoincidenAislados && $coincideAislado[$columnName]) {
                continue;
            }

            $this->reportarDiferencia(
                $result,
                $sheetName,
                $excelRow,
                $columnName,
                $fila[$columnName] ?? null,
                $datos['campo'],
                $valoresPorColumna[$columnName]
            );
        }
    }

    /**
     * @param array<string, mixed> $registro
     * @param array<string, array{campo: string, valor: string}> $comparaciones
     */
    private function registroCoincideEnTodo(array $registro, array $comparaciones): bool
    {
        foreach ($comparaciones as $datos) {
            $valorMaestro = self::normalizar($registro[$datos['campo']] ?? null);

            if ($valorMaestro !== $datos['valor']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $valoresMaestro
     */
    private function reportarDiferencia(
        PrevalidationResult $result,
        string $sheetName,
        int $excelRow,
        string $columnName,
        mixed $valorOriginal,
        string $campoParticipante,
        array $valoresMaestro
    ): void {
        $etiqueta = self::ETIQUETAS[$campoParticipante];
        $listaValores = implode(', ', array_map(static fn (string $v): string => '"' . $v . '"', $valoresMaestro));

        $result->addError(new ValidationError(
            code: self::CODIGOS[$campoParticipante],
            category: 'participante',
            severity: 'error',
            sheet: $sheetName,
            row: $excelRow,
            column: $columnName,
            value: $valorOriginal,
            cell: $this->mapa?->celda($sheetName, $columnName, $excelRow),
            message: "El {$etiqueta} ({$columnName}) no coincide con el registrado en el maestro de Participantes para este documento (valor(es) en el maestro: {$listaValores})."
        ));
    }

    /**
     * @param list<array<string, mixed>> $columns
     */
    private function columnaDocumento(array $columns): ?string
    {
        foreach ($columns as $columna) {
            if (($columna['participante_ref'] ?? null) === 'num_documento') {
                return $columna['name'] ?? null;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return array<string, string> nombre de columna => campo de participantes
     */
    private function columnasComparar(array $columns): array
    {
        $resultado = [];

        foreach ($columns as $columna) {
            $campo = $columna['comparar_con_participante'] ?? null;
            $nombre = $columna['name'] ?? null;

            if ($nombre !== null && in_array($campo, self::CAMPOS_COMPARABLES, true)) {
                $resultado[$nombre] = $campo;
            }
        }

        return $resultado;
    }

    /** Forma de comparación aprobada (D2): una sola implementación para documento y nombres. */
    private static function normalizar(mixed $valor): ?string
    {
        return MaestroParticipantesConsulta::normalizar($valor);
    }
}
