<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 2 — y su fase correctiva
 * final (Hallazgo "denegación de servicio dirigida por correo"):
 * limitación de intentos de login.
 *
 * Única tabla nueva de este sprint (`intentos_login`, ver
 * `database/schema.sql` para la justificación completa de por qué no se
 * reutilizó `actividad_log` ni un contador en sesión). Esta clase es la
 * ÚNICA que toca esa tabla.
 *
 * Diseño (revisado en la fase correctiva):
 * - El ÚNICO identificador que puede BLOQUEAR el inicio de sesión es la
 *   IP (`ip:<dirección>`). El correo (`email:<correo normalizado>`)
 *   SIGUE registrándose en cada intento fallido — como señal de riesgo /
 *   registro estadístico (p. ej. para una futura alerta o auditoría) —
 *   pero NUNCA recibe un `bloqueado_hasta`: la auditoría del sprint
 *   encontró que bloquear por correo, sin exigir que los intentos
 *   procedan de la misma IP, permitía que cualquier persona bloqueara
 *   deliberadamente el acceso de otra enviando 5-6 intentos fallidos
 *   contra su correo desde IPs distintas (una denegación de servicio
 *   dirigida, barata y repetible indefinidamente). Limitar solo por IP
 *   es la mitigación estándar (OWASP) para evitar que el propio
 *   mecanismo de defensa se convierta en un arma: la cuenta real nunca
 *   queda inalcanzable, porque el ataque nunca controla la IP real de su
 *   víctima.
 * - Ventana temporal (`VENTANA_MINUTOS`): si el primer intento registrado
 *   quedó fuera de la ventana, el contador se reinicia como si fuera un
 *   intento nuevo — nunca acumula para siempre.
 * - Al superar `UMBRAL_INTENTOS` dentro de la ventana, la IP recibe un
 *   retraso progresivo (`bloqueado_hasta`), con backoff exponencial
 *   acotado por `BLOQUEO_MAXIMO_MINUTOS` — nunca un bloqueo permanente:
 *   siempre expira solo, sin intervención de un administrador.
 * - Un login EXITOSO reinicia (borra) únicamente la fila por correo (la
 *   señal de riesgo de ESE correo ya no aplica) — la fila por IP se
 *   conserva intacta a propósito, sin cambios respecto al diseño
 *   original: si se reiniciara también, un atacante que reparte
 *   intentos entre varias cuentas desde una IP podría "limpiar" su
 *   propio límite de IP con solo acertar una vez en cualquier cuenta
 *   ajena.
 * - IP: siempre `$_SERVER['REMOTE_ADDR']` (la IP real que ve Apache/PHP).
 *   Nunca se lee `X-Forwarded-For` ni cabeceras equivalentes: este
 *   proyecto no tiene ningún proxy inverso configurado como confiable
 *   (mismo criterio que ya usa `AuthService::logActivity()` para el
 *   registro de actividad) — aceptar esa cabecera sin un proxy confiable
 *   permitiría a cualquier atacante falsificar su propia IP y evadir el
 *   límite por completo.
 * - Concurrencia (revisado en la fase correctiva — ver auditoría): el
 *   incremento del contador Y el cálculo de `bloqueado_hasta` se hacen
 *   en una ÚNICA sentencia `INSERT ... ON DUPLICATE KEY UPDATE`
 *   (`registrarFalloBloqueante()`), nunca en un SELECT separado seguido
 *   de un UPDATE — así ninguna petición concurrente puede leer un
 *   `intentos` ya incrementado por otra sin que el `bloqueado_hasta`
 *   correspondiente se haya calculado todavía en esa misma operación
 *   atómica. La comprobación "¿está bloqueada esta IP?" sigue siendo un
 *   paso previo y separado (antes de `password_verify()`, para no
 *   gastarlo en una petición ya bloqueada) — una ráfaga de solicitudes
 *   verdaderamente simultáneas que llegan ANTES de que la que cruza el
 *   umbral termine de escribir `bloqueado_hasta` puede, en el peor caso,
 *   alcanzar a ejecutar su propio `password_verify()`; esa ventana está
 *   acotada por cuántas peticiones concurrentes reales permite el propio
 *   servidor y nunca permite evadir el bloqueo de forma sostenida (en
 *   cuanto la escritura atómica se completa, toda petición posterior
 *   queda bloqueada de inmediato) — ver auditoría para la decisión
 *   explícita de no añadir un mecanismo adicional (p. ej. un candado
 *   previo a `password_verify()`) para cerrar esa ventana residual.
 * - Nunca se registra la contraseña ni ningún dato sensible: solo el
 *   identificador (correo normalizado o IP) y contadores/fechas.
 */
class LoginIntentosService
{
    private const UMBRAL_INTENTOS = 5;

    private const VENTANA_MINUTOS = 15;

    private const BLOQUEO_MAXIMO_MINUTOS = 30;

    /**
     * ¿Está bloqueada esta IP ahora mismo? `null` = no bloqueada.
     *
     * Deliberadamente solo recibe la IP (ver docblock de la clase): el
     * correo ya nunca puede bloquear, así que comprobarlo aquí no
     * cambiaría el resultado — y mantenerlo en la firma solo invitaría a
     * reintroducir por accidente el bloqueo global que este método
     * corrigió.
     */
    public function minutosRestantesDeBloqueo(string $ip): ?int
    {
        return $this->minutosRestantesPara($this->identificadorIp($ip));
    }

