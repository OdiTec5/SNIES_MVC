<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteCasosParcialesRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteDatosRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteIncorporacionDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteMaestroSinIdDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipantesRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\RelacionInscritosTemplate;

/**
 * SOLUCIÓN TEMPORAL: mapa en PHP de slug de plantilla -> definición de
 * prevalidación, mientras no exista un mecanismo definitivo para asociar
 * plantillas reales con su definición (p. ej. una tabla o columna en BD).
 *
 * No modifica el esquema de base de datos. Se reemplazará cuando se
 * construyan las definiciones reales de las 52 plantillas SNIES/HECAA.
 *
 * Sprint 4H (corrección crítica original): 'inscritos' apuntaba a
 * `DemoTemplate` (una plantilla TÉCNICA de prueba con hojas ficticias
 * REGISTROS/DETALLE), lo que rechazaba cualquier archivo oficial real.
 * `DemoTemplate` ya NO se usa para ninguna plantilla real — solo la usan
 * directamente las pruebas del motor genérico (`PrevalidationEngineTest`),
 * que no pasan por este mapa.
 *
 * Sprint "Corrección de configuración transversal y definiciones de
 * plantillas" (corrección de una segunda asociación errónea, encontrada en
 * auditoría): la definición que Sprint 4H había creado para 'inscritos'
 * (`InscritosTemplate` original) en realidad correspondía, por evidencia
 * estructural, a la plantilla "Inscritos - relación de inscritos" —
 * ver docblock de `RelacionInscritosTemplate` (la misma clase, renombrada
 * y remapeada a `relacion`). `inscritos` ahora usa una clase `InscritosTemplate`
 * nueva, construida desde cero sobre el archivo oficial real de
 * "Actualizar documento inscritos" (6 columnas, ver su docblock).
 */
class DefinicionesPorPlantilla
{
    /** @var array<string, callable(): array> */
    private const MAPA = [
        'inscritos' => [InscritosTemplate::class, 'get'],
        'relacion' => [RelacionInscritosTemplate::class, 'get'],
        // Sprint 4F: entrada aditiva, solo para demostrar la validación
        // transversal de Participantes con datos reales — no toca 'inscritos'.
        'participantes-ref-demo' => [ParticipantesRefDemoTemplate::class, 'get'],
        // Sprint "Incorporación acumulativa de participantes": entrada
        // aditiva, solo para demostrar ParticipanteIncorporacionService
        // sobre el flujo HTTP real — ver docblock de la clase. NO es la
        // plantilla oficial «Participante» (esa todavía no tiene archivo
        // real cargado).
        'participante-incorporacion-demo' => [ParticipanteIncorporacionDemoTemplate::class, 'get'],
        // Sprint "Activación y cobertura real de la validación transversal
        // de participantes": entrada aditiva, solo para demostrar la regla
        // CONJUNTA completa (los 3 campos, vía TransversalParticipantesSaneador)
        // con datos reales sobre el flujo HTTP real — no toca ninguna
        // plantilla oficial real. Ver docblock de la clase: ninguna de las
        // 51 plantillas reales tiene hoy evidencia suficiente para activar
        // esta regla de forma genuina.
        'participante-datos-ref-demo' => [ParticipanteDatosRefDemoTemplate::class, 'get'],
        // Sprint "Ajuste funcional — validación transversal según los
        // campos disponibles en cada plantilla": dos entradas aditivas más
        // para demostrar, con el flujo HTTP real, los casos que antes no
        // existían (A/B con campos parciales) y la generación interna de
        // ID_PARTICIPANTE cuando la plantilla maestra no lo provee. Ver
        // docblock de cada clase.
        'participante-casos-parciales-ref-demo' => [ParticipanteCasosParcialesRefDemoTemplate::class, 'get'],
        'participante-maestro-sin-id-ref-demo' => [ParticipanteMaestroSinIdDemoTemplate::class, 'get'],
    ];

    public static function paraSlug(?string $slug): ?array
    {
        if ($slug === null || !isset(self::MAPA[$slug])) {
            return null;
        }

        return (self::MAPA[$slug])();
    }

