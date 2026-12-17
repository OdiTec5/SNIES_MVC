<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Participantes\ParticipanteIncorporacionService;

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
 *
 * Regla 06 — financiación nacional de movilidad (INC-007-A): ver
 * `FINANCIACION_NACIONAL`. Delimitada por módulo y hoja.
 *
 * Regla 07 — dominio documental de ID_FUENTE_NACIONAL_INVESTIG (INC-007 D7,
 * D2, D3): ver `HOJAS_FUENTE_NACIONAL_INVESTIG`. Delimitada por hoja.
 *
 * Reglas 08 y 09 (INC-PROD-001) — formato de fecha corta de Excel y orden
 * cronológico: ver `FECHA_CORTA_EXCEL` y `ORDEN_FECHAS`. Delimitadas por
 * módulo, plantilla, hoja y columna exactos.
 *
 * Regla 10 (INC-PROD-002) — incorporación de participantes nuevos al maestro
 * desde la plantilla oficial «Participante»: ver `INCORPORACION_PARTICIPANTES`.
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

    /**
     * Regla 06 (INC-007-A y D1, decisión expresa del propietario para esta
     * pareja): financiación nacional de la movilidad hacia Colombia (2618,
     * 2620 y 2622, mismas notas oficiales y misma definición). La nota de la
     * fuente es «Opcional, numérico (2)»; la del valor dice «Obligatario,
     * numérico (10)», lo que exigía el importe aunque no hubiera fuente.
     * EXCEPCIONES funcionales del propietario frente a las notas: el importe
     * pasa a ser condicional y la fuente es obligatoria si hay importe. El
     * dominio de la fuente NO es una excepción: es el documental (Regla 07).
     * En 2622 sustituye la decisión provisional del Sprint 6.6 (Q-07, ver
     * ObligatoriedadDocumental). Matriz aprobada, por fila:
     * - fuente vacía e importe vacío: válido;
     * - fuente con código válido (Regla 07): importe obligatorio;
     * - fuente inválida: error en la fuente (dominio), sin exigir el importe;
     * - importe informado (incluido 0) y fuente vacía: fuente obligatoria.
     * Formato y longitud de ambas columnas se conservan. La movilidad hacia el
     * exterior (2619, 2621, 2623) no tiene estas condiciones (INC-007 D2).
     */
    private const FINANCIACION_NACIONAL = [
        'modulo' => 'internacionalizacion',
        'hojas' => ['MOV_DOCENTE_HACIA_COLOMBIA', 'MOV_ESTUD_HACIA_COLOMBIA', 'MOV_ADMITIVO_HACIA_COLOMBIA'],
        'fuente' => 'ID_FUENTE_NACIONAL_INVESTIG',
        'valor' => 'VALOR_FINANCIACION_NACIONAL',
    ];

    /**
     * Regla 07 (INC-007 D7, D2, D3): dominio documental de
     * ID_FUENTE_NACIONAL_INVESTIG. Las notas oficiales de las 8 hojas que
     * tienen la columna son idénticas y enumeran los códigos 1..22 (21
     * «Recursos Personales», 22 «Ministerio de la Igualdad y Equidad»). Única
     * definición del dominio, que también usa la Regla 06. Solo declara
     * `allowed_values`: obligatoriedad, tipo y longitud siguen siendo los de
     * cada hoja (opcional en movilidad, obligatoria en 2627 y 2629).
     */
    public const FUENTES_NACIONALES_INVESTIG = [
        '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11',
        '12', '13', '14', '15', '16', '17', '18', '19', '20', '21', '22',
    ];

    private const COLUMNA_FUENTE_NACIONAL_INVESTIG = 'ID_FUENTE_NACIONAL_INVESTIG';

    /** Hojas con ID_FUENTE_NACIONAL_INVESTIG (2618–2623, 2627, 2629); nombres únicos en el catálogo. */
    private const HOJAS_FUENTE_NACIONAL_INVESTIG = [
        'MOV_DOCENTE_HACIA_COLOMBIA', 'MOV_ESTUD_HACIA_COLOMBIA', 'MOV_ADMITIVO_HACIA_COLOMBIA',
        'MOV_DOCENTE_HACIA_EL_EXTERIOR', 'MOV_ESTUD_HACIA_EL_EXTERIOR', 'MOV_ADMITIVO_HACIA_EL_EXTERIOR',
        'OTRAS_ACTIV_FTE_NACIONAL', 'PROY_INVEST_FTE_NACIONAL',
    ];

    /**
     * Regla 08 (INC-PROD-001, D1): columnas de fecha que admiten además una
     * fecha nativa con el formato integrado n.º 14 de Excel (fecha corta
     * regional). Decisión expresa del propietario que sustituye a INC-004-C
     * SOLO en estas 12 columnas; se usa la fecha real guardada por Excel,
     * nunca su representación visual. Declara `formato_corto_excel` (lo lee
     * `ExcelToDataAdapter`).
     *
     * @var array<string, array<string, array<string, list<string>>>> módulo => slug => hoja => columnas
     */
    private const FECHA_CORTA_EXCEL = [
        'internacionalizacion' => [
            'convenios int' => ['CONVENIOS_INTERNACIONALES' => ['FECHA_INICIO', 'FECHA_TERMINACION']],
        ],
        'extension' => [
            'actividad cultural' => ['ACTIVIDAD_CULTURAL' => ['FECHA_INICIO', 'FECHA_FINAL']],
            'consultoría' => ['CONSULTORIA' => ['FECHA_INICIO', 'FECHA_FINAL']],
            'evento cultural' => ['EVENTO_CULTURAL' => ['FECHA_INICIO', 'FECHA_FINAL']],
            'proyecto de extensión' => ['PROYECTOS_EXTENSION' => ['FECHA_INICIO', 'FECHA_FINAL']],
            'servicios de extensión' => ['SERVICIOS_EXTENSION' => ['FECHA_INICIO', 'FECHA_FINAL']],
        ],
    ];

    /**
     * Regla 09 (INC-PROD-001, D2): la fecha no puede ser anterior a la de la
     * columna indicada; la misma fecha es válida (Manual V.8.12, 9.7.1, p.
     * 137). Declara `no_anterior_a` (lo lee `ConsistencyValidator`). Sin
     * relación con el periodo reportado.
     *
     * @var array<string, array<string, array<string, array<string, string>>>> módulo => slug => hoja => columna => columna de referencia
     */
    private const ORDEN_FECHAS = [
        'internacionalizacion' => [
            'convenios int' => ['CONVENIOS_INTERNACIONALES' => ['FECHA_TERMINACION' => 'FECHA_INICIO']],
        ],
    ];

    /**
     * Regla 10 (INC-PROD-002, D1 y D7): única plantilla que incorpora
     * participantes nuevos al maestro tras una prevalidación sin errores
     * (`ParticipanteIncorporacionService`). Su archivo oficial no tiene
     * ID_PARTICIPANTE: la identidad es el documento normalizado. «Actualizar
     * documento participante» (`actualizar`) no incorpora.
     *
     * @var array<string, array<string, array<string, array<string, string>>>> módulo => slug => hoja => encabezado => campo del maestro
     */
    private const INCORPORACION_PARTICIPANTES = [
        'participante' => [
            'participante' => [
                'PARTICIPANTE' => [
                    'NUM_DOCUMENTO' => 'num_documento',
                    'PRIMER_NOMBRE' => 'primer_nombre',
                    'SEGUNDO_NOMBRE' => 'segundo_nombre',
                    'PRIMER_APELLIDO' => 'primer_apellido',
                    'SEGUNDO_APELLIDO' => 'segundo_apellido',
                ],
            ],
        ],
    ];

    private const MOVILIDAD_VALIDOS = ['S', 'N'];

    public const FUENTES_VALIDAS = ['1', '2', '3', '4', '5', '6', '7', '8'];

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

            $hoja = self::aplicarDominioFuenteNacional($hoja, $indice);

            if ($moduloSlug === self::FINANCIACION_NACIONAL['modulo']) {
                $hoja = self::aplicarFinanciacionNacional($hoja, $indice);
            }

            $hoja = self::aplicarFechas($hoja, $indice, $moduloSlug ?? '', $plantillaSlug ?? '');

            $mapeo = self::INCORPORACION_PARTICIPANTES[$moduloSlug ?? ''][$plantillaSlug ?? ''][$hoja['name'] ?? ''] ?? [];

            if ($mapeo !== [] && !array_diff_key($mapeo, $indice)) {
                foreach ($mapeo as $columna => $campo) {
                    $hoja['columns'][$indice[$columna]]['incorporar_participante'] = $campo;
                }

                $definicion['incorporar_participantes'] = true;
                $definicion['identidad_participante'] = ParticipanteIncorporacionService::IDENTIDAD_POR_DOCUMENTO;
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

    /** @param array<string, int> $indice */
    private static function aplicarDominioFuenteNacional(array $hoja, array $indice): array
    {
        if (!in_array($hoja['name'] ?? null, self::HOJAS_FUENTE_NACIONAL_INVESTIG, true) || !isset($indice[self::COLUMNA_FUENTE_NACIONAL_INVESTIG])) {
            return $hoja;
        }

        $hoja['columns'][$indice[self::COLUMNA_FUENTE_NACIONAL_INVESTIG]]['allowed_values'] = self::FUENTES_NACIONALES_INVESTIG;

        return $hoja;
    }

    /** @param array<string, int> $indice */
    private static function aplicarFinanciacionNacional(array $hoja, array $indice): array
    {
        ['hojas' => $hojas, 'fuente' => $fuente, 'valor' => $valor] = self::FINANCIACION_NACIONAL;

        if (!in_array($hoja['name'] ?? null, $hojas, true) || !isset($indice[$fuente], $indice[$valor])) {
            return $hoja;
        }

        // El dominio de la fuente lo declara la Regla 07 (aplicarDominioFuenteNacional).
        $columnaFuente = &$hoja['columns'][$indice[$fuente]];
        // «Importe informado»: cualquier valor no vacío (0 incluido), mismo criterio de vacío que CompletenessValidator.
        $columnaFuente['required_when'] = ['column' => $valor, 'not_in' => ['']];
        unset($columnaFuente);

        $columnaValor = &$hoja['columns'][$indice[$valor]];
        $columnaValor['required'] = false;
        $columnaValor['required_when'] = ['column' => $fuente, 'in' => self::FUENTES_NACIONALES_INVESTIG];
        unset($columnaValor);

        return $hoja;
    }

    /**
     * Reglas 08 y 09 (INC-PROD-001).
     *
     * @param array<string, int> $indice
     */
    private static function aplicarFechas(array $hoja, array $indice, string $moduloSlug, string $plantillaSlug): array
    {
        $nombreHoja = $hoja['name'] ?? '';

        foreach (self::FECHA_CORTA_EXCEL[$moduloSlug][$plantillaSlug][$nombreHoja] ?? [] as $columna) {
            if (isset($indice[$columna])) {
                $hoja['columns'][$indice[$columna]]['formato_corto_excel'] = true;
            }
        }

        foreach (self::ORDEN_FECHAS[$moduloSlug][$plantillaSlug][$nombreHoja] ?? [] as $columna => $referencia) {
            if (isset($indice[$columna], $indice[$referencia])) {
                $hoja['columns'][$indice[$columna]]['no_anterior_a'] = $referencia;
            }
        }

        return $hoja;
    }
}
