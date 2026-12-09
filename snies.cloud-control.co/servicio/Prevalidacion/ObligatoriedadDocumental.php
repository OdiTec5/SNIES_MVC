<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * Sprint 6.2 (6B-2, decisiones D-01 y D-02): columnas cuya nota oficial de
 * encabezado dice «Obligatorio…» con una CONDICIÓN documentada en el Manual
 * de Validaciones por Plantilla V.8.12 (dic. 2025). `PlantillaMetadataReader`
 * las detecta como obligatorias absolutas; aquí se declara, columna por
 * columna, que esa obligatoriedad es condicional.
 *
 * Es una lista cerrada y auditada (no una heurística sobre el texto de la
 * nota): una regla genérica de calificadores alteraba 25 columnas ya
 * gobernadas por R02/R03/R05 y no reconocía las notas cuya condición solo
 * consta en el manual. Fuente: auditoría 6A/6B, inventario de las 86
 * columnas «condición tratada como obligatoriedad absoluta». Las 5 de clase C
 * del 6.2 se resolvieron en el Sprint 6.6 (Q-07): 4 figuran aquí y 2622
 * VALOR_FINANCIACION_NACIONAL conservó su obligatoriedad hasta INC-007 D1, que la
 * sustituyó por la Regla 06 de ReglasNegocioDefinicion (decisión del propietario).
 *
 * Clave: hoja oficial + encabezado oficial (sin colisiones en las 57
 * plantillas activas; lo vigila ObligatoriedadDocumentalTest).
 * - `clase` A: condición local verificable. Su `required_when` se implementa
 *   en el Sprint 6.3; mientras tanto la columna queda opcional (D-02).
 * - `clase` B: depende de información externa. Opcional; su advertencia
 *   agrupada corresponde al Sprint 6.5.
 * - `required_from`: obligatoria desde ese periodo de reporte, comparado
 *   con el periodo de la carga (`CompletenessValidator`).
 * En todos los casos se conservan formato y longitud.
 *
 * Sprint 6.3 (6B-3, decisiones D-6.3-1 a D-6.3-4):
 * - `cuando`: condición documentada que hace obligatoria la columna en la
 *   fila; se escribe como `required_when` (CompletenessValidator).
 * - `vacia_cuando`: el manual exige que la columna quede vacía; se escribe
 *   como `empty_when` (CampoCondicionalValidator). Las 23 columnas de puntos
 *   del decreto 1279 (manual 6.8, p. 73-75; 4 de ellas añadidas en el cierre, Q-03).
 * - `clase` C (`motivo`): reclasificación provisional, opcional hasta su
 *   revisión expresa (consulta pendiente al MEN).
 * Condiciones compuestas: `todas` (conjunción) y `vacia` (CondicionPorFila).
 *
 * Sprint 6.4 (6B-4): formato documental por columna (`aplicarFormato()`):
 * - `DOMINIOS`: `allowed_values` de los 12 disparadores de condiciones con
 *   lista documentada en su nota (D-6.4-7), reutilizando las listas ya
 *   declaradas aquí y en R03.
 * - `SIN_TIPO`: columnas cuyo tipo documental no se activa (D-6.4-2,
 *   estados financieros; columnas de periodo que ya valida R01).
 *
 * Sprint 6.5 (6B-5): una entrada B puede declarar `advertencia` (id de una
 * regla de `AdvertenciasDocumentales`); `aplicar()` la deja en la columna
 * como `advertencia_documental` y la advertencia se agrupa por hoja. La
 * clave hoja + encabezado alcanza también las plantillas sin slug.
 *
 * Sprint 6.6 (D-6.6-1 a D-6.6-9): se retiran 6 entradas cuya condición
 * procedía de la columna contigua del manual aplanado (recuperan la
 * obligatoriedad de su nota); «docente con título» en 2199; 2617 según
 * INSTITUCION_MULTILATERAL; 2636 ID_FUENTE_INTERNACIONAL opcional; `RANGOS`
 * (tipo `numero`, `min_value`, `max_value`, `min_length`). 2622
 * VALOR_FINANCIACION_NACIONAL: ver Regla 06 de ReglasNegocioDefinicion (INC-007 D1).
 */
final class ObligatoriedadDocumental
{
    /** Fuente nacional: valores válidos de ID_FUENTE_NACIONAL según la nota oficial (1..8). */
    private const FUENTES_NACIONALES = ['1', '2', '3', '4', '5', '6', '7', '8'];

