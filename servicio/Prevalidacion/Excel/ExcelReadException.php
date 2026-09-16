<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

/**
 * Error TÉCNICO de lectura de un archivo Excel (corrupto, ilegible,
 * formato no soportado, archivo inexistente). Nunca representa un error
 * de datos — esos los produce PrevalidationEngine, no esta clase.
 */
class ExcelReadException extends \RuntimeException
{
}
