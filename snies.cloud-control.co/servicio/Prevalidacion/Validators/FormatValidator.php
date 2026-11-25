<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

class FormatValidator implements ValidatorInterface
{
    /**
     * Sprint 3D: con `$mapa` (lo pasa `PrevalidacionController`), la celda
     * de cada error sale EXCLUSIVAMENTE de la posición física real del
     * encabezado (`MapaColumnas`); si el mapa no puede identificarla
     * inequívocamente, la celda queda null — nunca se recurre a la
     * posición adaptada. Sin `$mapa` (llamadas anteriores), se conserva el
     * cálculo previo por posición adaptada, con su limitación documentada
     * en `referenciaCelda()`. Solo cambia la coordenada: validaciones,
     * códigos y mensajes son los mismos.
     */
    public function __construct(private readonly ?MapaColumnas $mapa = null)
    {
    }

    public function validate(
        array $data,
        array $definition,
        PrevalidationResult $result
    ): void {
        $sheetDefinitions = $definition['sheets'] ?? [];

        foreach ($sheetDefinitions as $sheetDefinition) {

            $sheetName = $sheetDefinition['name'];

            if (!array_key_exists($sheetName, $data)) {
                continue;
            }

            $rows = $data[$sheetName];

            if (empty($rows)) {
                continue;
            }

            $columns = $sheetDefinition['columns'] ?? [];

            foreach ($rows as $index => $row) {

                $excelRow = $index + 2;
                $posicionesColumna = array_flip(array_keys($row));

                foreach ($columns as $columnDefinition) {

                    $columnName = $columnDefinition['name'];

                    if (!array_key_exists($columnName, $row)) {
                        continue;
                    }

                    $value = $row[$columnName];
                    $celda = $this->mapa !== null
                        ? $this->mapa->celda($sheetName, $columnName, $excelRow)
                        : $this->referenciaCelda($posicionesColumna[$columnName] ?? null, $excelRow);

                    /*
                     * Los valores vacíos son responsabilidad de
                     * CompletenessValidator, que decide si son un error
                     * según la obligatoriedad real de la columna. Un valor
                     * compuesto ÚNICAMENTE por espacios (p. ej. " ") no es
                     * texto con un problema de formato: no hay ningún
                     * carácter visible que "formatear" — equivale a estar
                     * vacío, igual que null o "" (Sprint 4H.2: se
                     * confirmó con datos reales que este era exactamente
                     * el caso de SEGUNDO_NOMBRE, un campo opcional según
                     * el comentario real de la plantilla oficial — ver
                     * InscritosTemplate).
                     */
                    if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
                        continue;
                    }

                    /*
                     * 1. Espacios al inicio o al final
                     */
                    if (is_string($value) && trim($value) !== $value) {

                        $result->addError(
                            new ValidationError(
                                code: 'FORMAT_UNNECESSARY_SPACES',
                                category: 'formato',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: $this->mensajeEspacios($columnName, $value),
                                cell: $celda,
                            )
                        );
                    }

                    /*
                     * 2. Longitud máxima
                     */
                    if (
                        isset($columnDefinition['max_length']) &&
                        is_string($value) &&
                        mb_strlen($value) > $columnDefinition['max_length']
                    ) {
                        $maxLength = $columnDefinition['max_length'];

                        $result->addError(
                            new ValidationError(
                                code: 'FORMAT_MAX_LENGTH',
                                category: 'formato',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo {$columnName} supera la longitud máxima de {$maxLength} caracteres.",
                                cell: $celda,
                            )
                        );
                    }

                    /*
                     * 3. Tipo de dato
                     */
                    $type = $columnDefinition['type'] ?? 'string';

                    $this->validateType(
                        $value,
                        $type,
                        $sheetName,
                        $excelRow,
                        $columnName,
                        $result,
                        $celda,
                        $columnDefinition,
                    );

                    /*
                     * 4. Valores permitidos
                     */
                    if (isset($columnDefinition['allowed_values'])) {

                        $allowedValues = $columnDefinition['allowed_values'];

                        if (!in_array($value, $allowedValues, true)) {

                            $result->addError(
                                new ValidationError(
                                    code: 'FORMAT_INVALID_VALUE',
                                    category: 'formato',
                                    severity: 'error',
                                    sheet: $sheetName,
                                    row: $excelRow,
                                    column: $columnName,
                                    value: $value,
                                    message: "El valor del campo {$columnName} no está dentro de los valores permitidos.",
                                    cell: $celda,
                                )
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $columnDefinition Definición completa de la columna
     *        (Sprint 4L): solo se usa para leer `allow_spaces`/`allow_hyphens`
     *        cuando `type === 'alphabetic'`; los demás tipos la ignoran.
     */
    private function validateType(
        mixed $value,
        string $type,
        string $sheetName,
        int $row,
        string $column,
        PrevalidationResult $result,
        ?string $cell = null,
        array $columnDefinition = [],
    ): void {
        $valid = match ($type) {

            'string' => is_string($value),

            'integer' => $this->isInteger($value),

            'decimal' => $this->isDecimal($value),

            'date' => $this->isDate($value),

            'alphabetic' => $this->esAlfabetico(
                $value,
                (bool) ($columnDefinition['allow_spaces'] ?? false),
                (bool) ($columnDefinition['allow_hyphens'] ?? false),
            ),

            'digits' => $this->esSoloDigitos($value),

            default => true,
        };

        if (!$valid) {

            $result->addError(
                new ValidationError(
                    code: 'FORMAT_INVALID_TYPE',
                    category: 'formato',
                    severity: 'error',
                    sheet: $sheetName,
                    row: $row,
                    column: $column,
                    value: $value,
                    message: "El campo {$column} no tiene el tipo de dato esperado: {$type}.",
                    cell: $cell,
                )
            );
        }
    }

    /**
     * Mensaje específico según qué lado del valor tiene espacios, en vez
     * de un mensaje genérico "contiene espacios al inicio o al final"
     * (Sprint 4H.1). Solo se llama cuando el valor SÍ tiene contenido
     * visible además de los espacios — un valor compuesto únicamente por
     * espacios ya se descarta antes (ver Sprint 4H.2), por eso ese caso ya
     * no se contempla aquí.
     */
    private function mensajeEspacios(string $columnName, string $value): string
    {
        $tieneEspacioInicio = $value !== ltrim($value);
        $tieneEspacioFin = $value !== rtrim($value);

        if ($tieneEspacioInicio && $tieneEspacioFin) {
            return "El campo {$columnName} contiene espacios al inicio y al final.";
        }

        if ($tieneEspacioInicio) {
            return "El campo {$columnName} contiene un espacio al inicio.";
        }

        return "El campo {$columnName} contiene un espacio al final.";
    }

    /**
     * Referencia de celda estilo Excel (p. ej. "F3"), calculada a partir
     * de la posición REAL de la columna dentro de la fila ya adaptada
     * (que preserva el orden de los encabezados del archivo — ver
     * ExcelToDataAdapter) y el número de fila de Excel. No depende de
     * PhpSpreadsheet (FormatValidator, como todos los validadores, no
     * debe conocer la librería de lectura — ver docblock de ExcelReader).
     *
     * Limitación conocida y documentada: si el archivo real tuviera una
     * columna con encabezado vacío ANTES de esta columna, ExcelToDataAdapter
     * la descarta (ver adaptarHoja()) y la posición aquí calculada quedaría
     * desplazada respecto a la columna real de Excel. No se ha observado
     * este caso en ningún archivo real auditado hasta ahora.
     *
     * Sprint 3D: solo se usa cuando el validador se construye SIN
     * `MapaColumnas` (compatibilidad con llamadas anteriores). El flujo
     * real de prevalidación siempre pasa el mapa, que no tiene esta
     * limitación.
     */
    private function referenciaCelda(?int $posicionColumnaBase0, int $excelRow): ?string
    {
        if ($posicionColumnaBase0 === null) {
            return null;
        }

        return $this->letraColumna($posicionColumnaBase0) . $excelRow;
    }

    private function letraColumna(int $indiceBase0): string
    {
        $n = $indiceBase0 + 1;
        $letra = '';

        while ($n > 0) {
            $n--;
            $letra = chr(65 + ($n % 26)) . $letra;
            $n = intdiv($n, 26);
        }

        return $letra;
    }

    private function isInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_INT) !== false;
        }

        return false;
    }

    private function isDecimal(mixed $value): bool
    {
        return is_int($value)
            || is_float($value)
            || (
                is_string($value)
                && is_numeric($value)
            );
    }

    /**
     * Formatos de fecha autorizados (Sprint 4K): dd/mm/aaaa y dd-mm-aaaa.
     * NO se usa `strtotime()`: interpreta fechas ambiguas como mm/dd/aaaa
     * (formato estadounidense), lo que invierte día/mes en silencio para
     * cualquier fecha con día ≤ 12 (verificado en la auditoría Sprint 4J:
     * "03/02/1995" → strtotime la interpretaba como 2 de marzo, no 3 de
     * febrero) y rechaza fechas válidas con día > 12.
     */
    private function isDate(mixed $value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        // Verificación de formato ESTRICTA antes de intentar interpretar:
        // exactamente 2 dígitos de día, 2 de mes, 4 de año, con el MISMO
        // separador autorizado (/ o -) en ambas posiciones. Esto se hace
        // aparte de DateTime::createFromFormat() porque, verificado
        // empíricamente, éste acepta en silencio variantes que no son
        // "dd/mm/aaaa": un año de 2 dígitos como "15/03/95" se interpreta
        // como el año 95 (no 1995, sin ningún warning/error), y un día o
        // mes de un solo dígito como "5/3/1995" también se acepta sin
        // aviso. Ninguna de las dos es el formato autorizado.
        if (preg_match('/^(\d{2})(\/|-)(\d{2})\2(\d{4})$/', $value, $coincidencia) !== 1) {
            return false;
        }

        $formato = $coincidencia[2] === '/' ? 'd/m/Y' : 'd-m-Y';

        // El prefijo "!" resetea los componentes no indicados por el
        // formato (hora, minuto, segundo) a los del 1970-01-01 00:00:00,
        // en vez de heredar la fecha/hora actual del servidor — evita que
        // el resultado dependa del momento en que se ejecuta la validación.
        $fecha = \DateTime::createFromFormat('!' . $formato, $value);
        $errores = \DateTime::getLastErrors();

        if ($fecha === false) {
            return false;
        }

        // DateTime::createFromFormat() NO devuelve false para una fecha
        // inexistente como "31/02/1995": la normaliza en silencio a otra
        // fecha real (verificado: "31/02/1995" -> 1995-03-03) y reporta la
        // anomalía únicamente a través de getLastErrors(). Por eso la
        // comprobación del valor de retorno por sí sola es insuficiente.
        if ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0)) {
            return false;
        }

        return true;
    }

    /**
     * FT-02 (Sprint 4L): `type: 'alphabetic'` — admite únicamente letras
     * del alfabeto español (incluidas ñ/Ñ y las 5 vocales acentuadas), sin
     * dígitos ni puntuación, salvo que la propia columna autorice
     * explícitamente espacios y/o guiones con `allow_spaces`/`allow_hyphens`
     * (ambas `false` por defecto — "admitir X únicamente cuando la
     * configuración del campo lo autorice"). Es un tipo NUEVO y distinto
     * de `'string'` (que sigue aceptando cualquier texto): declarar
     * `type: 'string'` en una columna existente no se ve afectado por
     * este cambio.
     */
    private function esAlfabetico(mixed $value, bool $permitirEspacios, bool $permitirGuiones): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $clase = 'a-zA-ZáéíóúÁÉÍÓÚñÑ';

        if ($permitirEspacios) {
            $clase .= ' ';
        }

        if ($permitirGuiones) {
            $clase .= '\-';
        }

        return preg_match('/^[' . $clase . ']+$/u', $value) === 1;
    }

