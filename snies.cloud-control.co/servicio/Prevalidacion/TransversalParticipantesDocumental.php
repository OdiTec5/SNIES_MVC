<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * INC-003-A: declaración cerrada y auditada de las hojas oficiales que se
 * validan contra el maestro de Participantes, y de su modo.
 *
 * Causa raíz que corrige: `AutoDefinicionService` (55 de las 57 plantillas)
 * nunca declaraba `participante_ref`, así que la validación transversal no se
 * ejecutaba en ninguna plantilla oficial. Decidir qué columna identifica al
 * participante es una decisión de negocio; por eso no se infiere del nombre
 * de la columna, sino que se declara aquí hoja por hoja (diagnóstico INC-003,
 * matriz `02_matriz_transversal.tsv`, decisiones D1 y D3 del propietario).
 *
 * Clave: nombre de la hoja oficial (único en las 57 plantillas activas, el
 * mismo criterio que `ObligatoriedadDocumental`), así alcanza también a las
 * plantillas sin slug. `plantilla` es el slug, o el nombre cuando no tiene
 * slug; solo lo usan los listados, que no abren el archivo oficial.
 *
 * Modos (D3):
 * - `obligatorio`: el NUM_DOCUMENTO debe existir en el maestro y, si la hoja
 *   trae PRIMER_NOMBRE/PRIMER_APELLIDO, deben coincidir con un mismo registro.
 * - `si_existe`: si el documento está en el maestro se comparan los nombres
 *   disponibles; si no está, no hay error de inexistencia.
 * - excluida: la hoja no figura aquí (sin validación transversal).
 *
 * Exclusiones que se conservan (grupo C): la maestra `participante`, los
 * trámites de cambio de documento (`inscritos`, `actualizar`), las exclusiones
 * aprobadas por slug (`relacion`, `programa`, ver `TransversalParticipantesSaneador`,
 * que sigue aplicándose después), los investigadores externos a la IES y,
 * pendiente por ambigüedad, INTEGRANTES_ORGANO_GOBIERNO (2200): el máximo
 * órgano de gobierno incluye por ley miembros externos a la institución.
 */
final class TransversalParticipantesDocumental
{
    public const MODO_OBLIGATORIO = 'obligatorio';
    public const MODO_SI_EXISTE = 'si_existe';

    /** Versión del motor desde la que existe esta validación en las plantillas oficiales (aviso del resultado). */
    public const DESDE_VERSION_MOTOR = '1.1.0';

    private const COLUMNA_DOCUMENTO = 'NUM_DOCUMENTO';

    /** @var array<string, string> encabezado oficial => campo del maestro */
    private const COLUMNAS_COMPARABLES = [
        'PRIMER_NOMBRE' => 'primer_nombre',
        'PRIMER_APELLIDO' => 'primer_apellido',
    ];

