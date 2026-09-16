<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Definiciones\DemoTemplate;

/**
 * SOLUCIÓN TEMPORAL: mapa en PHP de slug de plantilla -> definición de
 * prevalidación, mientras no exista un mecanismo definitivo para asociar
 * plantillas reales con su definición (p. ej. una tabla o columna en BD).
 *
 * No modifica el esquema de base de datos. Se reemplazará cuando se
 * construyan las definiciones reales de las 52 plantillas SNIES/HECAA.
 *
 * En esta fase solo mapea la plantilla de prueba "inscritos" (creada en
 * Fase 4) hacia DemoTemplate, únicamente para demostrar la integración
 * técnica real Excel -> PrevalidationEngine.
 */
class DefinicionesPorPlantilla
{
    /** @var array<string, callable(): array> */
    private const MAPA = [
        'inscritos' => [DemoTemplate::class, 'get'],
    ];

    public static function paraSlug(?string $slug): ?array
    {
        if ($slug === null || !isset(self::MAPA[$slug])) {
            return null;
        }

        return (self::MAPA[$slug])();
    }
}
