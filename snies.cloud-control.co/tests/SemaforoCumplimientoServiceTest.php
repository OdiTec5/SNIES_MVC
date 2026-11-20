<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\SemaforoCumplimientoService;

/**
 * Prueba PURA (sin base de datos) del semáforo de cumplimiento — Sprint
 * "Dashboard institucional: calendario, semáforo, progreso y
 * estadísticas".
 */
class SemaforoCumplimientoServiceTest extends TestCase
{
    public function test_sin_corte_aplicable_devuelve_gris_sin_informacion(): void
    {
        $resultado = (new SemaforoCumplimientoService())->evaluar(
            null, totalRequeridas: 5, completadas: 0, conErrores: 0, hoy: new \DateTimeImmutable('2026-01-01')
        );

        self::assertSame(SemaforoCumplimientoService::GRIS, $resultado['estado']);
        self::assertSame('Sin información', $resultado['etiqueta']);
    }

    public function test_sin_plantillas_requeridas_devuelve_gris_aunque_haya_corte(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 0, completadas: 0, conErrores: 0, hoy: new \DateTimeImmutable('2026-01-01')
        );

        self::assertSame(SemaforoCumplimientoService::GRIS, $resultado['estado']);
    }

    public function test_todas_completas_devuelve_verde(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 5, conErrores: 0, hoy: new \DateTimeImmutable('2026-05-01')
        );

        self::assertSame(SemaforoCumplimientoService::VERDE, $resultado['estado']);
    }

    /**
     * Verde incluso cuando el plazo interno YA venció, si todo quedó
     * completo — el estado refleja la situación ACTUAL, nunca inventa
     * un atraso que ya no existe.
     */
    public function test_todas_completas_despues_del_corte_sigue_siendo_verde(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 5, conErrores: 0, hoy: new \DateTimeImmutable('2026-07-15')
        );

        self::assertSame(SemaforoCumplimientoService::VERDE, $resultado['estado']);
    }

    public function test_plazo_vencido_e_incompleto_devuelve_rojo(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 3, conErrores: 1, hoy: new \DateTimeImmutable('2026-07-01')
        );

        self::assertSame(SemaforoCumplimientoService::ROJO, $resultado['estado']);
    }

    public function test_proximo_a_vencer_con_pendientes_devuelve_amarillo(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 2, conErrores: 0, hoy: new \DateTimeImmutable('2026-06-15')
        );

        self::assertSame(SemaforoCumplimientoService::AMARILLO, $resultado['estado']);
        self::assertSame('Próximo a vencer', $resultado['etiqueta']);
    }

    public function test_sin_ninguna_actividad_y_lejos_del_corte_devuelve_gris_sin_iniciar(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 0, conErrores: 0, hoy: new \DateTimeImmutable('2026-02-01')
        );

        self::assertSame(SemaforoCumplimientoService::GRIS, $resultado['estado']);
        self::assertSame('Sin iniciar', $resultado['etiqueta']);
    }

    public function test_avance_parcial_lejos_del_corte_devuelve_amarillo_en_progreso(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 2, conErrores: 0, hoy: new \DateTimeImmutable('2026-02-01')
        );

        self::assertSame(SemaforoCumplimientoService::AMARILLO, $resultado['estado']);
        self::assertSame('En progreso', $resultado['etiqueta']);
    }

    /**
     * Un reporte con errores en su última prevalidación cuenta como
     * "con errores", no como completado — sigue siendo posible llegar a
     * rojo/amarillo con conErrores > 0 aunque completadas == 0.
     */
    public function test_con_errores_y_plazo_vencido_sigue_siendo_rojo(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 3, completadas: 0, conErrores: 3, hoy: new \DateTimeImmutable('2026-07-02')
        );

        self::assertSame(SemaforoCumplimientoService::ROJO, $resultado['estado']);
    }

    public function test_el_resultado_incluye_el_titulo_y_la_fecha_del_corte_aplicado(): void
    {
        $corte = ['fecha' => new \DateTimeImmutable('2026-06-30'), 'titulo' => 'Primer Semestre · Corte'];

        $resultado = (new SemaforoCumplimientoService())->evaluar(
            $corte, totalRequeridas: 5, completadas: 1, conErrores: 0, hoy: new \DateTimeImmutable('2026-06-20')
        );

        self::assertSame('Primer Semestre · Corte', $resultado['corte_titulo']);
        self::assertSame('2026-06-30', $resultado['corte_fecha']);
    }
}
