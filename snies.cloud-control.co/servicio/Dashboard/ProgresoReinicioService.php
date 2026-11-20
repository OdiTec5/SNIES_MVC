<?php

declare(strict_types=1);

namespace Servicio\Dashboard;

use Nucleo\Database;
use Servicio\ActivityLogger;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fase 5: punto de corte PERSISTENTE para las
 * métricas de progreso del dashboard, reutilizando la tabla genérica
 * `configuraciones` ya existente — mismo patrón exacto que
 * `Servicio\HorarioService` (que ya guarda el horario de ingreso en esa
 * misma tabla). No se crea ninguna tabla nueva ni se modifica el esquema.
 *
 * El "reinicio" NUNCA borra ni modifica cargas, prevalidaciones, archivos
 * ni participantes: solo mueve este punto de corte hacia "ahora".
 *
 * Sprint corrector "Revisión final...", auditoría del punto de corte:
 * el mecanismo original usaba ÚNICAMENTE una fecha/hora (`DATETIME`,
 * precisión de segundo) comparada con `cargas.created_at` (también
 * `DATETIME`, mismo esquema — ver `database/schema.sql`). Esto tiene dos
 * fragilidades reales, ninguna hipotética:
 *
 * 1. Zona horaria: `public/index.php` fija la zona horaria de PHP
 *    (`date_default_timezone_set()`) en cada petición real, pero
 *    `Nucleo\Database::getConnection()` NUNCA fija la zona horaria de la
 *    SESIÓN de MySQL (`SET time_zone`) — `NOW()`/`CURRENT_TIMESTAMP` de
 *    MySQL usan la zona horaria que tenga configurado el SERVIDOR de
 *    MySQL, no una que la aplicación garantice. Hoy coinciden porque el
 *    servidor de este entorno está configurado así, pero es una
 *    coincidencia de configuración, no algo que el código asegure.
 * 2. Carrera en el mismo segundo: con precisión de segundo en ambos
 *    lados, una carga creada en el MISMO segundo que el reinicio no se
 *    puede ordenar de forma confiable contra ese instante — con `>` se
 *    excluye una carga que en realidad fue posterior (defecto real,
 *    encontrado en esta auditoría); con `>=` se incluiría una carga que
 *    en realidad fue anterior. Ninguna de las dos es correcta siempre.
 *
 * Por eso el mecanismo real de corte pasa a ser el ID máximo de `cargas`
 * en el momento del reinicio (`cargaIdCorte`), no la fecha: los IDs
 * `AUTO_INCREMENT` de InnoDB son estrictamente crecientes y nunca se
 * reutilizan, así que "después del reinicio" se vuelve una comparación
 * entera exacta (`c.id > cargaIdCorte`), inmune a zona horaria y a
 * colisiones de segundo. La fecha/hora (`obtenerPuntoCorte()`) se
 * conserva SOLO para mostrarle al administrador "cuándo se reinició" —
 * ya no participa en ningún cálculo de progreso.
 *
 * `editable = 0` en ambas claves: igual que el horario, estos valores
 * solo se editan desde su propia acción administrativa dedicada
 * ("Reiniciar progreso de plantillas"), nunca desde el formulario
 * genérico de Configuración. Las dos claves se escriben dentro de una
 * misma transacción (ver `reiniciar()`): o quedan ambas correctamente
 * persistidas, o ninguna — nunca una fecha de corte sin su
 * `cargaIdCorte` correspondiente (que dejaría el filtro de progreso sin
 * aplicar pese a que el administrador ya vería "reiniciado" en pantalla).
 */
class ProgresoReinicioService
{
    private const CLAVE_PUNTO_CORTE_FECHA = 'dashboard.progreso.punto_corte';

    private const CLAVE_PUNTO_CORTE_CARGA_ID = 'dashboard.progreso.punto_corte_carga_id';

