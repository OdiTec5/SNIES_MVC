<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * Sprint 3B: único lugar donde se declaran las tres reglas de negocio de
 * este sprint sobre una definición de prevalidación YA resuelta (curada o
 * automática) y ya saneada. Es un enriquecedor declarativo: no valida
 * nada; solo añade a las columnas afectadas claves que los validadores
 * existentes ya entienden:
 *
 * - `periodo_ref` (lo lee `PeriodoValidator`).
 * - `allowed_values` (lo lee `FormatValidator`, mecanismo existente).
 * - `required_when` (lo lee `CompletenessValidator`).
 * - `empty_when` (lo lee `CampoCondicionalValidator`).
 *
 * Las condiciones se evalúan por fila con `Validators\CondicionPorFila`.
 *
 * Puro y determinista: sin BD, sin lectura de archivos, sin estado.
 * Idempotente: aplicarlo dos veces produce la misma definición. Las reglas
 * se activan por los encabezados de la DEFINICIÓN esperada de la plantilla
 * (derivada del archivo oficial o curada), nunca por los del archivo que
 * sube el usuario. Esta clase no impide por sí sola que una regla se evada
 * borrando una columna: de eso se encarga `EstructuraOficialDefinicion`
 * (`must_exist`) junto con `StructureValidator` (INC-001).
 *
 * Regla 01 — periodo (todos los módulos): toda columna con encabezado
 * EXACTO `AÑO`/`SEMESTRE` recibe `periodo_ref` salvo que ya lo declare
 * (p. ej. `relacion`, cuyo mecanismo se conserva). Nunca por coincidencia
 * parcial: `PERIODO`, `AÑO_PRIMER_CURSO`, `SEMESTRE_PRIMER_CURSO`,
 * `AÑO_PRODUCTO`, `HORAS_DEDICACION_SEMESTRE`, `SALDO_AÑO_ANTERIOR`... no
 * se tocan. Exclusión temporal aprobada (plantillas históricas), por slug
 * real del catálogo: ver `PLANTILLAS_EXCLUIDAS_PERIODO`. Solo afecta a
 * esta regla. La obligatoriedad original no cambia.
 *
 * Reglas 02 y 03 — solo en los módulos de `MODULOS_REGLAS_CONDICIONALES`
 * y solo cuando la MISMA hoja tiene todos los encabezados exactos:
 *
 * - 02 Convenio (`MOVILIDAD_POR_CONVENIO` + `CODIGO_CONVENIO`): la
 *   movilidad admite exactamente "S"/"N"; el código es obligatorio con
 *   "S" y debe estar vacío con "N". Con movilidad vacía o inválida el
 *   código no se exige ni se prohíbe (solo se reporta la movilidad).
 * - 03 Financiación internacional (`ID_FUENTE_INTERNACIONAL` +
 *   `ID_PAIS_FINANCIADOR` + `VALOR_FINANCIACION_INTERNAC`): la fuente
 *   admite exactamente "1".."8"; país y valor son obligatorios solo con
 *   una fuente válida. No se prohíbe informarlos sin fuente. Solo aplica
 *   si la fuente es opcional en la definición (condición verificada en
 *   la auditoría para todas las hojas cubiertas).
 *   Equivalencia EXPLÍCITA y delimitada por módulo y hoja para
 *   `VLR_FINANCIACION_INTERNACIONAL`: ver `VALOR_INTERNACIONAL_EQUIVALENTE`.
 */
final class ReglasNegocioDefinicion
{
    public const MODULOS_REGLAS_CONDICIONALES = ['investigacion', 'internacionalizacion', 'extension', 'bienestar'];

    /**
     * Slugs reales del catálogo (verificados en `plantillas.slug`):
     * 2634 "Derechos pecuniarios hasta 2017", 2635 "Valor matrícula por
     * programa hasta 2017" y 2194 "Recurso histórico".
     */
    public const PLANTILLAS_EXCLUIDAS_PERIODO = [
        'derechos pecuniarios hasta 2017',
        'valor matrícula por programa hasta 2017',
        'histórico',
    ];

    private const COLUMNAS_PERIODO = ['AÑO' => 'anio', 'SEMESTRE' => 'semestre'];

    private const MOVILIDAD = 'MOVILIDAD_POR_CONVENIO';

    private const CODIGO_CONVENIO = 'CODIGO_CONVENIO';

    private const FUENTE = 'ID_FUENTE_INTERNACIONAL';

    private const PAIS = 'ID_PAIS_FINANCIADOR';

    private const VALOR_INTERNACIONAL = 'VALOR_FINANCIACION_INTERNAC';

    /**
     * Revisión documental D8 (Sprint 3B): en estas hojas el comentario
     * oficial de la fuente es "Opcional" con los mismos valores 1-8, el
     * del país es idéntico ("Obligatorio para fuente internacional") y el
     * del valor es "Obligatorio para/si es fuente internacional — Valor
     * financiación internacional en pesos". Bienestar `ACTIVIDAD_BIENESTAR`
     * NO está: allí la fuente se declara "Obligatorio para fuente
     * internacional" (no opcional), así que no cumple los criterios.
     *
     * @var array<string, array<string, string>> módulo => hoja => columna de valor
     */
    private const VALOR_INTERNACIONAL_EQUIVALENTE = [
        'extension' => [
            'ACTIVIDAD_CULTURAL' => 'VLR_FINANCIACION_INTERNACIONAL',
            'CONSULTORIA' => 'VLR_FINANCIACION_INTERNACIONAL',
            'EVENTO_CULTURAL' => 'VLR_FINANCIACION_INTERNACIONAL',
        ],
    ];