    /**
     * Registra un intento fallido (correo inexistente, contraseña
     * incorrecta o cuenta inactiva — deliberadamente el MISMO tratamiento
     * para los tres casos, para no revelar si la cuenta existe). El
     * correo solo se cuenta como señal (nunca bloquea); la IP es la única
     * dimensión que puede bloquear.
     */
    public function registrarFallo(string $email, string $ip): void
    {
        $this->registrarFalloSenial($this->identificadorEmail($email));
        $this->registrarFalloBloqueante($this->identificadorIp($ip));
    }

    /** Login exitoso: reinicia únicamente la señal de riesgo por correo (ver docblock de la clase). */
    public function registrarExito(string $email): void
    {
        Database::getConnection()
            ->prepare('DELETE FROM intentos_login WHERE identificador = :identificador')
            ->execute(['identificador' => $this->identificadorEmail($email)]);
    }

    private function identificadorEmail(string $email): string
    {
        return 'email:' . mb_strtolower(trim($email));
    }

    private function identificadorIp(string $ip): string
    {
        return 'ip:' . $ip;
    }

    private function minutosRestantesPara(string $identificador): ?int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(), bloqueado_hasta) AS segundos_restantes
             FROM intentos_login
             WHERE identificador = :identificador AND bloqueado_hasta IS NOT NULL AND bloqueado_hasta > NOW()'
        );
        $stmt->execute(['identificador' => $identificador]);
        $segundos = $stmt->fetchColumn();

        if ($segundos === false) {
            return null;
        }

        // Redondea hacia arriba: a quien le queden 61s no se le debe decir "0 minutos".
        return (int) ceil(((int) $segundos) / 60);
    }

    /**
     * Correo: solo cuenta (señal de riesgo / registro estadístico).
     * Mismo upsert atómico que la variante bloqueante, pero sin calcular
     * ni escribir nunca `bloqueado_hasta` — ver docblock de la clase.
     */
    private function registrarFalloSenial(string $identificador): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO intentos_login (identificador, intentos, primer_intento_at, ultimo_intento_at)
             VALUES (:identificador, 1, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                intentos = IF(primer_intento_at < DATE_SUB(NOW(), INTERVAL :ventana1 MINUTE), 1, intentos + 1),
                primer_intento_at = IF(primer_intento_at < DATE_SUB(NOW(), INTERVAL :ventana2 MINUTE), NOW(), primer_intento_at),
                ultimo_intento_at = NOW()'
        )->execute([
            'identificador' => $identificador,
            'ventana1' => self::VENTANA_MINUTOS,
            'ventana2' => self::VENTANA_MINUTOS,
        ]);
    }

    /**
     * IP: cuenta Y, en la MISMA sentencia atómica, calcula y escribe
     * `bloqueado_hasta` si el nuevo conteo supera el umbral — ver el
     * párrafo "Concurrencia" del docblock de la clase para por qué esto
     * ya no se hace con un SELECT posterior más un UPDATE separado.
     *
     * IMPORTANTE (encontrado y reproducido durante esta misma
     * implementación): en una sentencia `UPDATE`/`... ON DUPLICATE KEY
     * UPDATE` con varias columnas, MySQL evalúa las asignaciones del
     * `SET` de IZQUIERDA A DERECHA, y una asignación posterior que lea el
     * nombre de una columna YA asignada antes en la misma sentencia ve su
     * valor NUEVO, no el de la fila antes de la sentencia (a diferencia
     * de un UPDATE de una sola columna, donde `col = expr(col)` siempre
     * lee el valor viejo). Repetir la expresión "nuevo número de
     * intentos" tal cual en la cláusula de `bloqueado_hasta` (como se
     * intentó primero) hacía que, para cuando se evaluaba, `intentos` ya
     * fuera el valor RECIÉN incrementado por la cláusula anterior —
     * bloqueando un intento antes de tiempo (confirmado con una prueba:
     * bloqueaba en el 5º intento, no en el 6º). Por eso el valor nuevo se
     * calcula UNA sola vez, en la PRIMERA cláusula del SET (antes de que
     * cualquier columna de la fila cambie), y se guarda en la variable de
     * sesión `@nuevo_intentos` — las cláusulas siguientes la leen a ella,
     * nunca recalculan a partir de columnas que otra cláusula ya pudo
     * haber modificado. La variable siempre se asigna de nuevo al
     * principio de esta misma sentencia antes de leerse, así que un valor
     * de una ejecución anterior en la misma conexión nunca se filtra.
     */
    private function registrarFalloBloqueante(string $identificador): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO intentos_login (identificador, intentos, primer_intento_at, ultimo_intento_at)
             VALUES (:identificador, 1, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                intentos = @nuevo_intentos := IF(primer_intento_at < DATE_SUB(NOW(), INTERVAL :ventana1 MINUTE), 1, intentos + 1),
                primer_intento_at = IF(primer_intento_at < DATE_SUB(NOW(), INTERVAL :ventana2 MINUTE), NOW(), primer_intento_at),
                ultimo_intento_at = NOW(),
                bloqueado_hasta = IF(
                    @nuevo_intentos > :umbral1,
                    DATE_ADD(NOW(), INTERVAL LEAST(POWER(2, @nuevo_intentos - :umbral2), :tope) MINUTE),
                    bloqueado_hasta
                )'
        )->execute([
            'identificador' => $identificador,
            'ventana1' => self::VENTANA_MINUTOS,
            'ventana2' => self::VENTANA_MINUTOS,
            'umbral1' => self::UMBRAL_INTENTOS,
            'umbral2' => self::UMBRAL_INTENTOS,
            'tope' => self::BLOQUEO_MAXIMO_MINUTOS,
        ]);
    }
}
