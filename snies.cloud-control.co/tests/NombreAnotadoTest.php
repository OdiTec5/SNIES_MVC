<?php

declare(strict_types=1);

namespace Tests;

use Controlador\PrevalidacionController;
use PHPUnit\Framework\TestCase;

/**
 * Sprint 6.1: sufijo del Excel anotado según los contadores persistidos.
 */
class NombreAnotadoTest extends TestCase
{
    private static function nombre(string $original, int $errores, int $advertencias): string
    {
        $c = new PrevalidacionController();

        return (new \ReflectionMethod($c, 'nombreDescargaAnotado'))->invoke($c, $original, $errores, $advertencias);
    }

    public function test_cuatro_escenarios(): void
    {
        self::assertSame('Matriculados_2026_con_errores.xlsx', self::nombre('Matriculados 2026.xlsx', 3, 0), 'Solo errores.');
        self::assertSame('Matriculados_2026_con_advertencias.xlsx', self::nombre('Matriculados 2026.xlsx', 0, 8), 'Solo advertencias.');
        self::assertSame('Matriculados_2026_con_errores.xlsx', self::nombre('Matriculados 2026.xlsx', 1, 8), 'Errores y advertencias.');
        self::assertSame('Matriculados_2026_con_errores.xlsx', self::nombre('Matriculados 2026.xlsx', 0, 0), 'Sin hallazgos: comportamiento anterior.');
    }

    public function test_saneamiento_y_extension_se_conservan(): void
    {
        self::assertSame('Proyectos_v__lido_con_advertencias.xlsx', self::nombre('../carpeta/Proyectos válido.xlsx', 0, 1));
        // Saneamiento existente (byte a byte): "ñ" (2 bytes) -> "__"; la extensión se conserva.
        self::assertSame('___con_advertencias.xls', self::nombre('ñ.xls', 0, 2));
        self::assertSame('sin_extension_con_errores.xlsx', self::nombre('sin_extension', 2, 0));
    }
}
