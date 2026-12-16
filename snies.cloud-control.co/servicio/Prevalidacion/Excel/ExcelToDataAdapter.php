<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

/**
 * Transforma la estructura plana entregada por ExcelReader (encabezados +
 * filas posicionales) en el formato asociativo que espera
 * Servicio\Prevalidacion\PrevalidationEngine::validate():
 *
 *     ['HOJA' => [['COLUMNA' => valor, ...], ...], ...]
 *
 * No depende de PhpSpreadsheet ni de ningún validador: solo trabaja con
 * arrays planos. Esto mantiene al motor de prevalidación completamente
 * desacoplado de la librería de lectura de Excel — el motor nunca sabe
 * que PhpSpreadsheet existe.
 *
 * Soporta opcionalmente una definición de plantilla (Sprint 4D) para que
 * una columna declare `'read_as' => 'text'`: el valor crudo que entregó
 * ExcelReader (que puede llegar como int/float cuando la celda de Excel es
 * numérica con formato General — ver ExcelReader) se convierte a su
 * representación textual exacta, SIN alterar ninguna otra columna. Esto es
 * deliberadamente local a este adaptador: ExcelReader sigue devolviendo el
 * tipo nativo de PhpSpreadsheet para todas las columnas, y una definición
 * ausente (`$definicion = null`, el valor por defecto) reproduce
 * exactamente el comportamiento anterior a este sprint.
 */
class ExcelToDataAdapter
{
    /**
     * @param array<string, array{headers: list<string>, rows: list<list<mixed>>}> $hojasCrudas
     * @param array{sheets?: list<array{name?: string, columns?: list<array{name?: string, read_as?: string}>}>}|null $definicion
     * @return array<string, array<int, array<string, mixed>>> Por hoja, clave = índice original de fila (0-based, puede tener huecos — ver `adaptarHoja()`).
     */
    public function adapt(array $hojasCrudas, ?array $definicion = null): array
    {
        $columnasTexto = $this->indexarColumnasTexto($definicion);
        $columnasFecha = $this->indexarColumnasFecha($definicion);
        $datos = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $datos[$nombreHoja] = $this->adaptarHoja(
                $hoja['headers'],
                $hoja['rows'],
                $columnasTexto[$nombreHoja] ?? [],
                $columnasFecha[$nombreHoja] ?? [],
                $hoja[ExcelReader::CLAVE_FECHAS_FORMATO_NO_PERMITIDO] ?? [],
                $hoja[ExcelReader::CLAVE_FECHAS_FORMATO_CORTO] ?? []
            );
        }

