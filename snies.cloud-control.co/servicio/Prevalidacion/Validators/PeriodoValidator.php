<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\Excel\MapaColumnas;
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
 * columna, esta clase no hace nada con esa plantilla. Desde el Sprint 3B,
 * quien declara `periodo_ref` en las columnas con encabezado exacto
 * `AÑO`/`SEMESTRE` de toda plantilla (curada o automática, salvo las
 * exclusiones históricas aprobadas) es `ReglasNegocioDefinicion`.
 *
 * El periodo esperado (`$periodoAnio`/`$periodoSemestre`) se recibe por
 * constructor, no se consulta por fila: el periodo es UNO SOLO para toda
 * la carga — `cargas.periodo_id`, resuelto por
 * `CargaService::encontrarConDetalle()` antes de construir el motor. Cada
 * carga se valida contra el periodo que se seleccionó al crearla (aunque
 * haya varios periodos activos, o aunque ese periodo se haya desactivado
 * después): no se reafirma aquí que siga `activo`.
 *
 * Sprint 3B — reglas por valor INFORMADO (un valor vacío sigue siendo
 * responsabilidad exclusiva de `CompletenessValidator` según la
 * obligatoriedad original de la columna):
 * - AÑO: solo dígitos (`^[0-9]+$`) tras el recorte de espacios existente
 *   (los espacios sobrantes ya los reporta `FormatValidator`). Si no,
 *   `PERIODO_ANIO_NO_ENTERO` (categoría formato) y NO se compara.
 * - SEMESTRE: exactamente "1" o "2". Si no ("0", "3", "01", "1.0", "A"),
 *   `PERIODO_SEMESTRE_INVALIDO` (categoría formato) y NO se compara.
 * - Representación válida pero distinta del periodo:
 *   `PERIODO_ANIO_NO_CORRESPONDE`/`PERIODO_SEMESTRE_NO_CORRESPONDE`.
 * - Una columna curada que ya declara `type => 'integer'` (p. ej.
 *   `relacion`, `inscritos`) y cuyo valor no supera ese tipo ya recibió
 *   `FORMAT_INVALID_TYPE` de `FormatValidator`: no se emite un segundo
 *   error de formato por la misma causa ni se compara.
 * - Sin periodo conocido para la carga y con algún valor informado: la
 *   regla no puede ejecutarse y eso NO se omite en silencio — se emite un
 *   único `PERIODO_CONTEXTO_NO_DISPONIBLE` por hoja y campo.
 *
 * Celda Excel (Sprint 3D): los errores por fila la reciben solo cuando se
 * pasa `MapaColumnas` (posición física real del encabezado); sin mapa, o
 * si el mapa no puede identificarla, queda null y el error se identifica
 * por hoja, fila real y encabezado. `PERIODO_CONTEXTO_NO_DISPONIBLE` no
 * corresponde a una fila concreta y nunca lleva celda.
 */
class PeriodoValidator implements ValidatorInterface
{
    private const CAMPOS_VALIDOS = ['anio', 'semestre'];

    private const ETIQUETAS = [
        'anio' => 'año',
        'semestre' => 'semestre',
    ];

    private const CODIGOS_CORRESPONDENCIA = [
        'anio' => 'PERIODO_ANIO_NO_CORRESPONDE',
        'semestre' => 'PERIODO_SEMESTRE_NO_CORRESPONDE',
    ];

    private const CODIGOS_FORMATO = [
        'anio' => 'PERIODO_ANIO_NO_ENTERO',
        'semestre' => 'PERIODO_SEMESTRE_INVALIDO',
    ];

