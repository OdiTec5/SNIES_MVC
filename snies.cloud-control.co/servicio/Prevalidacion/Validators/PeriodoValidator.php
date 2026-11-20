<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Compara los valores informados en el archivo contra el periodo
 * seleccionado para la carga (tabla `periodos`: `anio`, `semestre`).
 *
 * Mecanismo declarativo, igual al ya usado por `ParticipanteDatosValidator`
 * (`comparar_con_participante`): una columna declara
 * `'periodo_ref' => 'anio'` o `'periodo_ref' => 'semestre'` para indicar
 * que su valor debe corresponder al periodo seleccionado. Este validador
 * NUNCA busca columnas por nombre fijo ("AÑO", "SEMESTRE") ni por el slug
 * de la plantilla: si una plantilla no declara `periodo_ref` en ninguna
 * columna, esta clase no hace nada con esa plantilla — es el mismo
 * principio de aplicabilidad que ya usan `participante_ref` y
 * `comparar_con_participante`.
 *
 * El periodo esperado (`$periodoAnio`/`$periodoSemestre`) se recibe por
 * constructor, no se consulta por fila: a diferencia del maestro de
 * Participantes (una fila por documento), el periodo es UNO SOLO para
 * toda la carga completa — ya fue resuelto por el controlador a partir de
 * `cargas.periodo_id` antes de construir el motor.
 *
 * Decisión de diseño (ver informe del sprint): no se reafirma aquí que el
 * periodo esté `activo` — `CargaController` ya exige `periodo_id` de un
 * periodo activo al crear la carga (`CargaService::buscarPeriodoActivo()`),
 * por lo que, para toda carga que llega a prevalidarse, el periodo ya fue
 * activo en el momento en que se seleccionó. Repetir esa comprobación
 * aquí sería una regla nueva no solicitada para un caso (periodo
 * desactivado DESPUÉS de crear la carga) que esta tarea no pidió resolver.
 *
 * Valores válidos de `SEMESTRE` (sección 3 del sprint: "exclusivamente 1 y
 * 2"): no se declara un `allowed_values` independiente para esto. Como
 * `PeriodoController` ya exige `in_array($semestre, [1, 2], true)` al
 * crear o editar cualquier periodo, todo `periodos.semestre` real es
 * siempre 1 o 2 — comparar el archivo contra ese valor real YA implica
 * rechazar cualquier otro valor, sin necesidad de un segundo mecanismo
 * independiente que podría divergir del primero.
 */
class PeriodoValidator implements ValidatorInterface
{
    private const CAMPOS_VALIDOS = ['anio', 'semestre'];

    private const ETIQUETAS = [
        'anio' => 'año',
        'semestre' => 'semestre',
    ];

    private const CODIGOS = [
        'anio' => 'PERIODO_ANIO_NO_CORRESPONDE',
        'semestre' => 'PERIODO_SEMESTRE_NO_CORRESPONDE',
    ];

    public function __construct(
        private readonly ?int $periodoAnio = null,
        private readonly ?int $periodoSemestre = null,
    ) {
    }

    public function validate(array $data, array $definition, PrevalidationResult $result): void
    {
        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {
            $sheetName = $sheetDefinition['name'] ?? null;

            if ($sheetName === null || !array_key_exists($sheetName, $data)) {
                continue;
            }

            $columnasPeriodo = $this->columnasPeriodo($sheetDefinition['columns'] ?? []);

            if ($columnasPeriodo === []) {
                continue;
            }

            foreach ($data[$sheetName] as $index => $fila) {
                $this->validarFila($fila, $index + 2, $sheetName, $columnasPeriodo, $result);
            }
        }
    }

    /**
     * @param array<string, mixed> $fila
     * @param array<string, string> $columnasPeriodo nombre de columna => 'anio'|'semestre'
     */
    private function validarFila(
        array $fila,
        int $excelRow,
        string $sheetName,
        array $columnasPeriodo,
        PrevalidationResult $result
    ): void {
        foreach ($columnasPeriodo as $columnName => $campo) {
            $valorEsperado = $campo === 'anio' ? $this->periodoAnio : $this->periodoSemestre;

            // Sin periodo conocido (p. ej. no se pudo resolver el contexto
            // de la carga): no se puede comparar nada, y NO se asume un
            // error — "no asumir" es tan válido para el periodo como para
            // cualquier otra evidencia.
            if ($valorEsperado === null) {
                continue;
            }

            $valorOriginal = $fila[$columnName] ?? null;
            $valorArchivo = $this->normalizarEntero($valorOriginal);

            // Vacío: responsabilidad de CompletenessValidator según la
            // obligatoriedad real de la columna. No se convierte un campo
            // opcional en obligatorio desde este validador.
            if ($valorArchivo === null) {
                continue;
            }

            if ($valorArchivo !== $valorEsperado) {
                $etiqueta = self::ETIQUETAS[$campo];

                $result->addError(new ValidationError(
                    code: self::CODIGOS[$campo],
                    category: 'periodo',
                    severity: 'error',
                    sheet: $sheetName,
                    row: $excelRow,
                    column: $columnName,
                    value: $valorOriginal,
                    message: "El {$etiqueta} informado ({$valorOriginal}) no corresponde al {$etiqueta} del periodo "
                        . "seleccionado para esta carga ({$valorEsperado})."
                ));
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return array<string, string> nombre de columna => 'anio'|'semestre'
     */
    private function columnasPeriodo(array $columns): array
    {
        $resultado = [];

        foreach ($columns as $columna) {
            $campo = $columna['periodo_ref'] ?? null;
            $nombre = $columna['name'] ?? null;

            if ($nombre !== null && in_array($campo, self::CAMPOS_VALIDOS, true)) {
                $resultado[$nombre] = $campo;
            }
        }

        return $resultado;
    }

    private function normalizarEntero(mixed $valor): ?int
    {
        if ($valor === null) {
            return null;
        }

        if (is_int($valor)) {
            return $valor;
        }

        if (is_string($valor)) {
            $texto = trim($valor);

            if ($texto === '' || filter_var($texto, FILTER_VALIDATE_INT) === false) {
                return null;
            }

            return (int) $texto;
        }

        return null;
    }
}