    /**
     * Sprint "Corrección de estado visual de validación transversal":
     * única fuente de verdad, para TODAS las pantallas de listado
     * (`PlantillaController`, `MiModuloController`), de si una plantilla
     * tiene realmente activa la validación transversal de participantes
     * — a diferencia de `paraSlug() !== null` (lo que se usaba antes, y
     * que solo confirma "tiene definición curada", NO que esa definición
     * declare y conserve los tres campos tras el saneador).
     *
     * Deliberadamente pura y sin E/S, igual que `paraSlug()`: hoy solo
     * una definición CURADA puede llegar a declarar
     * `participante_ref`/`comparar_con_participante` (`AutoDefinicionService`
     * nunca los deriva — ver su docblock), así que una plantilla sin
     * entrada en `MAPA` nunca puede tener la validación transversal
     * activa, y no hace falta abrir su archivo Excel real para saberlo.
     * Si en el futuro `AutoDefinicionService` llegara a derivar estas
     * claves, este método debe revisarse — hoy sería incorrecto asumir
     * que una plantilla sin definición curada automáticamente la tiene.
     */
    public static function tieneValidacionTransversalActiva(?string $slug): bool
    {
        $curada = self::paraSlug($slug);

        if ($curada === null) {
            return false;
        }

        return TransversalParticipantesSaneador::tieneValidacionActiva(
            TransversalParticipantesSaneador::sanear($curada, $slug)
        );
    }

    /**
     * Tarea "Completar la preparación de las 52 plantillas": resuelve la
     * definición EFECTIVA a usar para ejecutar una prevalidación real.
     * Prioriza siempre la definición curada a mano (`paraSlug()`, idéntica
     * a como funcionaba antes de esta tarea); cuando no existe, intenta
     * derivar una definición GENÉRICA real a partir del archivo oficial
     * de la plantilla (`AutoDefinicionService`) en vez de bloquear la
     * prevalidación por completo.
     *
     * A diferencia de `paraSlug()` (pura, sin E/S — también la usan los
     * listados de plantillas en cada carga de página para la insignia
     * "Lista"/"Sin archivo"), este método SÍ abre y lee el archivo Excel
     * oficial cuando no hay definición curada. Por eso debe llamarse
     * únicamente en el momento real de ejecutar una prevalidación
     * (`PrevalidacionController::ejecutar()`), nunca desde un listado.
     *
     * Sprint 3B: tras el saneador, la definición (curada o automática) pasa
     * por `ReglasNegocioDefinicion::aplicar()`, que declara las reglas de
     * periodo, convenio y financiación internacional. `$moduloSlug` es
     * opcional para conservar las llamadas existentes: sin él solo se
     * aplica la regla de periodo (que no depende del módulo); las reglas
     * de convenio y financiación exigen conocer el módulo de la plantilla.
     *
     * @return array{definicion: ?array, origen: 'curada'|'auto'|'ninguna'}
     */
    public static function resolverParaPrevalidar(
        ?string $slug,
        string $nombrePlantilla,
        ?string $archivoOficialPathRelativo,
        ?string $moduloSlug = null
    ): array {
        $curada = self::paraSlug($slug);

        if ($curada !== null) {
            return [
                'definicion' => ReglasNegocioDefinicion::aplicar(
                    TransversalParticipantesSaneador::sanear($curada, $slug),
                    $moduloSlug,
                    $slug
                ),
                'origen' => 'curada',
            ];
        }

        if ($archivoOficialPathRelativo === null) {
            return ['definicion' => null, 'origen' => 'ninguna'];
        }

        $auto = (new AutoDefinicionService())->generar(base_path($archivoOficialPathRelativo), $nombrePlantilla, $slug);

        return $auto !== null
            ? [
                'definicion' => ReglasNegocioDefinicion::aplicar(
                    TransversalParticipantesSaneador::sanear($auto, $slug),
                    $moduloSlug,
                    $slug
                ),
                'origen' => 'auto',
            ]
            : ['definicion' => null, 'origen' => 'ninguna'];
    }
}
