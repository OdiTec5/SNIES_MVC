<?php

declare(strict_types=1);

namespace Servicio\Dashboard;

/**
 * Semáforo de cumplimiento (Sprint "Dashboard institucional"). Pura y
 * sin E/S: recibe el corte ya resuelto (`CalendarioInstitucionalService::corteParaModulo()`)
 * y los conteos ya calculados (`DashboardMetricsService::progresoPorModulo()`),
 * nunca vuelve a consultar la base de datos ni a tocar datos reales —
 * esto permite probar toda la lógica de estados con PHPUnit puro, sin
 * fixtures de base de datos.
 *
 * Reglas tal como las exige el encargo:
 * - Verde: completado (sin pendientes ni errores).
 * - Rojo: el plazo interno ya venció y el módulo sigue incompleto.
 * - Amarillo: el plazo interno está próximo a vencer y quedan
 *   plantillas pendientes (o hay avance parcial, aunque falte más
 *   tiempo — ver nota en evaluar()).
 * - Gris: sin módulo gobernado por ningún corte, sin plantillas
 *   requeridas, o sin ninguna actividad todavía ("sin iniciar").
 *
 * Nota sobre un caso no cubierto literalmente por el encargo (avance
 * parcial, pero el corte todavía está lejos, fuera de la ventana de
 * alerta): entre los 4 colores permitidos, se clasifica como "amarillo"
 * con la etiqueta "En progreso" (distinta de "Próximo a vencer") — es
 * la opción menos equívoca de las 4, documentada aquí explícitamente en
 * vez de inventar un quinto estado o forzarlo a verde/rojo/gris.
 */
final class SemaforoCumplimientoService
{
    public const VERDE = 'verde';
    public const AMARILLO = 'amarillo';
    public const ROJO = 'rojo';
    public const GRIS = 'gris';

    /**
     * Días antes del corte a partir de los cuales se considera "próximo
     * a vencer". Pública: reutilizada por `DashboardController::proximoVencimientoTile()`
     * (sprint correctivo "Ajustes funcionales...") para no duplicar el
     * umbral en dos sitios.
     */
    public const DIAS_ALERTA = 20;

    /**
     * @param array{fecha:\DateTimeImmutable,titulo:string}|null $corte
     * @return array{estado:string,etiqueta:string,corte_titulo:?string,corte_fecha:?string}
     */
    public function evaluar(
        ?array $corte,
        int $totalRequeridas,
        int $completadas,
        int $conErrores,
        \DateTimeImmutable $hoy
    ): array {
        if ($corte === null || $totalRequeridas === 0) {
            return $this->resultado(self::GRIS, 'Sin información', $corte);
        }

        if ($completadas === $totalRequeridas) {
            return $this->resultado(self::VERDE, 'Completado', $corte);
        }

        $hoySinHora = $hoy->setTime(0, 0);

        if ($hoySinHora > $corte['fecha']) {
            return $this->resultado(self::ROJO, 'Plazo interno vencido', $corte);
        }

        $diasRestantes = (int) $hoySinHora->diff($corte['fecha'])->days;

        if ($diasRestantes <= self::DIAS_ALERTA) {
            return $this->resultado(self::AMARILLO, 'Próximo a vencer', $corte);
        }

        if ($completadas === 0 && $conErrores === 0) {
            return $this->resultado(self::GRIS, 'Sin iniciar', $corte);
        }

        return $this->resultado(self::AMARILLO, 'En progreso', $corte);
    }

    /**
     * @param array{fecha:\DateTimeImmutable,titulo:string}|null $corte
     * @return array{estado:string,etiqueta:string,corte_titulo:?string,corte_fecha:?string}
     */
    private function resultado(string $estado, string $etiqueta, ?array $corte): array
    {
        return [
            'estado' => $estado,
            'etiqueta' => $etiqueta,
            'corte_titulo' => $corte['titulo'] ?? null,
            'corte_fecha' => $corte !== null ? $corte['fecha']->format('Y-m-d') : null,
        ];
    }
}