    private const DECRETO_1279_S = ['column' => 'APLICA_DECRETO_1279', 'in' => ['S']];
    private const DECRETO_1279_N = ['column' => 'APLICA_DECRETO_1279', 'in' => ['N']];
    // Misma lista de fuentes que R03 (sin duplicarla).
    private const FUENTE_INTERNACIONAL = ['column' => 'ID_FUENTE_INTERNACIONAL', 'in' => ReglasNegocioDefinicion::FUENTES_VALIDAS];
    private const FUENTE_NACIONAL = ['column' => 'ID_FUENTE_NACIONAL', 'in' => self::FUENTES_NACIONALES];
    // «Diferente a NIT»: solo un tipo de documento válido según la nota (CC, DE, CE, PS, NT).
    private const DOCUMENTO_DISTINTO_DE_NIT = ['column' => 'ID_TIPO_DOCUMENTO', 'not_in' => ['NT'], 'dominio' => ['CC', 'DE', 'CE', 'PS', 'NT']];
    // «País diferente a Colombia (170)»: solo un código numérico (3) según la nota.
    private const PAIS_DE_ESTUDIO_DISTINTO_DE_COLOMBIA = ['column' => 'ID_PAIS_INSTITUCION_ESTUDIO', 'not_in' => ['170'], 'dominio' => '/^[0-9]{1,3}$/'];
    // ID_NIVEL_MAX_ESTUDIO (nota oficial y manual 6.8, p. 72): valores 1..11; 10 = «Docente sin título».
    private const NIVELES_CON_TITULO = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '11'];
    private const NIVEL_SIN_TITULO = '10';
    private const VALORES_DECRETO_1279 = ['S', 'N'];
    // Manual 6.8, p. 73: «Obligatorio si es un docente con título y ID_IES_ESTUDIO es nulo».
    private const IES_VACIA_Y_DOCENTE_CON_TITULO = ['todas' => [
        ['column' => 'ID_IES_ESTUDIO', 'vacia' => true],
        ['column' => 'ID_NIVEL_MAX_ESTUDIO', 'in' => self::NIVELES_CON_TITULO],
    ]];

    // Sprint 6.6 (D-6.6-2): manual 6.8, p. 72 «Obligatorio si es un docente con título» (nivel 10 = sin título).
    private const DOCENTE_CON_TITULO = ['column' => 'ID_NIVEL_MAX_ESTUDIO', 'in' => self::NIVELES_CON_TITULO];
    // Sprint 6.6 (D-6.6-3): nota de ID_PAIS_INSTITUCION_ASOCIADA; INSTITUCION_MULTILATERAL es S/N según su nota.
    private const INSTITUCION_NO_MULTILATERAL = ['column' => 'INSTITUCION_MULTILATERAL', 'in' => ['N']];
    private const VALORES_MULTILATERAL = ['S', 'N'];

    // D-6.6-9: solo se corrige el texto; comportamiento sin cambios (C provisional, opcional).
    private const MOTIVO_FINANCIACION_NACIONAL = 'D-6.3-1/D-6.6-9: la nota la exige «si se tiene fuente de financiación internacional» (no nacional) y el manual (9.1, 9.3, 9.5) solo exige que sea positivo; la hoja tiene ID_FUENTE_NACIONAL_INVESTIG, pero la nota no remite a ella. Opcional hasta la consulta al MEN.';
    private const MOTIVO_FUENTE_AUTORREFERENTE = 'D-6.6-3: la nota la exige «para fuente internacional», que es lo que la propia columna declara; el manual (10.1, p. 139) no la declara obligatoria. Opcional; conserva su dominio y las condiciones que dependen de ella.';

    /** Sprint 6.4 (D-6.4-7): dominios documentados de los disparadores (hoja => columna => valores). */
    private const DOMINIOS = [
        'DIRECTIVO' => ['ID_TIPO_DOCUMENTO' => self::DOCUMENTO_DISTINTO_DE_NIT['dominio']],
        'DOCENTE_UNIVERSIDAD_PUBLICA' => [
            'APLICA_DECRETO_1279' => self::VALORES_DECRETO_1279,
            'ID_NIVEL_MAX_ESTUDIO' => [...self::NIVELES_CON_TITULO, self::NIVEL_SIN_TITULO],
        ],
        'OTRAS_ACTIV_FTE_INTERNACIONAL' => ['ID_FUENTE_INTERNACIONAL' => ReglasNegocioDefinicion::FUENTES_VALIDAS],
        'PROY_INVEST_FTE_INTERNACIONAL' => ['ID_FUENTE_INTERNACIONAL' => ReglasNegocioDefinicion::FUENTES_VALIDAS],
        'ACTIVIDAD_BIENESTAR' => [
            'ID_FUENTE_INTERNACIONAL' => ReglasNegocioDefinicion::FUENTES_VALIDAS,
            'ID_FUENTE_NACIONAL' => self::FUENTES_NACIONALES,
        ],
        'PROY_EXT_FUENTE_INTERNACIONAL' => ['ID_FUENTE_INTERNACIONAL' => ReglasNegocioDefinicion::FUENTES_VALIDAS],
        'SERV_EXT_FUENTE_INTERNACIONAL' => ['ID_FUENTE_INTERNACIONAL' => ReglasNegocioDefinicion::FUENTES_VALIDAS],
        'ACTIVIDAD_CULTURAL' => ['ID_FUENTE_NACIONAL' => self::FUENTES_NACIONALES],
        // Sprint 6.6 (D-6.6-3): disparador de ID_PAIS_INSTITUCION_ASOCIADA (mismo criterio que D-6.4-7).
        'CONVENIOS_INTERNAC_INSTUCIONES' => ['INSTITUCION_MULTILATERAL' => self::VALORES_MULTILATERAL],
        'CONSULTORIA' => ['ID_FUENTE_NACIONAL' => self::FUENTES_NACIONALES],
        'EVENTO_CULTURAL' => ['ID_FUENTE_NACIONAL' => self::FUENTES_NACIONALES],
    ];

    private const MOTIVO_FINANCIERO = 'D-6.4-2/D-6.6-6: valor financiero; el signo no está documentado (un saldo puede ser negativo).';
    private const MOTIVO_PERIODO = 'R01: PeriodoValidator ya valida el formato de AÑO/SEMESTRE (evita un error duplicado).';

    /** Sprint 6.4: columnas cuyo tipo documental no se activa (hoja => columna => motivo). */
    private const SIN_TIPO = [
        // Sprint 6.6 (D-6.6-6): los códigos de tabla de referencia, TRIMESTRE, AUMENTO y DISMINUCION
        // recuperan `digits` de su nota («numérico (N)»; AUMENTO y DISMINUCION «en pesos sin decimales»
        // y manual 7.2, p. 84 «mayor o igual a 0»). AÑO tiene periodo_ref (R01).
        // 2631 balance general y estado de resultado
        'SITUACION_FINANCIERA_Y_ERI' => ['AÑO' => self::MOTIVO_PERIODO, 'VALOR' => self::MOTIVO_FINANCIERO],
        // 900630 estado de cambios en el patrimonio
        'CAMBIO_PATRIMONIO_IES_PUBLICAS' => ['AÑO' => self::MOTIVO_PERIODO, 'SALDO_AÑO_ANTERIOR' => self::MOTIVO_FINANCIERO],
        // 900631 flujo de efectivo
        'FLUJO_EFECTIVO' => ['AÑO' => self::MOTIVO_PERIODO, 'VALOR_PERIODO_ACTUAL' => self::MOTIVO_FINANCIERO, 'VALOR_PERIODO_ANTERIOR' => self::MOTIVO_FINANCIERO],
        // 900699 plan único de cuentas
        'PLAN_UNICO_DE_CUENTAS_2018' => ['AÑO' => self::MOTIVO_PERIODO, 'VALOR_TOTAL' => self::MOTIVO_FINANCIERO, 'SALDO_CORRIENTE' => self::MOTIVO_FINANCIERO, 'SALDO_NO_CORRIENTE' => self::MOTIVO_FINANCIERO],
        // Periodo de la carga (R01)
        'ESTUDIANTE_PRIMER_CURSO' => ['AÑO' => self::MOTIVO_PERIODO, 'SEMESTRE' => self::MOTIVO_PERIODO],
        'GRADUADO' => ['AÑO' => self::MOTIVO_PERIODO, 'SEMESTRE' => self::MOTIVO_PERIODO],
        'INGRESOS_UNIVERSIDADES_V2' => ['AÑO' => self::MOTIVO_PERIODO],
        'GASTOS_UNIVERSIDADES_V2' => ['AÑO' => self::MOTIVO_PERIODO],
        'CARACTERIZACION_DESDE_2025_2' => ['AÑO' => self::MOTIVO_PERIODO, 'SEMESTRE' => self::MOTIVO_PERIODO],
    ];

    private const MAYOR_O_IGUAL_A_0 = ['type' => 'numero', 'min_value' => 0];
    private const PORCENTAJE = ['type' => 'numero', 'min_value' => 0, 'max_value' => 100];
    private const DIAS_DE_MOVILIDAD = ['min_value' => 1, 'max_value' => 180];

    /**
     * Sprint 6.6 (D-6.6-4/5): rangos, mínimos y longitudes mínimas documentados
     * (hoja => columna => restricciones + `fuente`). Límites incluidos; `numero`
     * solo donde la nota no declara tipo y el manual dice «numérico» para esa
     * columna (admite decimales; no presupone enteros). Las columnas `digits`
     * conservan su tipo y solo reciben el límite.
     */
    private const RANGOS = [
        // 2194 recursos históricos (manual 1.3: «numérico 6 - Debe ser mayor o igual a 0»)
        'RECURSO_HISTORICO' => [
            'CANT_PERSONAL_AUXILIAR' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'CANT_PERSONAL_TECNICO' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'CANT_PERSONAL_PROFESIONAL' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'CANT_PERSONAL_DIRECTIVO' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_PROGRAMAS_EXTENSION' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'PROGR_EXTENSION_FINANC_EXTERN' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'PROGR_EXTENSION_FINANCIADO_IES' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'ANCHO_BANDA_INTERNET' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_PUNTOS_DE_RED' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'PCTJ_CUBRIM_RED_INALAMBRICA' => self::PORCENTAJE + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_COMPUTADORES_ESTUDIANTES' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_COMPUTADORES_PROFESORES' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_COMPUTADORES_PERS_ADMINIST' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 10'],
            'NUM_BIBLIOTECAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_VOLUMENES_PROPIOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_TITULOS_PUBLIC_PERIODICAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_BASE_DATOS_ESPECIALIZADAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_REFERENCIAS_ELECTRONICAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_LIBROS_ELECTRONICOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_TITULOS_ADQUIRIDOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_VOLUMENES_ADQUIRIDOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_TITULOS_PROPIOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            // El manual escribe «M2_ÁREA_*» y «NUM_ASIENTOS_AULA»: misma columna, misma fila de la tabla.
            'M2_AREA_TOTAL_CONSTRUIDA' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'M2_AREA_UTIL' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'M2_AREA_DEPORTIVA' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'M2_AREA_AULAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'M2_AREA_LABORATORIOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_AULAS_DE_CLASE' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_ASIENTOS_POR_AULA' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_AULAS_COMPUTO' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_AUDITORIOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_LABORATORIOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_AULAS_ESPECIALIZADAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_PUESTOS_DISPONIBLES_AULAS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_PUESTOS_DISPONIBLES_LAB' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 12'],
            'NUM_CONTENIDOS_VIRTUALES' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 13'],
            'NUM_CURSO_VIRTUAL_PARA_ESTUD' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 13'],
            'NUM_CURSO_VIRTUAL_PARA_PROF' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 13'],
            'NUM_COMP_ACCESO_A_INTRANET' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 13'],
            'NUM_PROG_PARA_DOC_COMPET_TICS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '1.3 RECURSOS HISTÓRICOS, p. 13'],
        ],
        // 1329 cupos proyectados (la regla nombra su propia columna)
        'CUPOS_PROYECT_MATRIC_ESPERADA' => [
            'CUPOS_NUEVOS_PROYECTADOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.14 CUPOS PROYECTADOS Y MATRÍCULA ESPERADA, p. 46'],
            'CUPOS_TOTALES_PROYECTADOS' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.14 CUPOS PROYECTADOS Y MATRÍCULA ESPERADA, p. 46'],
            'MATRICULA_TOTAL_ESPERADA' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.14 CUPOS PROYECTADOS Y MATRÍCULA ESPERADA, p. 46'],
        ],
        // 900629 caracterización 2025-2 (nota «númerico (3)»: el lector no le dio tipo; una es un promedio)
        'CARACTERIZACION_DESDE_2025_2' => [
            'CRED_ACAD_PROGRAMA_RC' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.13.3 CATACTERIZACIÓN POLÍTICA DE GRATUIDAD 2025-2, p. 45'],
            'CREDIT_ACADEM_ACUMU_SEM_ANTE' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.13.3 CATACTERIZACIÓN POLÍTICA DE GRATUIDAD 2025-2, p. 45'],
            'CREDIT_ACAD_A_MATRIC_REGU_SEM' => self::MAYOR_O_IGUAL_A_0 + ['fuente' => '3.13.3 CATACTERIZACIÓN POLÍTICA DE GRATUIDAD 2025-2, p. 45'],
        ],
        // 1336 materias matriculado
        'MATERIAS_MATRICULADO' => [
            'NUM_MATERIAS_INSCRITAS' => ['min_value' => 1, 'fuente' => '3.7 MATERIAS MATRICULADO, p. 35'],
        ],
        // 2618-2623 movilidad: «entre 1 y 180»
        'MOV_ESTUD_HACIA_EL_EXTERIOR' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.1 MOVILIDAD DE ESTUDIANTES HACIA EL EXTERIOR, p. 119']],
        'MOV_ESTUD_HACIA_COLOMBIA' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.2 MOVILIDAD DE ESTUDIANTES DEL EXTERIOR HACIA COLOMBIA, p. 122']],
        'MOV_DOCENTE_HACIA_EL_EXTERIOR' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.3 MOVILIDAD DE DOCENTES HACIA EL EXTERIOR, p. 126']],
        'MOV_DOCENTE_HACIA_COLOMBIA' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.4 MOVILIDAD DE DOCENTES DEL EXTERIOR HACIA COLOMBIA, p. 130']],
        'MOV_ADMITIVO_HACIA_EL_EXTERIOR' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.5 MOVILIDAD DE PERSONAL ADMINISTRATIVO HACIA EL EXTERIOR, p. 134']],
        'MOV_ADMITIVO_HACIA_COLOMBIA' => ['NUM_DIAS_MOVILIDAD' => self::DIAS_DE_MOVILIDAD + ['fuente' => '9.6 MOVILIDAD DE PERSONAL ADMINISTRATIVO DEL EXTERIOR HACIA COLOMBIA, p. 135']],
        // 2633 ingresos y gastos (nota propia y manual: «entre 1 y 13»)
        'INGRESOS_UNIVERSIDADES_V2' => ['PERIODO' => ['min_value' => 1, 'max_value' => 13, 'fuente' => '7.12.2 Ingresos_Universidades_V2, p. 102']],
        'GASTOS_UNIVERSIDADES_V2' => ['PERIODO' => ['min_value' => 1, 'max_value' => 13, 'fuente' => '7.12.1 Gastos_Universidades_V2, p. 101']],
        // 2199 dedicación (D-6.6-5): 0..100 incluidos; sin escala (5,2) ni suma (D-6.6-7)
        'DOCENTE_CONTRATO' => [
            'PORCENTAJE_DOCENCIA' => self::PORCENTAJE + ['fuente' => '6.7 DOCENTE_CONTRATO, p. 71'],
            'PORCENTAJE_INVESTIGACION' => self::PORCENTAJE + ['fuente' => '6.7 DOCENTE_CONTRATO, p. 71'],
            'PORCENTAJE_ADMINISTRATIVA' => self::PORCENTAJE + ['fuente' => '6.7 DOCENTE_CONTRATO, p. 71'],
            'PORCENTAJE_EXTENSION' => self::PORCENTAJE + ['fuente' => '6.7 DOCENTE_CONTRATO, p. 71'],
            'PORCENTAJE_OTRAS_ACTIVIDADES' => self::PORCENTAJE + ['fuente' => '6.7 DOCENTE_CONTRATO, p. 71'],
        ],
        // Longitudes mínimas
        'ESTUDIANTE_PRIMER_CURSO' => ['COD_PRUEBA_SABER_11' => ['min_length' => 8, 'fuente' => '3.5 ESTUDIANTES DE PRIMER CURSO, p. 31']],
        'PRIMER_CURSO_MASIVO' => ['COD_PRUEBA_SABER_11' => ['min_length' => 8, 'fuente' => '3.15 PRIMER CURSO MASIVO, p. 47']],
        'PARTICIPANTE' => [
            'PRIMER_NOMBRE' => ['min_length' => 2, 'fuente' => '2.1 PARTICIPANTE, p. 18'],
            'SEGUNDO_NOMBRE' => ['min_length' => 2, 'fuente' => '2.1 PARTICIPANTE, p. 18'],
            'PRIMER_APELLIDO' => ['min_length' => 2, 'fuente' => '2.1 PARTICIPANTE, p. 18'],
            'SEGUNDO_APELLIDO' => ['min_length' => 2, 'fuente' => '2.1 PARTICIPANTE, p. 18'],
            'TELEFONO_CONTACTO' => ['min_length' => 7, 'fuente' => '2.1 PARTICIPANTE, p. 18'],
        ],
        'ADMITIDO' => ['TELEFONO_CONTACTO' => ['min_length' => 7, 'fuente' => '3.4 ADMITIDOS, p. 26']],
        // El manual rotula la fila «TEEFONO_CONTACTO»; la regla habla del teléfono de contacto.
        'GRADUADO' => ['TELEFONO_CONTACTO' => ['min_length' => 7, 'fuente' => '3.11 GRADUADOS, p. 39']],
        'PROYECTOS_EXTENSION' => ['TELEFONO_CONTACTO' => ['min_length' => 7, 'fuente' => '11.7.1 Proyectos_extension, p. 171']],
        'SERVICIOS_EXTENSION' => ['TELEFONO_CONTACTO' => ['min_length' => 7, 'fuente' => '11.6.1 Servicios_extension, p. 163']],
    ];

    private const CONDICIONALES = [
        // 1022 participante
        'PARTICIPANTE' => [
            // Sprint 6.5 (D-6.5-1): nota oficial «Obligatario para autoridades» (manual 2.1, p. 19).
            'DIRECCION_INSTITUCIONAL' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 19', 'advertencia' => AdvertenciasDocumentales::ADV_ROL_DEL_PARTICIPANTE],
            'EMAIL_INSTITUCIONAL' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 19', 'advertencia' => AdvertenciasDocumentales::ADV_ROL_DEL_PARTICIPANTE],
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17', 'advertencia' => AdvertenciasDocumentales::ADV_ROL_DEL_PARTICIPANTE],
            'ID_MUNICIPIO' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 19', 'advertencia' => AdvertenciasDocumentales::ADV_PAIS_NACIMIENTO_COLOMBIA],
            'ID_PAIS' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17', 'advertencia' => AdvertenciasDocumentales::ADV_ROL_DEL_PARTICIPANTE],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17', 'advertencia' => AdvertenciasDocumentales::ADV_ROL_DEL_PARTICIPANTE],
        ],
        // 1327 admitidos
        'ADMITIDO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_GENERACION_E],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_GENERACION_E],
            'ID_BENEFICIARIO_LEY_VETERANOS' => ['clase' => 'A', 'fuente' => '3.4 ADMITIDOS, p. 24', 'required_from' => ['anio' => 2023, 'semestre' => 1]],
            'ID_ESTRATO' => ['clase' => 'A', 'fuente' => '3.4 ADMITIDOS, p. 24', 'required_from' => ['anio' => 2022, 'semestre' => 1]],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_GENERACION_E],
        ],
        // 1330 primer
        'ESTUDIANTE_PRIMER_CURSO' => [
            'COD_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.5 ESTUDIANTES DE PRIMER CURSO, p. 27', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
            'FECHA_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.5 ESTUDIANTES DE PRIMER CURSO, p. 27', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
        ],
        // 1333 graduados
        'GRADUADO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'FECHA_SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
            'SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
        ],
        // 1337 matriculados
        'MATRICULADO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_DESDE_2019],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'ID_ESTRATO' => ['clase' => 'A', 'fuente' => '3.6 MATRICULADOS, p. 32', 'required_from' => ['anio' => 2021, 'semestre' => 2]],
            'ID_MUNICIPIO_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'ID_PAIS_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_DESDE_2019],
            'VALOR_NETO_MATRICULA' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32', 'advertencia' => AdvertenciasDocumentales::ADV_IES_PUBLICA_DESDE_2019],
        ],
        // 2196 autoridades
        'AUTORIDAD' => [
            'DIRECCION' => ['clase' => 'B', 'fuente' => '6.1 AUTORIDADES, p. 63', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'EMAIL' => ['clase' => 'B', 'fuente' => '6.1 AUTORIDADES, p. 63', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
        ],
        // 2197 directivos
        'DIRECTIVO' => [
            'TITULO_PREGRADO' => ['clase' => 'A', 'fuente' => '6.2 DIRECTIVOS, p. 64', 'cuando' => self::DOCUMENTO_DISTINTO_DE_NIT],
        ],
        // 2199 docentes universidad pública
        'DOCENTE_UNIVERSIDAD_PUBLICA' => [
            'EMAIL_INSTITUCIONAL' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'ID_MUNICIPIO_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            // Sprint 6.6 (D-6.6-2): manual 6.8, p. 72 «Obligatorio si es un docente con título».
            'FECHA_GRADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DOCENTE_CON_TITULO],
            'ID_PAIS_INSTITUCION_ESTUDIO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DOCENTE_CON_TITULO],
            'ID_PAIS_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'advertencia' => AdvertenciasDocumentales::ADV_DATO_EN_PARTICIPANTE],
            'NOMBRE_INSTITUCION_ESTUDIO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73', 'cuando' => self::IES_VACIA_Y_DOCENTE_CON_TITULO],
            'PUNTOS_ARTICULOS_REVISTA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_BONIFIC_X_EXP' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
            'PUNTOS_BONIFIC_X_PRODUCCION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
            'PUNTOS_CAP_LIBRO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_CATEGORIA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73'],
            'PUNTOS_DOCTORADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_ESPECIALIZACION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_ESPECIALIZACION_MEDICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_EXP_ADTIVA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_EXP_CALIFICADA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_LIBROS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_MAESTRIA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_OBRA_ARTISTICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_OTRAS_SALARIALES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
            'PUNTOS_PATENTES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_PREGRADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73'],
            'PUNTOS_PREMIOS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_PRODUCCION_TECNICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_SOFTWARE' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_TRADUCCIONES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 74'],
            'PUNTOS_VIDEOS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
            // D-6.6-2 (Q-05): país distinto de Colombia Y docente con título (manual 6.8, p. 72).
            'TITULO_CONVALIDADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => ['todas' => [self::PAIS_DE_ESTUDIO_DISTINTO_DE_COLOMBIA, self::DOCENTE_CON_TITULO]]],
            'TITULO_RECIBIDO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DOCENTE_CON_TITULO],
            // INC-003-B: aprobación funcional expresa del propietario (el nivel 10, docente sin título, puede
            // dejarla vacía) y respaldo documental indirecto: en el manual aplanado (6.8, p. 73) el dominio de
            // esta columna aparece junto a «Obligatorio si es un docente con título» (desplazamiento de filas, D-6.6-1).
            'ID_METODOLOGIA_PROGRAMA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73', 'cuando' => self::DOCENTE_CON_TITULO],
            'TOTAL_PUNTOS_BONIFICACION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
            'TOTAL_PUNTOS_SALARIALES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72', 'cuando' => self::DECRETO_1279_S, 'vacia_cuando' => self::DECRETO_1279_N, 'fuente_vacia' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 75'],
        ],
        // 2617 convenios internacionales (D-6.6-3): nota «Obligatario si la institucion NO es multilateral».
        'CONVENIOS_INTERNAC_INSTUCIONES' => [
            'ID_PAIS_INSTITUCION_ASOCIADA' => ['clase' => 'A', 'fuente' => '9.7.2 Convenios_internac_instituciones, p. 137', 'cuando' => self::INSTITUCION_NO_MULTILATERAL],
        ],
        // 2619 movilidad de docentes hacia el exterior
        'MOV_DOCENTE_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'C', 'fuente' => '9.3 MOVILIDAD DE DOCENTES HACIA EL EXTERIOR, p. 122', 'motivo' => self::MOTIVO_FINANCIACION_NACIONAL],
        ],
        // 2621 movilidad de estudiantes hacia el exterior
        'MOV_ESTUD_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'C', 'fuente' => '9.1 MOVILIDAD DE ESTUDIANTES HACIA EL EXTERIOR, p. 117', 'motivo' => self::MOTIVO_FINANCIACION_NACIONAL],
        ],
        // 2623 movilidad de personal administrativo hacia el exterior
        'MOV_ADMITIVO_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'C', 'fuente' => '9.5 MOVILIDAD DE PERSONAL ADMINISTRATIVO HACIA EL EXTERIOR, p. 130', 'motivo' => self::MOTIVO_FINANCIACION_NACIONAL],
        ],
        // 2627 otras actividades de investigación
        'OTRAS_ACTIV_FTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '12.5.2 Otras_activ_fte_internacional, p. 199', 'cuando' => self::FUENTE_INTERNACIONAL],
        ],
        // 2629 proyectos de investigación
        'PROY_INVEST_FTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '12.6.4 Proy_invest_fte_internacional, p. 204', 'cuando' => self::FUENTE_INTERNACIONAL],
        ],
        // 2636 actividad de bienestar
        'ACTIVIDAD_BIENESTAR' => [
            // D-6.6-3: nota autorreferente «Obligatorio para fuente internacional»; manual 10.1, p. 139 sin obligatoriedad.
            'ID_FUENTE_INTERNACIONAL' => ['clase' => 'B', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 139', 'motivo' => self::MOTIVO_FUENTE_AUTORREFERENTE],
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138', 'cuando' => self::FUENTE_INTERNACIONAL],
            'NOMBRE_ENTIDAD_FTE_INTERNAC' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138', 'cuando' => self::FUENTE_INTERNACIONAL],
            'VLR_FINANCIACION_INTERNACIONAL' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138', 'cuando' => self::FUENTE_INTERNACIONAL],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138', 'cuando' => self::FUENTE_NACIONAL],
        ],
        // 2637 actividad cultural
        'ACTIVIDAD_CULTURAL' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '11.5.1 Actividad_cultural, p. 160', 'cuando' => self::FUENTE_INTERNACIONAL],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '11.5.1 Actividad_cultural, p. 160', 'cuando' => self::FUENTE_NACIONAL],
        ],
        // 2638 consultoría
        'CONSULTORIA' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '1.5.3 11.3.1.Consultoria, p. 146', 'cuando' => self::FUENTE_INTERNACIONAL],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '1.5.3 11.3.1.Consultoria, p. 146', 'cuando' => self::FUENTE_NACIONAL],
        ],
        // 2641 evento cultural
        'EVENTO_CULTURAL' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '11.4.1 Evento_cultural, p. 158', 'cuando' => self::FUENTE_INTERNACIONAL],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '11.4.1 Evento_cultural, p. 158', 'cuando' => self::FUENTE_NACIONAL],
        ],
        // 2642 proyecto de extensión
        'PROY_EXT_FUENTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '11.7.6 Proy _ext_fuente_internacional, p. 174', 'cuando' => self::FUENTE_INTERNACIONAL],
        ],
        // 2643 servicios de extensión
        'SERV_EXT_FUENTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '11.6.6 Serv_ext_fuente_internacional, p. 167', 'cuando' => self::FUENTE_INTERNACIONAL],
        ],
        // 900627 (NULL)
        'GRADUADO_MASIVO' => [
            'FECHA_SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
        ],
        // 900628 (NULL)
        'PRIMER_CURSO_MASIVO' => [
            'COD_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.15 PRIMER CURSO MASIVO, p. 46', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
            'FECHA_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.15 PRIMER CURSO MASIVO, p. 46', 'advertencia' => AdvertenciasDocumentales::ADV_PROGRAMA_PREGRADO],
        ],
    ];

    /**
     * @return array{clase: 'A'|'B'|'C', fuente: string, required_from?: array{anio: int, semestre: int}, cuando?: array<string, mixed>, vacia_cuando?: array<string, mixed>, fuente_vacia?: string, motivo?: string, advertencia?: string}|null
     */
    public static function para(string $hoja, string $columna): ?array
    {
        return self::CONDICIONALES[$hoja][$columna] ?? null;
    }

    /**
     * Solo actúa sobre una columna que la nota declara obligatoria: si una
     * versión futura de la plantilla ya no lo hace, no se le añade nada.
     *
     * @param array<string, mixed> $columna
     * @return array<string, mixed>
     */
    public static function aplicar(array $columna, string $hoja): array
    {
        $condicional = self::para($hoja, (string) $columna['name']);

        if ($condicional === null || ($columna['required'] ?? false) !== true) {
            return $columna;
        }

        $columna['required'] = false;
        $columna['condicional_documental'] = $condicional['clase'];

        if (isset($condicional['required_from'])) {
            $columna['required_from'] = $condicional['required_from'];
        }

        if (isset($condicional['cuando'])) {
            $columna['required_when'] = $condicional['cuando'];
        }

        if (isset($condicional['vacia_cuando'])) {
            $columna['empty_when'] = $condicional['vacia_cuando'];
        }

        if (isset($condicional['advertencia'])) {
            $columna['advertencia_documental'] = $condicional['advertencia'];
        }

        return $columna;
    }

    /**
     * Sprint 6.4: tipo y dominio documentales. Retira el tipo de las
     * exclusiones (`SIN_TIPO`) y declara el dominio de los disparadores
     * (`DOMINIOS`). Sprint 6.6: añade rangos y longitudes mínimas (`RANGOS`).
     * No toca obligatoriedad, longitud máxima ni condiciones.
     *
     * @param array<string, mixed> $columna
     * @return array<string, mixed>
     */
    public static function aplicarFormato(array $columna, string $hoja): array
    {
        $nombre = (string) $columna['name'];

        if (isset(self::SIN_TIPO[$hoja][$nombre])) {
            unset($columna['type']);
        }

        if (isset(self::DOMINIOS[$hoja][$nombre])) {
            $columna['allowed_values'] = self::DOMINIOS[$hoja][$nombre];
        }

        // Sprint 6.6: rangos y longitudes mínimas documentados.
        foreach (['type', 'min_value', 'max_value', 'min_length'] as $clave) {
            if (isset(self::RANGOS[$hoja][$nombre][$clave])) {
                $columna[$clave] = self::RANGOS[$hoja][$nombre][$clave];
            }
        }

        return $columna;
    }

    /** @return array{dominios: array<string, array<string, list<string>>>, sin_tipo: array<string, array<string, string>>, rangos: array<string, array<string, array<string, mixed>>>} */
    public static function formatos(): array
    {
        return ['dominios' => self::DOMINIOS, 'sin_tipo' => self::SIN_TIPO, 'rangos' => self::RANGOS];
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public static function todas(): array
    {
        return self::CONDICIONALES;
    }
}
