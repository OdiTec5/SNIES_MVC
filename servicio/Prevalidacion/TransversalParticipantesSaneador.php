<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * Sprint "Corrección de configuración transversal y definiciones de
 * plantillas", sección 4: punto único de saneamiento de la validación
 * transversal de participantes, aplicado por
 * `DefinicionesPorPlantilla::resolverParaPrevalidar()` DESPUÉS de resolver
 * la definición (curada o automática) y ANTES de que el motor la use.
 *
 * No crea un octavo validador ni modifica `ParticipantesValidator`/
 * `ParticipanteDatosValidator` — ambos siguen siendo genéricos y
 * puramente declarativos. Este saneador solo decide, por plantilla, si las
 * claves `participante_ref`/`comparar_con_participante` que una definición
 * ya declara deben conservarse o eliminarse antes de llegar al motor.
 *
 * Reglas (aprobadas, no se agregan condiciones adicionales):
 *
 * 1. Exclusión explícita por slug (lista cerrada, ver
 *    `EXCLUSIONES`): si la plantilla está excluida, se eliminan esas
 *    claves de TODAS sus columnas, sin importar qué campos declare — la
 *    exclusión es incondicional.
 * 2. NUM_DOCUMENTO como ancla obligatoria, por hoja (Sprint "Ajuste
 *    funcional — validación transversal según los campos disponibles en
 *    cada plantilla"): la validación transversal solo se activa en una
 *    hoja cuando esa MISMA hoja declara una columna con
 *    `participante_ref => 'num_documento'`. Si no la declara, se elimina
 *    cualquier `comparar_con_participante` presente en esa hoja — nunca se
 *    intenta identificar un participante solo por nombre/apellido aislado
 *    (caso E del encargo), y nunca se combinan columnas de hojas distintas
 *    (cada hoja se evalúa por separado).
 *    Cuando SÍ declara NUM_DOCUMENTO, se conservan TODAS las columnas
 *    `comparar_con_participante` que esa misma hoja declare — pueden ser
 *    cero (caso A: solo documento), una (casos B/C: documento + nombre, o
 *    documento + apellido) o dos (caso D: los tres campos). Antes de este
 *    sprint se exigían las tres a la vez ("todo o nada"); ahora la
 *    comparación se adapta a lo que la plantilla realmente declare,
 *    siempre anclada al documento. `ParticipantesValidator` (existencia
 *    por documento) y `ParticipanteDatosValidator` (comparación conjunta
 *    de las columnas comparables presentes, sea una o dos) ya soportaban
 *    esto de forma genérica sin ningún cambio — solo este saneador
 *    cambia.
 *
 * Deliberadamente NO toca `participante_ref => 'id_participante'`: ese
 * identificador no forma parte de la regla de los campos
 * (NUM_DOCUMENTO [+ PRIMER_NOMBRE] [+ PRIMER_APELLIDO]) que este sprint
 * regula; ninguna definición real del proyecto lo usa hoy.
 *
 * No modifica ninguna otra clave de la definición (`required`, `type`,
 * `max_length`, `allowed_values`, `relations`, `periodo_ref`, `read_as`):
 * las cuatro validaciones generales (Structure/Completeness/Format/
 * Consistency) siguen funcionando exactamente igual para las plantillas
 * excluidas.
 */
final class TransversalParticipantesSaneador
{
    /** @var list<string> Slugs excluidos de la validación transversal de participantes (decisión aprobada). */
    private const EXCLUSIONES = [
        'relacion',
        'programa',
        'complementaria',
        'convenios int',
        'derechos pecuniarios hasta 2017',
        'valor matrícula por programa hasta 2017',
    ];

    public static function estaExcluida(?string $slug): bool
    {
        return $slug !== null && in_array($slug, self::EXCLUSIONES, true);
    }

    /**
     * Sprint "Corrección de estado visual de validación transversal":
     * única fuente de verdad para saber si una definición YA SANEADA
     * (resultado real de `sanear()`, nunca la definición cruda sin pasar
     * por aquí) tiene realmente activa la validación transversal de
     * participantes en alguna de sus hojas.
     *
     * Deliberadamente NO vuelve a ejecutar `sanear()` — solo lee el
     * resultado que el llamador ya obtuvo (de `resolverParaPrevalidar()` o
     * de aplicar `sanear()` directamente), reutilizando el mismo chequeo
     * `hojaTieneLosTresCampos()` que ya usa el saneador internamente (no
     * se duplica el algoritmo). Si la definición pasada NO fue saneada
     * (p. ej. se le pasa la definición cruda de una plantilla excluida),
     * el resultado sería incorrecto por diseño del llamador, no de este
     * método — por eso el nombre del parámetro lo deja explícito.
     */
    public static function tieneValidacionActiva(array $definicionSaneada): bool
    {
        foreach ($definicionSaneada['sheets'] ?? [] as $hoja) {
            if (self::hojaTieneDocumento($hoja['columns'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    public static function sanear(array $definicion, ?string $slug): array
    {
        if (!isset($definicion['sheets']) || !is_array($definicion['sheets'])) {
            return $definicion;
        }

        if (self::estaExcluida($slug)) {
            foreach ($definicion['sheets'] as $i => $hoja) {
                $definicion['sheets'][$i]['columns'] = self::limpiarColumnas($hoja['columns'] ?? []);
            }

            return $definicion;
        }

        foreach ($definicion['sheets'] as $i => $hoja) {
            $columnas = $hoja['columns'] ?? [];

            if (!self::hojaTieneDocumento($columnas)) {
                $definicion['sheets'][$i]['columns'] = self::limpiarColumnas($columnas);
            }
        }

        return $definicion;
    }

    /**
     * @param list<array<string, mixed>> $columnas
     */
    private static function hojaTieneDocumento(array $columnas): bool
    {
        foreach ($columnas as $columna) {
            if (($columna['participante_ref'] ?? null) === 'num_documento') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $columnas
     * @return list<array<string, mixed>>
     */
    private static function limpiarColumnas(array $columnas): array
    {
        foreach ($columnas as $i => $columna) {
            if (($columna['participante_ref'] ?? null) === 'num_documento') {
                unset($columnas[$i]['participante_ref']);
            }

            unset($columnas[$i]['comparar_con_participante']);
        }

        return $columnas;
    }
}
