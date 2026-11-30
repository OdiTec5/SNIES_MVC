<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * Sprint 6.1: advertencias documentales no bloqueantes.
 *
 * Una advertencia declara una comprobación oficial que SNIES_MVC no puede
 * realizar con información local (registros del Ministerio, catálogos
 * externos, historial). Nunca sustituye ni degrada un error local: los
 * validadores de siempre se ejecutan igual, y la advertencia solo informa
 * qué queda pendiente de verificar en HECAA-SNIES.
 *
 * Solo contiene reglas aprobadas por el propietario. Cada regla se aplica
 * únicamente a las hojas cuya exigencia se verificó contra el Manual de
 * Validaciones por Plantilla V.8.12 (sección y página) y cuya
 * correspondencia manual/Excel es completa. La emisión la hace
 * `Validators\AdvertenciaDocumentalValidator`: una advertencia por hoja y
 * regla, nunca una por fila.
 */
final class AdvertenciasDocumentales
{
    public const CLAVE_HOJA = 'advertencias';

    public const FUENTE = 'Manual de Validaciones por Plantilla V.8.12 (dic. 2025)';

    // Sprint 6.5 (6B-5): contexto externo de las columnas de clase B.
    public const ADV_DATO_EN_PARTICIPANTE = 'ADV_DATO_EN_PARTICIPANTE';
    public const ADV_PROGRAMA_PREGRADO = 'ADV_PROGRAMA_PREGRADO';
    public const ADV_ROL_DEL_PARTICIPANTE = 'ADV_ROL_DEL_PARTICIPANTE';
    public const ADV_IES_PUBLICA_GENERACION_E = 'ADV_IES_PUBLICA_GENERACION_E';
    public const ADV_IES_PUBLICA_DESDE_2019 = 'ADV_IES_PUBLICA_DESDE_2019';
    public const ADV_PAIS_NACIMIENTO_COLOMBIA = 'ADV_PAIS_NACIMIENTO_COLOMBIA';

    /** Modo de conteo del Sprint 6.5: registros con alguna columna de la regla sin diligenciar. */
    public const CONTAR_VACIAS = 'vacias';