    /** @var array<string, array{plantilla: string, modo: string}> hoja oficial => plantilla y modo */
    private const HOJAS = [
        // Grupo A (D1): estudiantes, identificados solo por documento.
        'ADMITIDO' => ['plantilla' => 'admitidos', 'modo' => self::MODO_OBLIGATORIO],
        'ESTUDIANTE_APOYOS' => ['plantilla' => 'financiero', 'modo' => self::MODO_OBLIGATORIO],
        'ESTUDIANTE_PRIMER_CURSO' => ['plantilla' => 'primer', 'modo' => self::MODO_OBLIGATORIO],
        'ESTUDIANTE_ARTICULACION' => ['plantilla' => 'articulacion', 'modo' => self::MODO_OBLIGATORIO],
        'ESTUDIANTE_ESTRATEG_COBERTURA' => ['plantilla' => 'cobertura', 'modo' => self::MODO_OBLIGATORIO],
        'GRADUADO' => ['plantilla' => 'graduados', 'modo' => self::MODO_OBLIGATORIO],
        'MATERIAS_MATRICULADO' => ['plantilla' => 'materias', 'modo' => self::MODO_OBLIGATORIO],
        'MATRICULADO' => ['plantilla' => 'matriculados', 'modo' => self::MODO_OBLIGATORIO],
        'RETIRO_ESTUDIANTIL' => ['plantilla' => 'retiros', 'modo' => self::MODO_OBLIGATORIO],
        'MATRICULADO_MASIVO' => ['plantilla' => 'Matriculados Masivos', 'modo' => self::MODO_OBLIGATORIO],
        'GRADUADO_MASIVO' => ['plantilla' => 'Graduados Masivos', 'modo' => self::MODO_OBLIGATORIO],
        'PRIMER_CURSO_MASIVO' => ['plantilla' => 'Estudiantes primer curso masivo', 'modo' => self::MODO_OBLIGATORIO],
        'CARACTERIZACION_DESDE_2025_2' => ['plantilla' => 'Plantilla_caracterizacion_politica_de_gratuidad_IES_publicas_desde_2025-2', 'modo' => self::MODO_OBLIGATORIO],
        'MOV_ESTUD_HACIA_EL_EXTERIOR' => ['plantilla' => 'movilidad de estudiantes hacia el exterior', 'modo' => self::MODO_OBLIGATORIO],
        // Grupo A (D1): docentes (las notas de 2199 remiten a «PARTICIPANTE»).
        'DOCENTE_PUNTOS_AGREGADOS' => ['plantilla' => 'docente puntos agregados', 'modo' => self::MODO_OBLIGATORIO],
        'DOCENTE_UNIVERSIDAD_PUBLICA' => ['plantilla' => 'docentes universidad pública', 'modo' => self::MODO_OBLIGATORIO],
        'DOCENTE_CONTRATO' => ['plantilla' => 'docentes universidad pública', 'modo' => self::MODO_OBLIGATORIO],
        'DOCENTE_CAPACITACION' => ['plantilla' => 'docentes universidad pública', 'modo' => self::MODO_OBLIGATORIO],
        'EDUCACION_CONTINUA_DOCENTES' => ['plantilla' => 'educación continua', 'modo' => self::MODO_OBLIGATORIO],
        'MOV_DOCENTE_HACIA_EL_EXTERIOR' => ['plantilla' => 'movilidad de docentes hacia el exterior', 'modo' => self::MODO_OBLIGATORIO],
        // Grupo B (D1): participantes institucionales que deben estar en el maestro.
        'UNIDAD_ORGANIZACIONAL' => ['plantilla' => 'organizacional', 'modo' => self::MODO_OBLIGATORIO], // documento de la autoridad (misma población que AUTORIDAD)
        'AUTORIDAD' => ['plantilla' => 'autoridades', 'modo' => self::MODO_OBLIGATORIO],
        'DIRECTIVO' => ['plantilla' => 'directivos', 'modo' => self::MODO_OBLIGATORIO],
        'MOV_ADMITIVO_HACIA_EL_EXTERIOR' => ['plantilla' => 'movilidad de personal administrativo hacia el exterior', 'modo' => self::MODO_OBLIGATORIO],
        'GRUPO_INVESTIGAD_INTERNOS_IES' => ['plantilla' => 'grupos de investigación', 'modo' => self::MODO_OBLIGATORIO],
        'PROY_INVESTIGAD_INTERNOS_IES' => ['plantilla' => 'proyectos de investigación', 'modo' => self::MODO_OBLIGATORIO],
        'ACT_BIENESTAR_REC_HUMANO' => ['plantilla' => 'actividad de bienestar', 'modo' => self::MODO_OBLIGATORIO],
        'ACT_CULTURAL_REC_HUMANO' => ['plantilla' => 'actividad cultural', 'modo' => self::MODO_OBLIGATORIO],
        'CONSULTORIA_REC_HUMANO' => ['plantilla' => 'consultoría', 'modo' => self::MODO_OBLIGATORIO],
        'EVENTO_CULT_REC_HUMANO' => ['plantilla' => 'evento cultural', 'modo' => self::MODO_OBLIGATORIO],
        // Modo 2 (D3): personas del exterior. No deben preexistir en el maestro
        // (sin error de inexistencia); si su documento ya está registrado, el
        // nombre y el apellido deben coincidir con ese mismo registro.
        'MOV_DOCENTE_HACIA_COLOMBIA' => ['plantilla' => 'Movilidad de docentes del exterior', 'modo' => self::MODO_SI_EXISTE],
        'MOV_ESTUD_HACIA_COLOMBIA' => ['plantilla' => 'movilidad de estudiantes del exterior hacia Colombia', 'modo' => self::MODO_SI_EXISTE],
        'MOV_ADMITIVO_HACIA_COLOMBIA' => ['plantilla' => 'movilidad de personal administrativo del exterior hacia Colombia', 'modo' => self::MODO_SI_EXISTE],
    ];

