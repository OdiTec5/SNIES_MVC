<?php

declare(strict_types=1);

namespace Servicio\Participantes;

/** INC-PROD-002 (D4): la importación nacional se detuvo antes de escribir para no perder registros. */
final class ImportacionMaestroBloqueada extends \RuntimeException
{
}
