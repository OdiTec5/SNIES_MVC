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
        // Complementarias (slug NULL): sin identidad verificable, no aplica.
        $hojas = self::PERIODO_ABIERTO[$moduloSlug ?? ''][$plantillaSlug ?? ''] ?? null;

        if ($hojas === null) {
            return $definicion;
        }

        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            $referencia = $hojas[$hoja['name'] ?? ''] ?? null;

            if ($referencia === null || !self::periodoLocalActivo($hoja)) {
                continue;
            }

            $definicion['sheets'][$i] = self::agregar($hoja, 'ADV_PERIODO_ABIERTO_HECAA', $referencia[0], $referencia[1]);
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
