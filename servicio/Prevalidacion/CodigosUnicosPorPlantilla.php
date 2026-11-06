<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar", Regla 1: mapa declarativo mínimo de slug de
 * plantilla -> columna(s) que representan su CÓDIGO PRINCIPAL y que, por eso,
 * deben ser únicas dentro de su propia hoja.
 *
 * Por qué existe este mapa (auditoría real, no suposición): las 22
 * plantillas oficiales reales de los 4 módulos (ninguna tiene hoy una
 * definición curada en `DefinicionesPorPlantilla::MAPA` — todas usan
 * `AutoDefinicionService`) repiten el MISMO nombre de columna código en
 * varias hojas del mismo archivo con un significado distinto según la hoja:
 *
 *   - "proyectos de investigación": CODIGO_PROYECTO es la clave única de la
 *     hoja principal PROYECTOS_INVESTIGACION, pero se repite legítimamente
 *     como referencia (una fila por relación) en PROY_INVEST_CENTRO,
 *     PROY_INVEST_GRUPO, PROY_INVEST_RED, PROY_INVEST_PRODUCTO, etc.
 *   - "redes de investigación": CODIGO_RED es único en REDES, pero se repite
 *     como referencia en RED_IES y RED_INTEGRANTES.
 *   - "convenios internacionales": CODIGO_CONVENIO es único en
 *     CONVENIOS_INTERNACIONALES, pero se repite en
 *     CONVENIOS_INTERNAC_INSTUCIONES.
 *
 * Ningún patrón de nombre (p. ej. "toda columna que empiece por CODIGO_ es
 * única", o "toda columna COD_ es única") distingue de forma confiable estos
 * dos casos — depende de CUÁL hoja es la "hoja principal" de esa plantilla
 * en concreto, un hecho de negocio que no está en ningún otro lugar del
 * código. Por eso este mapa declara explícitamente, por plantilla, la ÚNICA
 * hoja+columna que debe validarse como única — nunca se infiere.
 *
 * CODIGO_UNIDAD_ORGANIZACIONAL (presente en varias plantillas de Extensión y
 * Bienestar) NUNCA aparece en este mapa: identifica la unidad organizacional
 * que reporta, no un registro individual, y se repite legítimamente entre
 * filas de la misma hoja (varias actividades/proyectos de la misma unidad).
 * NUM_DOCUMENTO tampoco aparece nunca: identifica personas (investigadores,
 * recurso humano), que participan repetidamente en distintos
 * proyectos/actividades — su repetición es siempre legítima.
 *
 * Plantillas de los 4 módulos auditadas SIN ninguna columna código elegible
 * (no aparecen en este mapa porque genuinamente no tienen una, no por
 * omisión): "otras actividades de investigación" (OTRAS_ACTIV_*, sin
 * columna CODIGO_* en ninguna hoja), "programas presenciales ofrecidos en
 * el exterior" y las 6 plantillas "Movilidad de ..." de Internacionalización
 * (su único CODIGO_CONVENIO es en sí mismo una referencia OPCIONAL a un
 * convenio externo, nunca la clave de la propia fila de movilidad).
 *
 * Este mapa lo consume únicamente `AutoDefinicionService::generar()`, que
 * añade `'unique_within_sheet' => true` a la columna indicada de la
 * definición GENÉRICA que ya deriva del archivo oficial real — no inventa
 * ninguna hoja/columna que ExcelReader no haya encontrado realmente. Una
 * plantilla con definición CURADA a mano en `DefinicionesPorPlantilla::MAPA`
 * nunca pasa por aquí: declara `unique_within_sheet` directamente en su
 * propia clase si lo necesita.
 */
class CodigosUnicosPorPlantilla
{
    /** @var array<string, list<array{hoja: string, columna: string}>> */
    private const MAPA = [
        'centros de investigación' => [
            ['hoja' => 'CENTRO_INVESTIGACION', 'columna' => 'CODIGO_CENTRO'],
        ],
        'grupos de investigación' => [
            ['hoja' => 'GRUPO_INVESTIGACION', 'columna' => 'CODIGO_GRUPO'],
        ],
        'productos de investigación' => [
            ['hoja' => 'PRODUCTOS', 'columna' => 'CODIGO_PRODUCTO'],
        ],
        'proyectos de investigación' => [
            ['hoja' => 'PROYECTOS_INVESTIGACION', 'columna' => 'CODIGO_PROYECTO'],
        ],
        'redes de investigación' => [
            ['hoja' => 'REDES', 'columna' => 'CODIGO_RED'],
        ],
        'convenios int' => [
            ['hoja' => 'CONVENIOS_INTERNACIONALES', 'columna' => 'CODIGO_CONVENIO'],
        ],
        'actividad cultural' => [
            ['hoja' => 'ACTIVIDAD_CULTURAL', 'columna' => 'CODIGO_ACTIVIDAD'],
        ],
        'consultoría' => [
            ['hoja' => 'CONSULTORIA', 'columna' => 'CODIGO_CONSULTORIA'],
        ],
        'cursos' => [
            ['hoja' => 'CURSO', 'columna' => 'CODIGO_CURSO'],
        ],
        'educación continua' => [
            ['hoja' => 'EDUCACION_CONTINUA', 'columna' => 'CODIGO_CURSO'],
        ],
        'evento cultural' => [
            ['hoja' => 'EVENTO_CULTURAL', 'columna' => 'CODIGO_EVENTO'],
        ],
        'proyecto de extensión' => [
            ['hoja' => 'PROYECTOS_EXTENSION', 'columna' => 'CODIGO_PROYECTO'],
        ],
        'servicios de extensión' => [
            ['hoja' => 'SERVICIOS_EXTENSION', 'columna' => 'CODIGO_SERVICIO'],
        ],
        'actividad de bienestar' => [
            ['hoja' => 'ACTIVIDAD_BIENESTAR', 'columna' => 'CODIGO_ACTIVIDAD'],
        ],
    ];

    /**
     * @return list<array{hoja: string, columna: string}>
     */
    public static function paraSlug(?string $slug): array
    {
        if ($slug === null || !isset(self::MAPA[$slug])) {
            return [];
        }

        return self::MAPA[$slug];
    }
}