    public function __construct(
        private readonly ?int $periodoAnio = null,
        private readonly ?int $periodoSemestre = null,
        private readonly ?MapaColumnas $mapa = null,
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

            $sinContextoReportado = [];

            foreach ($data[$sheetName] as $index => $fila) {
                foreach ($columnasPeriodo as $columnName => $columna) {
                    $this->validarCelda($fila, $index + 2, $sheetName, $columnName, $columna, $result, $sinContextoReportado);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $fila
     * @param array{campo: string, entero_declarado: bool} $columna
     * @param array<string, true> $sinContextoReportado
     */
    private function validarCelda(
        array $fila,
        int $excelRow,
        string $sheetName,
        string $columnName,
        array $columna,
        PrevalidationResult $result,
        array &$sinContextoReportado
    ): void {
        if (!array_key_exists($columnName, $fila)) {
            return;
        }

        $valorOriginal = $fila[$columnName];

        if (CondicionPorFila::estaVacio($valorOriginal)) {
            return;
        }

        $campo = $columna['campo'];
        $etiqueta = self::ETIQUETAS[$campo];
        $valorEsperado = $campo === 'anio' ? $this->periodoAnio : $this->periodoSemestre;

        if ($valorEsperado === null) {
            if (!isset($sinContextoReportado[$columnName])) {
                $sinContextoReportado[$columnName] = true;

                $result->addError(new ValidationError(
                    code: 'PERIODO_CONTEXTO_NO_DISPONIBLE',
                    category: 'periodo',
                    severity: 'error',
                    sheet: $sheetName,
                    column: $columnName,
                    message: "No fue posible validar el {$etiqueta} del campo {$columnName}: la carga no tiene "
                        . 'un periodo asociado. Comuníquese con el administrador.'
                ));
            }

            return;
        }

        if ($columna['entero_declarado'] && !$this->superaTipoEntero($valorOriginal)) {
            // FormatValidator ya reportó FORMAT_INVALID_TYPE por esta causa.
            return;
        }

        $valorArchivo = $campo === 'anio'
            ? $this->anioValido($valorOriginal)
            : $this->semestreValido($valorOriginal);

        $mostrado = $this->texto($valorOriginal);

        if ($valorArchivo === null) {
            $requisito = $campo === 'anio' ? 'debe contener únicamente dígitos' : 'debe ser 1 o 2';

            $result->addError(new ValidationError(
                code: self::CODIGOS_FORMATO[$campo],
                category: 'formato',
                severity: 'error',
                sheet: $sheetName,
                row: $excelRow,
                column: $columnName,
                value: $valorOriginal,
                message: "El {$etiqueta} informado en {$columnName} ({$mostrado}) no es válido: {$requisito}.",
                cell: $this->mapa?->celda($sheetName, $columnName, $excelRow),
            ));

            return;
        }

        if ($valorArchivo !== $valorEsperado) {
            $result->addError(new ValidationError(
                code: self::CODIGOS_CORRESPONDENCIA[$campo],
                category: 'periodo',
                severity: 'error',
                sheet: $sheetName,
                row: $excelRow,
                column: $columnName,
                value: $valorOriginal,
                message: "El {$etiqueta} informado ({$mostrado}) no corresponde al {$etiqueta} del periodo "
                    . "seleccionado para esta carga ({$valorEsperado}).",
                cell: $this->mapa?->celda($sheetName, $columnName, $excelRow),
            ));
        }
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return array<string, array{campo: string, entero_declarado: bool}>
     */
    private function columnasPeriodo(array $columns): array
    {
        $resultado = [];

        foreach ($columns as $columna) {
            $campo = $columna['periodo_ref'] ?? null;
            $nombre = $columna['name'] ?? null;

            if ($nombre !== null && in_array($campo, self::CAMPOS_VALIDOS, true)) {
                $resultado[$nombre] = [
                    'campo' => $campo,
                    'entero_declarado' => ($columna['type'] ?? null) === 'integer',
                ];
            }
        }

        return $resultado;
    }

    /** Solo dígitos (tras recortar espacios). Int nativo no negativo también es válido. */
    private function anioValido(mixed $valor): ?int
    {
        $texto = $this->textoRecortado($valor);

        return $texto !== null && preg_match('/^[0-9]+$/', $texto) === 1 ? (int) $texto : null;
    }

    /** Exactamente "1" o "2" (tras recortar espacios): "01", "1.0", "0", "3" no son válidos. */
    private function semestreValido(mixed $valor): ?int
    {
        $texto = $this->textoRecortado($valor);

        return $texto === '1' || $texto === '2' ? (int) $texto : null;
    }

    private function textoRecortado(mixed $valor): ?string
    {
        if (is_string($valor)) {
            return trim($valor);
        }

        if (is_int($valor)) {
            return (string) $valor;
        }

        // float, bool u otro tipo: sin representación entera exacta.
        return null;
    }

    /** Mismo criterio que `FormatValidator::isInteger()` para `type => 'integer'`. */
    private function superaTipoEntero(mixed $valor): bool
    {
        return is_int($valor) || (is_string($valor) && filter_var($valor, FILTER_VALIDATE_INT) !== false);
    }

    private function texto(mixed $valor): string
    {
        if (is_bool($valor)) {
            return $valor ? 'true' : 'false';
        }

        return is_scalar($valor) ? (string) $valor : (string) json_encode($valor);
    }
}