    /** Reglas aprobadas, por identificador estable (es también el código del hallazgo). */
    private const REGLAS = [
        'ADV_PERIODO_ABIERTO_HECAA' => [
            'categoria' => 'contexto_externo',
            'columnas' => ['AÑO', 'SEMESTRE'],
            'motivo' => 'El manual exige que AÑO corresponda a un periodo abierto. La apertura oficial del periodo '
                . 'solo se conoce en HECAA-SNIES; aquí se compara únicamente con el periodo asociado a la carga.',
            'requiere' => 'Estado oficial de apertura del periodo en HECAA-SNIES.',
            'mensaje' => 'El estado oficial de apertura del periodo de reporte deberá verificarse en HECAA-SNIES.',
        ],
        // Sprint 6.5: las columnas de cada hoja salen de ObligatoriedadDocumental (`advertencia`).
        self::ADV_DATO_EN_PARTICIPANTE => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'El manual exige estas columnas si el dato no existe en el registro de PARTICIPANTE, que se consulta en HECAA-SNIES.',
            'requiere' => 'Registro del participante en HECAA-SNIES.',
            'mensaje' => 'Estas columnas son obligatorias cuando el dato no existe en el registro de PARTICIPANTE de HECAA-SNIES. Verifique allí los registros que las dejan vacías.',
        ],
        self::ADV_PROGRAMA_PREGRADO => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'El manual exige estas columnas para programas de pregrado; el nivel del programa no consta en el archivo.',
            'requiere' => 'Nivel de formación del programa en el SNIES.',
            'mensaje' => 'Estas columnas son obligatorias para programas de pregrado. Verifique en el SNIES el nivel de los programas de los registros que las dejan vacías.',
        ],
        self::ADV_ROL_DEL_PARTICIPANTE => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'El manual exige estas columnas según el rol de la persona (graduado; matriculado o docente; autoridad), que la hoja no indica.',
            'requiere' => 'Rol de cada participante en los demás reportes.',
            'mensaje' => 'Estas columnas son obligatorias según el rol de la persona (graduado; matriculado o docente; autoridad). Verifique el rol de los registros que las dejan vacías.',
        ],
        self::ADV_IES_PUBLICA_GENERACION_E => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'El manual exige estas columnas para admitidos de IES públicas vinculadas al componente de equidad de Generación E.',
            'requiere' => 'Vinculación al componente de equidad de Generación E.',
            'mensaje' => 'Estas columnas son obligatorias para admitidos de IES públicas vinculadas al componente de equidad de Generación E. Verifique esa vinculación para los registros que las dejan vacías.',
        ],
        self::ADV_IES_PUBLICA_DESDE_2019 => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'El manual exige estas columnas para matriculados de IES públicas a partir del reporte de 2019; la naturaleza de la IES no está registrada localmente.',
            'requiere' => 'Naturaleza jurídica de la IES en el SNIES.',
            'mensaje' => 'Estas columnas son obligatorias para matriculados de IES públicas desde el reporte de 2019. Verifique la naturaleza de la IES si hay registros que las dejan vacías.',
        ],
        self::ADV_PAIS_NACIMIENTO_COLOMBIA => [
            'categoria' => 'contexto_externo',
            'contar' => self::CONTAR_VACIAS,
            'motivo' => 'La nota exige el municipio si el país de nacimiento es Colombia; la hoja no identifica el país de nacimiento.',
            'requiere' => 'País de nacimiento del participante.',
            'mensaje' => 'Esta columna es obligatoria cuando el país de nacimiento es Colombia. Verifique el país de nacimiento de los registros que la dejan vacía.',
        ],
    ];

    /**
     * ADV_PERIODO_ABIERTO_HECAA: hojas con "Debe ser el año de un periodo
     * abierto" verificado en el manual. módulo => slug => hoja => [sección, página].
     */
    private const PERIODO_ABIERTO = [
        'bienestar' => [
            'actividad de bienestar' => [
                'ACTIVIDAD_BIENESTAR' => ['10.1', 139],
                'ACT_BIENESTAR_BENEFICIARIOS' => ['10.2', 140],
            ],
        ],
        'estudiantil' => [
            'admitidos' => [
                'ADMITIDO' => ['3.4', 25],
            ],
            'cobertura' => [
                'ESTUDIANTE_ESTRATEG_COBERTURA' => ['3.10', 37],
            ],
            'cupos proyectados' => [
                'CUPOS_PROYECT_MATRIC_ESPERADA' => ['3.14', 46],
            ],
            'financiero' => [
                'ESTUDIANTE_APOYOS' => ['3.9', 36],
            ],
            'graduados' => [
                'GRADUADO' => ['3.11', 38],
            ],
            'inscritos' => [
                'ACTUALIZAR_DOCUMENTO_INSCRITO' => ['3.3', 24],
            ],
            'materias' => [
                'MATERIAS_MATRICULADO' => ['3.7', 34],
            ],
            'programa' => [
                'INSCRITO_PROGRAMA' => ['3.2', 23],
            ],
            'relacion' => [
                'INSCRITO' => ['3.1', 22],
            ],
            'retiros' => [
                'RETIRO_ESTUDIANTIL' => ['3.8', 36],
            ],
        ],
        'extension' => [
            'actividad cultural' => [
                'ACTIVIDAD_CULTURAL' => ['11.5.1', 160],
                'ACT_CULTURAL_REC_HUMANO' => ['11.5.2', 162],
            ],
            'consultoría' => [
                'CONSULTORIA' => ['11.3.1', 147],
                'CONSULTORIA_REC_HUMANO' => ['11.3.2', 157],
            ],
            'educación continua' => [
                'EDUCACION_CONTINUA' => ['11.2.1', 145],
                'EDUCACION_CONTINUA_DOCENTES' => ['11.2.2', 146],
                'EDUCAC_CONTINUA_BENEFICIARIOS' => ['11.2.3', 146],
            ],
            'evento cultural' => [
                'EVENTO_CULTURAL' => ['11.4.1', 158],
                'EVENTO_CULT_BENEFICIARIOS' => ['11.4.3', 160],
            ],
            'proyecto de extensión' => [
                'PROY_EXT_AREA_TRABAJO' => ['11.7.2', 171],
                'PROY_EXT_CICLO_VITAL' => ['11.7.3', 172],
                'PROY_EXT_ENTIDAD_NACIONAL' => ['11.7.4', 173],
                'PROY_EXT_FUENTE_INTERNACIONAL' => ['11.7.6', 175],
                'PROY_EXT_FUENTE_NACIONAL' => ['11.7.5', 174],
                'PROY_EXT_OTRAS_ENTIDADES' => ['11.7.7', 175],
                'PROY_EXT_POBL_CONDICION' => ['11.7.8', 176],
                'PROY_EXT_POBL_GRUPO' => ['11.7.9', 177],
            ],
            'servicios de extensión' => [
                'SERV_EXT_AREA_TRABAJO' => ['11.6.2', 164],
                'SERV_EXT_CICLO_VITAL' => ['11.6.3', 165],
                'SERV_EXT_ENTIDAD_NACIONAL' => ['11.6.4', 165],
                'SERV_EXT_FUENTE_INTERNACIONAL' => ['11.6.6', 167],
                'SERV_EXT_FUENTE_NACIONAL' => ['11.6.5', 166],
                'SERV_EXT_OTRAS_ENTIDADES' => ['11.6.7', 168],
                'SERV_EXT_POBL_CONDICION' => ['11.6.8', 168],
                'SERV_EXT_POBL_GRUPO' => ['11.6.9', 170],
            ],
        ],
        'internacionalizacion' => [
            'Movilidad de docentes del exterior' => [
                'MOV_DOCENTE_HACIA_COLOMBIA' => ['9.4', 126],
            ],
            'convenios int' => [
                'CONVENIOS_INTERNACIONALES' => ['9.7.1', 137],
            ],
            'movilidad de docentes hacia el exterior' => [
                'MOV_DOCENTE_HACIA_EL_EXTERIOR' => ['9.3', 123],
            ],
            'movilidad de estudiantes del exterior hacia Colombia' => [
                'MOV_ESTUD_HACIA_COLOMBIA' => ['9.2', 119],
            ],
            'movilidad de estudiantes hacia el exterior' => [
                'MOV_ESTUD_HACIA_EL_EXTERIOR' => ['9.1', 117],
            ],
            'movilidad de personal administrativo hacia el exterior' => [
                'MOV_ADMITIVO_HACIA_EL_EXTERIOR' => ['9.5', 130],
            ],
        ],
        'investigacion' => [
            'otras actividades de investigación' => [
                'OTRAS_ACTIV_FTE_INTERNACIONAL' => ['12.5.2', 199],
                'OTRAS_ACTIV_FTE_NACIONAL' => ['12.5.1', 198],
                'OTRAS_ACTIV_GASTOS' => ['12.5.3', 200],
            ],
            'proyectos de investigación' => [
                'PROYECTOS_INVESTIGACION' => ['12.6.1', 201],
                'PROY_INVESTIGAD_EXTERNOS_IES' => ['12.6.10', 209],
                'PROY_INVESTIGAD_INTERNOS_IES' => ['12.6.9', 206],
                'PROY_INVEST_CENTRO' => ['12.6.2', 202],
                'PROY_INVEST_FTE_INTERNACIONAL' => ['12.6.4', 204],
                'PROY_INVEST_FTE_NACIONAL' => ['12.6.3', 203],
                'PROY_INVEST_GRUPO' => ['12.6.6', 205],
                'PROY_INVEST_RED' => ['12.6.8', 205],
            ],
        ],
        'recurso-humano' => [
            'docentes universidad pública' => [
                'DOCENTE_CAPACITACION' => ['6.6', 69],
                'DOCENTE_UNIVERSIDAD_PUBLICA' => ['6.8', 72],
            ],
        ],
    ];

    /**
     * Declara en cada hoja aplicable las advertencias que le corresponden.
     * Debe ejecutarse después de `ReglasNegocioDefinicion::aplicar()`: la
     * advertencia de periodo solo aplica donde la regla local de periodo
     * (`periodo_ref` en AÑO) está activa. Idempotente.
     */
    public static function aplicar(array $definicion, ?string $moduloSlug, ?string $plantillaSlug): array
    {
        // Periodo: complementarias (slug NULL) sin identidad verificable, no aplica.
        $hojas = self::PERIODO_ABIERTO[$moduloSlug ?? ''][$plantillaSlug ?? ''] ?? [];

        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            $referencia = $hojas[$hoja['name'] ?? ''] ?? null;

            if ($referencia !== null && self::periodoLocalActivo($hoja)) {
                $hoja = self::agregar($hoja, 'ADV_PERIODO_ABIERTO_HECAA', $referencia[0], $referencia[1]);
            }

            // Sprint 6.5: contexto externo de las columnas B (por hoja, sin depender del slug).
            $definicion['sheets'][$i] = self::agregarContextoExterno($hoja);
        }

        return $definicion;
    }

    private static function periodoLocalActivo(array $hoja): bool
    {
        foreach ($hoja['columns'] ?? [] as $columna) {
            if (($columna['name'] ?? null) === 'AÑO' && isset($columna['periodo_ref'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sprint 6.5: una advertencia por regla con las columnas de la hoja que
     * la declaran (`advertencia_documental`) y sus referencias del manual.
     */
    private static function agregarContextoExterno(array $hoja): array
    {
        $porRegla = [];

        foreach ($hoja['columns'] ?? [] as $columna) {
            if (isset($columna['advertencia_documental'], self::REGLAS[$columna['advertencia_documental']])) {
                $porRegla[$columna['advertencia_documental']][] = (string) $columna['name'];
            }
        }

        foreach ($porRegla as $id => $columnas) {
            if (in_array($id, array_column($hoja[self::CLAVE_HOJA] ?? [], 'id'), true)) {
                continue;
            }

            $fuentes = array_unique(array_map(
                static fn (string $c) => ObligatoriedadDocumental::para((string) $hoja['name'], $c)['fuente'] ?? '',
                $columnas
            ));

            $hoja[self::CLAVE_HOJA][] = ['id' => $id] + self::REGLAS[$id] + [
                'columnas' => $columnas,
                'fuente' => self::FUENTE . ', ' . implode('; ', array_filter($fuentes)),
            ];
        }

        return $hoja;
    }

    private static function agregar(array $hoja, string $id, string $seccion, int $pagina): array
    {
        foreach ($hoja[self::CLAVE_HOJA] ?? [] as $existente) {
            if (($existente['id'] ?? null) === $id) {
                return $hoja;
            }
        }

        $hoja[self::CLAVE_HOJA][] = ['id' => $id] + self::REGLAS[$id] + [
            'fuente' => self::FUENTE . ", sección {$seccion}, p. {$pagina}",
        ];

        return $hoja;
    }
}
