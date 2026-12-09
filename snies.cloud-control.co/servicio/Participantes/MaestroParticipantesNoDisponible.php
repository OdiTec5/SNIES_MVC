<?php

declare(strict_types=1);

namespace Servicio\Participantes;

/**
 * INC-003-A: la consulta al maestro de Participantes falló (conexión o SQL).
 * Nunca se interpreta como validación satisfactoria: `PrevalidacionController`
 * cierra la ejecución como error técnico.
 */
final class MaestroParticipantesNoDisponible extends \RuntimeException
{
}