        return $datos;
    }

    /**
     * INC-004-C: columnas de cada hoja con `type => 'date'` (las únicas que
     * exigen el formato documental día/mes/año: día y mes con uno o dos dígitos y año
     * con cuatro, con barra o guion uniforme; INC-009). El valor indica si la columna
     * admite además el formato integrado n.º 14 (`formato_corto_excel`, INC-PROD-001).
     *
     * @return array<string, array<string, bool>>
     */
    private function indexarColumnasFecha(?array $definicion): array
    {
        $indice = [];

        foreach ($definicion['sheets'] ?? [] as $hoja) {
            foreach ($hoja['columns'] ?? [] as $columna) {
                if (isset($hoja['name'], $columna['name']) && ($columna['type'] ?? null) === 'date') {
                    $indice[$hoja['name']][$columna['name']] = ($columna['formato_corto_excel'] ?? false) === true;
                }
            }
        }

        return $indice;
    }

    /**
     * Construye, por hoja, el conjunto de nombres de columna cuya
     * definición declara `'read_as' => 'text'`. Cualquier otra clave de la
     * definición (`type`, `required`, `max_length`, `relations`, ...) se
     * ignora aquí: no es responsabilidad de este adaptador, igual que ya
     * ocurre en los validadores (que leen la definición con `?? []`/`?? false`).
     *
     * @param array{sheets?: list<array{name?: string, columns?: list<array{name?: string, read_as?: string}>}>}|null $definicion
     * @return array<string, array<string, true>>
     */
    private function indexarColumnasTexto(?array $definicion): array
    {
        if ($definicion === null) {
            return [];
        }

        $indice = [];

        foreach ($definicion['sheets'] ?? [] as $hoja) {
            $nombreHoja = $hoja['name'] ?? null;

            if ($nombreHoja === null) {
                continue;
            }

            foreach ($hoja['columns'] ?? [] as $columna) {
                if (($columna['name'] ?? null) !== null && ($columna['read_as'] ?? null) === 'text') {
                    $indice[$nombreHoja][$columna['name']] = true;
                }
            }
        }

        return $indice;
    }

    /**
     * Sprint corrector "Precisión de filas y robustez de metadata": la
     * clave de `$registros` ya NO se reasigna secuencialmente (`[] =`) —
     * se conserva el índice ORIGINAL de `$filas` (0-based, relativo a la
     * primera fila de datos tras el encabezado — ver `ExcelReader::leerHoja()`).
     *
     * Por qué: antes, si una fila intermedia era completamente vacía y se
     * descartaba (`filaVacia()`), todas las filas posteriores "se corrían"
     * un puesto en el array resultante. Cada validador calcula la fila de
     * Excel como `$index + 2` a partir de la clave que recorre con
     * `foreach ($rows as $index => $row)` — con el array reindexado, esa
     * cuenta quedaba desalineada respecto a la fila real del archivo para
     * toda fila posterior a un hueco. Auditado y reproducido antes de este
     * cambio (ver docblock de `UniqueCodeValidator`).
     *
     * Conservar la clave original es el cambio MÍNIMO: ningún validador
     * que ya hace `foreach ($rows as $index => $row) { $excelRow = $index
     * + 2; ... }` (CompletenessValidator, FormatValidator,
     * UniqueCodeValidator, ConsistencyValidator, ParticipantesValidator,
     * ParticipanteDatosValidator, PeriodoValidator) necesita ningún
     * cambio: PHP conserva el orden de inserción de un array
     * independientemente de sus claves, así que `foreach` sigue
     * recorriendo las filas en el mismo orden real de siempre, solo que
     * ahora con la clave correcta. Los ÚNICOS dos lugares de todo el
     * motor que asumían una lista contigua de base 0 eran
     * `StructureValidator::validate()` y
     * `StrictStructureValidator::validate()`, que usaban `$rows[0]` como
     * "una fila cualquiera para leer los encabezados" — se corrigieron
     * para tomar la primera fila realmente presente sin asumir que su
     * clave es 0 (ver sus propios docblocks).
     *
     * @param list<string> $encabezados
     * @param list<list<mixed>> $filas
     * @param array<string, true> $columnasTexto Nombres de columna de esta hoja con read_as=text.
     * @param array<string, bool> $columnasFecha INC-004-C: columnas de tipo fecha (ver `indexarColumnasFecha()`).
     * @param array<int, array<int, string>> $fechasNoPermitidas INC-004-C: fechas nativas cuyo formato de
     *        celda no es día/mes/año con año de cuatro dígitos (d o dd, m o mm, yyyy; INC-009) (`ExcelReader`). En una columna de tipo fecha el valor
     *        llega con esa evidencia, para que FormatValidator lo rechace; en las demás columnas no cambia.
     * @param array<int, array<int, bool>> $fechasCortas INC-PROD-001: celdas con el formato integrado n.º 14
     *        (`ExcelReader::CLAVE_FECHAS_FORMATO_CORTO`). En una columna que lo admite, la fecha nativa conserva la fecha
     *        real ya entregada; una fórmula, hora o número que no es fecha llega con esa evidencia, para que se rechace
     *        en lugar de interpretar su texto visible (mes/día). En las demás columnas no cambia nada.
     * @return array<int, array<string, mixed>> Clave = índice original de fila (0-based); puede tener huecos.
     */
    private function adaptarHoja(array $encabezados, array $filas, array $columnasTexto, array $columnasFecha = [], array $fechasNoPermitidas = [], array $fechasCortas = []): array
    {
        $registros = [];

        foreach ($filas as $indiceOriginal => $fila) {
            if ($this->filaVacia($fila)) {
                continue;
            }

            $registro = [];

            foreach ($encabezados as $indice => $encabezado) {
                if ($encabezado === null || $encabezado === '') {
                    continue;
                }

                $valor = $fila[$indice] ?? null;

                $admiteCorta = $columnasFecha[(string) $encabezado] ?? null;
                $corta = $admiteCorta ? ($fechasCortas[$indiceOriginal][$indice] ?? null) : null;

                if ($corta === false) {
                    $valor .= ' (celda con el formato integrado n.º 14 de Excel que contiene una fórmula, una hora o un número que no es una fecha)';
                } elseif ($corta === null && $admiteCorta !== null && isset($fechasNoPermitidas[$indiceOriginal][$indice])) {
                    $valor = $fechasNoPermitidas[$indiceOriginal][$indice];
                }

                if (isset($columnasTexto[(string) $encabezado])) {
                    $valor = $this->convertirATexto($valor);
                }

                $registro[(string) $encabezado] = $valor;
            }

            $registros[$indiceOriginal] = $registro;
        }

        return $registros;
    }

    /**
     * Convierte un valor numérico nativo (int/float, como los entrega
     * ExcelReader para celdas de Excel numéricas con formato General) a su
     * representación textual EXACTA, sin notación científica.
     *
     * - null y bool se dejan intactos: read_as=text no debe inventar un
     *   valor donde no lo hay (una celda vacía debe seguir pudiendo
     *   detectarse como faltante por CompletenessValidator).
     * - string se deja intacta: ya es texto (p. ej. ID_PARTICIPANTE, o un
     *   NUM_DOCUMENTO que Excel ya almacenaba como texto).
     * - int se castea directamente: exacto siempre, sin pérdida.
     * - float usa sprintf('%.0F', ...) en lugar de (string) porque
     *   (string) de un float grande o muy pequeño produce notación
     *   científica (p. ej. "1.2345E+19"), que sería un valor corrupto para
     *   un identificador. IMPORTANTE (ver auditoría Sprint 4D, sección
     *   "números grandes"): si el número ya perdió precisión al ser leído
     *   por PhpSpreadsheet como float de 64 bits (identificadores de más
     *   de ~15-17 dígitos guardados como celda NUMÉRICA en Excel, no como
     *   texto), esa pérdida ya ocurrió antes de que este método se
     *   ejecute y NO puede recuperarse aquí. Esta conversión solo
     *   garantiza no introducir una segunda pérdida (notación científica)
     *   encima de la primera.
     */
    private function convertirATexto(mixed $valor): mixed
    {
        if ($valor === null || is_bool($valor) || is_string($valor)) {
            return $valor;
        }

        if (is_int($valor)) {
            return (string) $valor;
        }

        if (is_float($valor)) {
            return sprintf('%.0F', $valor);
        }

        return $valor;
    }

    private function filaVacia(array $fila): bool
    {
        foreach ($fila as $valor) {
            if ($valor !== null && $valor !== '') {
                return false;
            }
        }

        return true;
    }
}
