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
            $controles = self::columnasDeControl($columns);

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
                    if (CondicionPorFila::estaVacio($value)) {
                        continue;
                    }

                    /*
                     * Sprint 4, regla 04: los espacios en blanco (al inicio, al
                     * final o entre palabras) ya no son un error por sí solos.
                     * Se eliminó FORMAT_UNNECESSARY_SPACES. El valor no se
                     * modifica: el resto de reglas lo evalúan tal como llega.
                     *
                     * 1. Longitud máxima: cuenta caracteres (no bytes) distintos
                     *    de espacios en blanco.
                     */
                    if (
                        isset($columnDefinition['max_length']) &&
                        is_string($value) &&
                        $this->longitudSinEspacios($value) > $columnDefinition['max_length']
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
                     * 1b. Sprint 6.6: longitud mínima documentada, contada igual
                     *     que la máxima (caracteres distintos de espacios).
                     */
                    if (
                        isset($columnDefinition['min_length']) &&
                        (is_string($value) || is_int($value)) &&
                        $this->longitudSinEspacios((string) $value) < $columnDefinition['min_length']
                    ) {
                        $minLength = $columnDefinition['min_length'];

                        $result->addError(
                            new ValidationError(
                                code: 'FORMAT_MIN_LENGTH',
                                category: 'formato',
                                severity: 'error',
                                sheet: $sheetName,
                                row: $excelRow,
                                column: $columnName,
                                value: $value,
                                message: "El campo {$columnName} debe tener al menos {$minLength} caracteres (sin contar espacios).",
                                cell: $celda,
                            )
                        );
                    }

                    /*
                     * 2. Tipo de dato
                     */
                    $type = $columnDefinition['type'] ?? 'string';
                    $tipoValido = false;

                    // Sprint 6.4: con un dominio documentado (allowed_values) el
                    // dominio, más estricto, sustituye a `digits` (un solo error).
                    if (!($type === 'digits' && isset($columnDefinition['allowed_values']))) {
                        $tipoValido = $this->validateType(
                            $value,
                            $type,
                            $sheetName,
                            $excelRow,
                            $columnName,
                            $result,
                            $celda,
                            $columnDefinition,
                            isset($controles[$columnName]),
                        );
                    }

                    /*
                     * 2b. Sprint 6.6: rango documentado (límites incluidos), solo
                     *     sobre un valor cuyo tipo ya es válido: una misma causa
                     *     no produce dos errores.
                     */
                    if ($tipoValido && in_array($type, ['digits', 'numero'], true)) {
                        $this->validarRango($value, $columnDefinition, $sheetName, $excelRow, $columnName, $result, $celda);
                    }

                    /*
                     * 3. Valores permitidos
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
                                    // INC-004-A: dominio tomado de una tabla de referencia registrada.
                                    message: isset($columnDefinition['tabla_referencia'])
                                        ? "El código de {$columnName} no existe en la tabla de referencia «{$columnDefinition['tabla_referencia']}» vigente para el periodo reportado."
                                        : "El valor del campo {$columnName} no está dentro de los valores permitidos.",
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
        bool $esDisparador = false,
    ): bool {
        $valid = match ($type) {

            'string' => is_string($value),

            'integer' => $this->isInteger($value),

            'decimal' => $this->isDecimal($value),

            // INC-004-C (D-C1): en una fecha escrita como texto se ignoran, solo para la
            // comprobación, los espacios y saltos de línea exteriores (política R04); los
            // interiores siguen siendo un error. El valor no se modifica.
            'date' => $this->isDate(
                !$esDisparador && is_string($value)
                    ? (string) preg_replace('/^' . CondicionPorFila::ESPACIOS . '+|' . CondicionPorFila::ESPACIOS . '+$/u', '', $value)
                    : $value
            ),

            'alphabetic' => $this->esAlfabetico(
                $value,
                (bool) ($columnDefinition['allow_spaces'] ?? false),
                (bool) ($columnDefinition['allow_hyphens'] ?? false),
            ),

            // D-6.4-3: espacios exteriores ignorados (R04), salvo en un disparador de
            // condiciones, que se compara de forma estricta como en CondicionPorFila.
            'digits' => $this->esSoloDigitos($value, !$esDisparador),

            // Sprint 6.6 (D-6.6-4/5): número sin signo con decimal opcional.
            'numero' => $this->partesNumericas($value, !$esDisparador) !== null,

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
                    message: match ($type) {
                        'digits' => "El campo {$column} debe contener solo dígitos (0-9), sin signos, decimales, separadores de miles, porcentajes, notación científica ni espacios internos.",
                        // INC-004-C (C5): mismo error bloqueante para fechas de texto y fechas de Excel.
                        'date' => "La fecha de {$column} debe cumplir el formato dd/mm/aaaa o dd-mm-aaaa, con dos dígitos para el día y el mes y cuatro dígitos para el año, y ser una fecha real. Si la celda es una fecha de Excel, corrija su formato de celda a dd/mm/aaaa o dd-mm-aaaa.",
                        'numero' => "El campo {$column} debe ser un número sin signo, con punto o coma como separador decimal, sin separadores de miles, exponentes, símbolos ni formatos ambiguos (p. ej. 1.234 o 1,234).",
                        default => "El campo {$column} no tiene el tipo de dato esperado: {$type}.",
                    },
                    cell: $cell,
                )
            );
        }

        return $valid;
    }

    /** Caracteres UTF-8 (no bytes) que no son espacios en blanco: "DE LA CRUZ" = 8. */
    private function longitudSinEspacios(string $value): int
    {
        // UTF-8 inválido: preg_replace devuelve null; se cuenta el valor completo.
        return mb_strlen(preg_replace('/' . CondicionPorFila::ESPACIOS . '+/u', '', $value) ?? $value);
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
    private function esSoloDigitos(mixed $value, bool $ignorarEspaciosExteriores = false): bool
    {
        if (!is_string($value) && !is_int($value)) {
            return false;
        }

        // Sprint 6.4 (D-6.4-3): solo para la comprobación; el valor no se modifica.
        $patron = $ignorarEspaciosExteriores
            ? '/^' . CondicionPorFila::ESPACIOS . '*[0-9]+' . CondicionPorFila::ESPACIOS . '*$/u'
            : '/^[0-9]+$/';

        return preg_match($patron, (string) $value) === 1;
    }

    /**
     * Sprint 6.6 (D-6.6-5): `numero` — dígitos con un único separador decimal
     * opcional («.» o «,»), sin signo, exponente, símbolo ni separador de
     * miles. Devuelve [parte entera, parte decimal] para comparar sin
     * convertir ni usar coma flotante; null si el valor no es un número así.
     *
     * Un separador seguido de exactamente 3 dígitos tras una parte entera de
     * 1 a 3 dígitos que no empieza por 0 («1.234», «12,500») es ambiguo (miles
     * o decimales): se rechaza en lugar de interpretarlo. Política provisional
     * (D-6.6-5), no documentada expresamente por el MEN.
     *
     * @return array{0: string, 1: string}|null
     */
    private function partesNumericas(mixed $value, bool $ignorarEspaciosExteriores = false): ?array
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $e = $ignorarEspaciosExteriores ? CondicionPorFila::ESPACIOS . '*' : '';

        if (preg_match('/^' . $e . '([0-9]+)(?:[.,]([0-9]+))?' . $e . '$/u', (string) $value, $m) !== 1) {
            return null;
        }

        $entera = $m[1];
        $decimal = $m[2] ?? '';

        if (strlen($decimal) === 3 && strlen($entera) <= 3 && $entera[0] !== '0') {
            return null;
        }

        return [$entera, $decimal];
    }

    /**
     * Sprint 6.6 (D-6.6-4): `min_value`/`max_value` (enteros no negativos,
     * límites incluidos). Comparación exacta sobre el texto: la parte entera
     * se compara como cadena de dígitos y la parte decimal solo importa para
     * saber si el valor supera un máximo igual a su parte entera.
     *
     * @param array<string, mixed> $columna
     */
    private function validarRango(mixed $value, array $columna, string $hoja, int $fila, string $nombre, PrevalidationResult $result, ?string $celda): void
    {
        $partes = $this->partesNumericas($value, true);

        if ($partes === null) {
            return;
        }

        [$entera, $decimal] = $partes;
        $entera = ltrim($entera, '0') === '' ? '0' : ltrim($entera, '0');
        $conDecimales = rtrim($decimal, '0') !== '';
        $min = $columna['min_value'] ?? null;
        $max = $columna['max_value'] ?? null;

        $debajo = $min !== null && self::compararEnteros($entera, (int) $min) < 0;
        $encima = $max !== null && (self::compararEnteros($entera, (int) $max) > 0 || (self::compararEnteros($entera, (int) $max) === 0 && $conDecimales));

        if (!$debajo && !$encima) {
            return;
        }

        $result->addError(
            new ValidationError(
                code: 'FORMAT_OUT_OF_RANGE',
                category: 'formato',
                severity: 'error',
                sheet: $hoja,
                row: $fila,
                column: $nombre,
                value: $value,
                message: match (true) {
                    $min !== null && $max !== null => "El campo {$nombre} debe estar entre {$min} y {$max} (límites incluidos).",
                    $min !== null => "El campo {$nombre} debe ser mayor o igual a {$min}.",
                    default => "El campo {$nombre} debe ser menor o igual a {$max}.",
                },
                cell: $celda,
            )
        );
    }

    /** Compara una parte entera sin ceros iniciales con un entero no negativo. */
    private static function compararEnteros(string $entera, int $limite): int
    {
        $limiteTexto = (string) $limite;

        return strlen($entera) <=> strlen($limiteTexto) ?: strcmp($entera, $limiteTexto) <=> 0;
    }

    /**
     * Sprint 6.4: columnas que controlan una condición de la hoja
     * (`required_when`/`empty_when`, incluidas las partes de `todas`).
     *
     * @param list<array<string, mixed>> $columns
     * @return array<string, true>
     */
    private static function columnasDeControl(array $columns): array
    {
        $controles = [];
        $recorrer = static function (array $condicion) use (&$recorrer, &$controles): void {
            if (isset($condicion['todas']) && is_array($condicion['todas'])) {
                foreach ($condicion['todas'] as $parte) {
                    if (is_array($parte)) {
                        $recorrer($parte);
                    }
                }

                return;
            }

            if (isset($condicion['column']) && is_string($condicion['column'])) {
                $controles[$condicion['column']] = true;
            }
        };

        foreach ($columns as $columna) {
            foreach (['required_when', 'empty_when'] as $clave) {
                if (isset($columna[$clave]) && is_array($columna[$clave])) {
                    $recorrer($columna[$clave]);
                }
            }
        }

        return $controles;
    }
}
