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
 * columnas «condición tratada como obligatoriedad absoluta»; las 5 de clase C
 * (decisión pendiente) no figuran y conservan su obligatoriedad.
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
 */
final class ObligatoriedadDocumental
{
    private const CONDICIONALES = [
        // 1022 participante
        'PARTICIPANTE' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17'],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 18'],
            'ID_MUNICIPIO' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 19'],
            'ID_PAIS' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17'],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '2.1 PARTICIPANTE, p. 17'],
        ],
        // 1327 admitidos
        'ADMITIDO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24'],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24'],
            'ID_BENEFICIARIO_LEY_VETERANOS' => ['clase' => 'A', 'fuente' => '3.4 ADMITIDOS, p. 24', 'required_from' => ['anio' => 2023, 'semestre' => 1]],
            'ID_ESTRATO' => ['clase' => 'A', 'fuente' => '3.4 ADMITIDOS, p. 24', 'required_from' => ['anio' => 2022, 'semestre' => 1]],
            'ID_MUNICIPIO' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 26'],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.4 ADMITIDOS, p. 24'],
        ],
        // 1330 primer
        'ESTUDIANTE_PRIMER_CURSO' => [
            'COD_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.5 ESTUDIANTES DE PRIMER CURSO, p. 27'],
            'FECHA_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.5 ESTUDIANTES DE PRIMER CURSO, p. 27'],
        ],
        // 1333 graduados
        'GRADUADO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38'],
            'FECHA_SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38'],
            'ID_MUNICIPIO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 39'],
            'SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38'],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38'],
        ],
        // 1337 matriculados
        'MATRICULADO' => [
            'EMAIL_PERSONAL' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
            'ID_ESTRATO' => ['clase' => 'A', 'fuente' => '3.6 MATRICULADOS, p. 32', 'required_from' => ['anio' => 2021, 'semestre' => 2]],
            'ID_MUNICIPIO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 33'],
            'ID_MUNICIPIO_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
            'ID_PAIS_NACIMIENTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
            'TELEFONO_CONTACTO' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
            'VALOR_NETO_MATRICULA' => ['clase' => 'B', 'fuente' => '3.6 MATRICULADOS, p. 32'],
        ],
        // 2196 autoridades
        'AUTORIDAD' => [
            'DIRECCION' => ['clase' => 'B', 'fuente' => '6.1 AUTORIDADES, p. 63'],
            'EMAIL' => ['clase' => 'B', 'fuente' => '6.1 AUTORIDADES, p. 63'],
            'FECHA_INGRESO' => ['clase' => 'B', 'fuente' => '6.1 AUTORIDADES, p. 64'],
        ],
        // 2197 directivos
        'DIRECTIVO' => [
            'TITULO_PREGRADO' => ['clase' => 'A', 'fuente' => '6.2 DIRECTIVOS, p. 64'],
        ],
        // 2199 docentes universidad pública
        'DOCENTE_UNIVERSIDAD_PUBLICA' => [
            'EMAIL_INSTITUCIONAL' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'FECHA_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'ID_MUNICIPIO_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'ID_PAIS_INSTITUCION_ESTUDIO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73'],
            'ID_PAIS_NACIMIENTO' => ['clase' => 'B', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'NOMBRE_INSTITUCION_ESTUDIO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 73'],
            'PUNTOS_ARTICULOS_REVISTA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_BONIFIC_X_EXP' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_BONIFIC_X_PRODUCCION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_CAP_LIBRO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_CATEGORIA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_DOCTORADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_ESPECIALIZACION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_ESPECIALIZACION_MEDICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_EXP_ADTIVA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_EXP_CALIFICADA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_LIBROS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_MAESTRIA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_OBRA_ARTISTICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_OTRAS_SALARIALES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_PATENTES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_PREGRADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_PREMIOS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_PRODUCCION_TECNICA' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_SOFTWARE' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_TRADUCCIONES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'PUNTOS_VIDEOS' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'TITULO_CONVALIDADO' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'TOTAL_PUNTOS_BONIFICACION' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
            'TOTAL_PUNTOS_SALARIALES' => ['clase' => 'A', 'fuente' => '6.8 DOCENTE_UNIVERSIDAD_PUBLICA, p. 72'],
        ],
        // 2619 movilidad de docentes hacia el exterior
        'MOV_DOCENTE_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '9.3 MOVILIDAD DE DOCENTES HACIA EL EXTERIOR, p. 122'],
        ],
        // 2620 movilidad de estudiantes del exterior hacia Colombia
        'MOV_ESTUD_HACIA_COLOMBIA' => [
            'ID_PAIS_EXTRANJERO' => ['clase' => 'B', 'fuente' => '9.2 MOVILIDAD DE ESTUDIANTES DEL EXTERIOR HACIA COLOMBIA, p. 121'],
        ],
        // 2621 movilidad de estudiantes hacia el exterior
        'MOV_ESTUD_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '9.1 MOVILIDAD DE ESTUDIANTES HACIA EL EXTERIOR, p. 117'],
        ],
        // 2623 movilidad de personal administrativo hacia el exterior
        'MOV_ADMITIVO_HACIA_EL_EXTERIOR' => [
            'VALOR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '9.5 MOVILIDAD DE PERSONAL ADMINISTRATIVO HACIA EL EXTERIOR, p. 130'],
        ],
        // 2627 otras actividades de investigación
        'OTRAS_ACTIV_FTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '12.5.2 Otras_activ_fte_internacional, p. 199'],
        ],
        // 2629 proyectos de investigación
        'PROY_INVEST_FTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '12.6.4 Proy_invest_fte_internacional, p. 204'],
        ],
        // 2636 actividad de bienestar
        'ACTIVIDAD_BIENESTAR' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138'],
            'NOMBRE_ENTIDAD_FTE_INTERNAC' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138'],
            'VLR_FINANCIACION_INTERNACIONAL' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138'],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '10.1 ACTIVIDAD DE BIENESTAR, p. 138'],
        ],
        // 2637 actividad cultural
        'ACTIVIDAD_CULTURAL' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '11.5.1 Actividad_cultural, p. 160'],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '11.5.1 Actividad_cultural, p. 160'],
        ],
        // 2638 consultoría
        'CONSULTORIA' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '1.5.3 11.3.1.Consultoria, p. 146'],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '1.5.3 11.3.1.Consultoria, p. 146'],
        ],
        // 2641 evento cultural
        'EVENTO_CULTURAL' => [
            'NOMBRE_INSTITUCION' => ['clase' => 'A', 'fuente' => '11.4.1 Evento_cultural, p. 158'],
            'VLR_FINANCIACION_NACIONAL' => ['clase' => 'A', 'fuente' => '11.4.1 Evento_cultural, p. 158'],
        ],
        // 2642 proyecto de extensión
        'PROY_EXT_FUENTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '11.7.6 Proy _ext_fuente_internacional, p. 174'],
        ],
        // 2643 servicios de extensión
        'SERV_EXT_FUENTE_INTERNACIONAL' => [
            'ID_PAIS_FINANCIADOR' => ['clase' => 'A', 'fuente' => '11.6.6 Serv_ext_fuente_internacional, p. 167'],
        ],
        // 900627 (NULL)
        'GRADUADO_MASIVO' => [
            'FECHA_SNP_SABER_PRO' => ['clase' => 'B', 'fuente' => '3.11 GRADUADOS, p. 38'],
        ],
        // 900628 (NULL)
        'PRIMER_CURSO_MASIVO' => [
            'COD_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.15 PRIMER CURSO MASIVO, p. 46'],
            'FECHA_PRUEBA_SABER_11' => ['clase' => 'B', 'fuente' => '3.15 PRIMER CURSO MASIVO, p. 46'],
        ],
    ];

    /**
     * @return array{clase: 'A'|'B', fuente: string, required_from?: array{anio: int, semestre: int}}|null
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

        return $columna;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public static function todas(): array
    {
        return self::CONDICIONALES;
    }
}