    /** Solo informativo ("Último reinicio: ...") — ya no se usa para filtrar el progreso. */
    public function obtenerPuntoCorte(): ?\DateTimeImmutable
    {
        $valor = $this->leer(self::CLAVE_PUNTO_CORTE_FECHA);

        if ($valor === null) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valor);
        } catch (\Exception) {
            // Un valor corrupto/no interpretable se trata igual que "sin
            // punto de corte" (nunca bloquea el dashboard por esto): no
            // se inventa una fecha ni se lanza un error al usuario.
            return null;
        }
    }

    /**
     * El ID máximo de `cargas` que existía en el momento del último
     * reinicio — mecanismo REAL que usa `DashboardMetricsService` para
     * filtrar. `null` = nunca se ha reiniciado (comportamiento histórico
     * completo, sin excluir nada).
     */
    public function obtenerCargaIdCorte(): ?int
    {
        $valor = $this->leer(self::CLAVE_PUNTO_CORTE_CARGA_ID);

        if ($valor === null || !ctype_digit($valor)) {
            return null;
        }

        return (int) $valor;
    }

    /**
     * Mueve el punto de corte a este instante: calcula el ID máximo
     * actual de `cargas` (0 si todavía no existe ninguna) y lo persiste
     * junto con la fecha/hora informativa, en una sola transacción.
     * Registra quién lo ejecutó vía `ActivityLogger`.
     */
    public function reiniciar(?int $userId): void
    {
        $pdo = Database::getConnection();
        $ahora = new \DateTimeImmutable('now');

        $pdo->beginTransaction();

        try {
            // MAX(id) se lee DENTRO de la misma transacción que las
            // escrituras siguientes: ninguna carga nueva puede colarse
            // entre leer el máximo y persistirlo como corte.
            $cargaIdCorte = (int) ($pdo->query('SELECT COALESCE(MAX(id), 0) FROM cargas')->fetchColumn());

            $this->upsert($pdo, self::CLAVE_PUNTO_CORTE_FECHA, $ahora->format('Y-m-d H:i:s'),
                'Fecha/hora informativa del último reinicio del progreso de plantillas (ver '
                . 'dashboard.progreso.punto_corte_carga_id para el mecanismo real de corte).');

            $this->upsert($pdo, self::CLAVE_PUNTO_CORTE_CARGA_ID, (string) $cargaIdCorte,
                'ID máximo de cargas en el momento del reinicio: las cargas con id <= este valor no cuentan '
                . 'para el progreso visual de plantillas (se conservan intactas en el histórico).');

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        ActivityLogger::log(
            $userId,
            'dashboard_progreso_reiniciado',
            'configuraciones',
            null,
            'Punto de corte del progreso de plantillas movido a ' . $ahora->format('Y-m-d H:i:s')
                . " (cargaIdCorte={$cargaIdCorte})."
        );
    }

    private function leer(string $clave): ?string
    {
        $stmt = Database::getConnection()->prepare('SELECT valor FROM configuraciones WHERE clave = :clave');
        $stmt->execute(['clave' => $clave]);
        $valor = $stmt->fetchColumn();

        return ($valor === false || $valor === null || $valor === '') ? null : (string) $valor;
    }

    private function upsert(\PDO $pdo, string $clave, string $valor, string $descripcion): void
    {
        $stmt = $pdo->prepare('SELECT id FROM configuraciones WHERE clave = :clave');
        $stmt->execute(['clave' => $clave]);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            $pdo->prepare(
                'INSERT INTO configuraciones (clave, valor, tipo, descripcion, editable)
                 VALUES (:clave, :valor, \'string\', :descripcion, 0)'
            )->execute(['clave' => $clave, 'valor' => $valor, 'descripcion' => $descripcion]);

            return;
        }

        $pdo->prepare('UPDATE configuraciones SET valor = :valor WHERE id = :id')
            ->execute(['valor' => $valor, 'id' => $id]);
    }
}
