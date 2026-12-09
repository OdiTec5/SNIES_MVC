<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * INC-004-A: una tabla de referencia exigida por la definición no está
 * registrada, está vacía, no tiene códigos vigentes para el periodo o no se
 * pudo consultar. La comprobación no se ejecutó: `PrevalidacionController`
 * cierra la ejecución como error técnico (nunca como validación aprobada).
 */
final class ReferenciaNoDisponible extends \RuntimeException
{
}
