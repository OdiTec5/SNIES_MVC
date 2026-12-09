<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

/**
 * LIB-C (SEG-007, PER-001): el libro supera los límites preventivos de
 * procesamiento (`ExcelReader::comprobarLimites()`). Es un rechazo
 * controlado, no un error de datos ni una optimización: el archivo no se
 * trunca ni se procesa parcialmente. El mensaje está redactado para el
 * usuario (sin rutas ni detalles internos).
 */
class ExcelLimiteException extends ExcelReadException
{
}
