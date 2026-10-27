<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteIncorporacionDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipantesRefDemoTemplate;

/**
 * SOLUCIÓN TEMPORAL: mapa en PHP de slug de plantilla -> definición de
 * prevalidación, mientras no exista un mecanismo definitivo para asociar
 * plantillas reales con su definición (p. ej. una tabla o columna en BD).
 *
 * No modifica el esquema de base de datos. Se reemplazará cuando se
 * construyan las definiciones reales de las 52 plantillas SNIES/HECAA.
 *
 * Sprint 4H (corrección crítica): 'inscritos' apuntaba a `DemoTemplate`
 * (una plantilla TÉCNICA de prueba con hojas ficticias REGISTROS/DETALLE),
 * lo que rechazaba cualquier archivo oficial real. Ahora apunta a
 * `InscritosTemplate`, construida a partir del archivo oficial real
 * (ver docblock de esa clase). `DemoTemplate` ya NO se usa para ninguna
 * plantilla real — solo la usan directamente las pruebas del motor
 * genérico (`PrevalidationEngineTest`), que no pasan por este mapa.
 */
class DefinicionesPorPlantilla
{
    /** @var array<string, callable(): array> */
    private const MAPA = [
        'inscritos' => [InscritosTemplate::class, 'get'],
        // Sprint 4F: entrada aditiva, solo para demostrar la validación
        // transversal de Participantes con datos reales — no toca 'inscritos'.
        'participantes-ref-demo' => [ParticipantesRefDemoTemplate::class, 'get'],
        // Sprint "Incorporación acumulativa de participantes": entrada
        // aditiva, solo para demostrar ParticipanteIncorporacionService
        // sobre el flujo HTTP real — ver docblock de la clase. NO es la
        // plantilla oficial «Participante» (esa todavía no tiene archivo
        // real cargado).
        'participante-incorporacion-demo' => [ParticipanteIncorporacionDemoTemplate::class, 'get'],
    ];

    public static function paraSlug(?string $slug): ?array
    {
        if ($slug === null || !isset(self::MAPA[$slug])) {
            return null;
        }

        return (self::MAPA[$slug])();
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
     * @return array{definicion: ?array, origen: 'curada'|'auto'|'ninguna'}
     */
    public static function resolverParaPrevalidar(
        ?string $slug,
        string $nombrePlantilla,
        ?string $archivoOficialPathRelativo
    ): array {
        $curada = self::paraSlug($slug);

        if ($curada !== null) {
            return ['definicion' => $curada, 'origen' => 'curada'];
        }

        if ($archivoOficialPathRelativo === null) {
            return ['definicion' => null, 'origen' => 'ninguna'];
        }

        $auto = (new AutoDefinicionService())->generar(base_path($archivoOficialPathRelativo), $nombrePlantilla);

        return $auto !== null
            ? ['definicion' => $auto, 'origen' => 'auto']
            : ['definicion' => null, 'origen' => 'ninguna'];
    }
}