    /**
     * FT-03 (Sprint 4L): `type: 'digits'` — exige `^[0-9]+$` exacto (sin
     * signo, sin separador decimal ni de miles, sin espacios internos).
     * Es un tipo NUEVO, deliberadamente separado de `'integer'`: el tipo
     * `integer` existente usa `filter_var(..., FILTER_VALIDATE_INT)`, que
     * ACEPTA un signo negativo ("-5") y RECHAZA un cero a la izquierda
     * como texto ("05001" → false, verificado en la auditoría Sprint 4J)
     * — exactamente lo opuesto de lo que FT-03 exige. Cambiar la
     * semántica de `integer` habría alterado AÑO/SEMESTRE en
     * `InscritosTemplate`, que ya lo usan; por eso esto es un tipo
     * separado, no una modificación de `isInteger()`.
     *
     * Acepta tanto un string ("00123") como un int nativo nunca negativo
     * que llegue sin pasar por `read_as: text` — en ambos casos se compara
     * la representación en texto contra la regex, SIN convertir el valor
     * a entero en ningún punto (no se pierde el cero a la izquierda
     * porque nunca se intenta "normalizar" el valor, solo se verifica su
     * forma). Un `float` se rechaza siempre: un valor con parte decimal
     * nunca puede ser "solo dígitos".
     */
    private function esSoloDigitos(mixed $value): bool
    {
        if (!is_string($value) && !is_int($value)) {
            return false;
        }

        return preg_match('/^[0-9]+$/', (string) $value) === 1;
    }
}