    /**
     * Regla 05 (Sprint 4): reintegro de estudiantes antes de 1998. Solo la
     * plantilla oficial "Matriculados" (slug real del catálogo) del módulo
     * estudiantil, hoja MATRICULADO. Con "S", año y semestre de primer curso
     * son obligatorios; con "N" son opcionales (no se exige que estén vacíos).
     * El comentario oficial del control dice "(S/N)".
     */
    private const REINTEGRO = [
        'modulo' => 'estudiantil',
        'plantilla' => 'matriculados',
        'hoja' => 'MATRICULADO',
        'control' => 'ES_REINTEGRO_ESTD_ANTES_DE1998',
        'dependientes' => ['AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO'],
    ];

    private const MOVILIDAD_VALIDOS = ['S', 'N'];

    private const FUENTES_VALIDAS = ['1', '2', '3', '4', '5', '6', '7', '8'];

    public static function aplicar(array $definicion, ?string $moduloSlug = null, ?string $plantillaSlug = null): array
    {
        $aplicaPeriodo = !in_array($plantillaSlug, self::PLANTILLAS_EXCLUIDAS_PERIODO, true);
        $aplicaCondicionales = in_array($moduloSlug, self::MODULOS_REGLAS_CONDICIONALES, true);

        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            // nombre de columna => índice dentro de `columns`, una sola vez por hoja.
            $indice = [];

            foreach ($hoja['columns'] ?? [] as $j => $columna) {
                if (isset($columna['name']) && is_string($columna['name'])) {
                    $indice[$columna['name']] ??= $j;
                }
            }

            if ($aplicaPeriodo) {
                $hoja = self::aplicarPeriodo($hoja, $indice);
            }

            if ($moduloSlug === self::REINTEGRO['modulo'] && $plantillaSlug === self::REINTEGRO['plantilla']) {
                $hoja = self::aplicarReintegro($hoja, $indice);
            }

            if ($aplicaCondicionales) {
                $hoja = self::aplicarConvenio($hoja, $indice);
                $hoja = self::aplicarFinanciacionInternacional($hoja, $indice, (string) $moduloSlug);
            }

            $definicion['sheets'][$i] = $hoja;
        }

        return $definicion;
    }

    /** @param array<string, int> $indice */
    private static function aplicarPeriodo(array $hoja, array $indice): array
    {
        foreach (self::COLUMNAS_PERIODO as $nombre => $campo) {
            if (isset($indice[$nombre]) && !isset($hoja['columns'][$indice[$nombre]]['periodo_ref'])) {
                $hoja['columns'][$indice[$nombre]]['periodo_ref'] = $campo;
            }
        }

        return $hoja;
    }

    /** @param array<string, int> $indice */
    private static function aplicarReintegro(array $hoja, array $indice): array
    {
        $regla = self::REINTEGRO;

        if (($hoja['name'] ?? null) !== $regla['hoja'] || !isset($indice[$regla['control']])) {
            return $hoja;
        }

        foreach ($regla['dependientes'] as $dependiente) {
            if (!isset($indice[$dependiente])) {
                return $hoja;
            }
        }

        $hoja['columns'][$indice[$regla['control']]]['allowed_values'] ??= self::MOVILIDAD_VALIDOS;

        foreach ($regla['dependientes'] as $dependiente) {
            $hoja['columns'][$indice[$dependiente]]['required_when'] = ['column' => $regla['control'], 'in' => ['S']];
        }

        return $hoja;
    }

    /** @param array<string, int> $indice */
    private static function aplicarConvenio(array $hoja, array $indice): array
    {
        if (!isset($indice[self::MOVILIDAD], $indice[self::CODIGO_CONVENIO])) {
            return $hoja;
        }

        $hoja['columns'][$indice[self::MOVILIDAD]]['allowed_values'] ??= self::MOVILIDAD_VALIDOS;

        $codigo = &$hoja['columns'][$indice[self::CODIGO_CONVENIO]];
        $codigo['required_when'] = ['column' => self::MOVILIDAD, 'in' => ['S']];
        $codigo['empty_when'] = ['column' => self::MOVILIDAD, 'in' => ['N']];
        unset($codigo);

        return $hoja;
    }

    /** @param array<string, int> $indice */
    private static function aplicarFinanciacionInternacional(array $hoja, array $indice, string $moduloSlug): array
    {
        $valor = self::VALOR_INTERNACIONAL_EQUIVALENTE[$moduloSlug][$hoja['name'] ?? ''] ?? self::VALOR_INTERNACIONAL;

        if (!isset($indice[self::FUENTE], $indice[self::PAIS], $indice[$valor])) {
            return $hoja;
        }

        // Solo hojas donde la fuente es opcional (criterio verificado en la auditoría).
        if ((bool) ($hoja['columns'][$indice[self::FUENTE]]['required'] ?? false)) {
            return $hoja;
        }

        $hoja['columns'][$indice[self::FUENTE]]['allowed_values'] ??= self::FUENTES_VALIDAS;

        $condicion = ['column' => self::FUENTE, 'in' => self::FUENTES_VALIDAS];
        $hoja['columns'][$indice[self::PAIS]]['required_when'] = $condicion;
        $hoja['columns'][$indice[$valor]]['required_when'] = $condicion;

        return $hoja;
    }
}