    /** @return array{plantilla: string, modo: string}|null */
    public static function para(string $hoja): ?array
    {
        return self::HOJAS[$hoja] ?? null;
    }

    /** @return array<string, array{plantilla: string, modo: string}> */
    public static function todas(): array
    {
        return self::HOJAS;
    }

    /**
     * Declara la referencia en la columna de una hoja registrada. Las demás
     * hojas y columnas no cambian.
     *
     * @param array<string, mixed> $columna
     * @return array<string, mixed>
     */
    public static function aplicar(array $columna, string $hoja): array
    {
        $declaracion = self::para($hoja);
        $nombre = (string) ($columna['name'] ?? '');

        if ($declaracion === null) {
            return $columna;
        }

        if ($nombre === self::COLUMNA_DOCUMENTO) {
            $columna['participante_ref'] = 'num_documento';

            if ($declaracion['modo'] === self::MODO_SI_EXISTE) {
                $columna['participante_modo'] = self::MODO_SI_EXISTE;
            }
        }

        if (isset(self::COLUMNAS_COMPARABLES[$nombre])) {
            $columna['comparar_con_participante'] = self::COLUMNAS_COMPARABLES[$nombre];
        }

        return $columna;
    }

    /** Indicador de los listados (sin E/S): `$clave` es el slug, o el nombre si no tiene slug. */
    public static function tienePlantilla(?string $clave): bool
    {
        if ($clave === null || $clave === '') {
            return false;
        }

        foreach (self::HOJAS as $declaracion) {
            if ($declaracion['plantilla'] === $clave) {
                return true;
            }
        }

        return false;
    }

    /**
     * Comprobaciones transversales que el motor ejecuta con una definición YA
     * SANEADA (la misma que recibe el motor), para el aviso del resultado.
     *
     * @return list<array{hoja: string, documento: string, modo: string, compara: list<string>}>
     */
    public static function resumen(array $definicionSaneada): array
    {
        $resumen = [];

        foreach ($definicionSaneada['sheets'] ?? [] as $hoja) {
            $documento = null;
            $modo = self::MODO_OBLIGATORIO;
            $compara = [];

            foreach ($hoja['columns'] ?? [] as $columna) {
                if (($columna['participante_ref'] ?? null) === 'num_documento') {
                    $documento = (string) $columna['name'];
                    $modo = ($columna['participante_modo'] ?? null) === self::MODO_SI_EXISTE ? self::MODO_SI_EXISTE : self::MODO_OBLIGATORIO;
                }

                if (isset($columna['comparar_con_participante'])) {
                    $compara[] = (string) $columna['name'];
                }
            }

            if ($documento !== null) {
                $resumen[] = ['hoja' => (string) $hoja['name'], 'documento' => $documento, 'modo' => $modo, 'compara' => $compara];
            }
        }

        return $resumen;
    }
}
