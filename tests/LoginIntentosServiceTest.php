<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\LoginIntentosService;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 2 — y su fase correctiva
 * final (denegación de servicio dirigida por correo): el bloqueo real
 * ahora es EXCLUSIVAMENTE por IP; el correo solo se sigue contando como
 * señal de riesgo, nunca bloquea.
 *
 * Prueba de integración real contra la tabla nueva `intentos_login` (ver
 * su justificación en `database/schema.sql` y en el docblock de
 * `LoginIntentosService`). Cada prueba usa un correo/IP con sufijo
 * aleatorio propio y limpia sus propias filas en tearDown() — nunca dos
 * pruebas comparten identificador, así que el orden de ejecución no
 * importa.
 */
class LoginIntentosServiceTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<string> */
    private array $identificadoresCreados = [];

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql (ejecutar con C:\xampp\php\php.exe).');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        $tabla = $this->pdo->query("SHOW TABLES LIKE 'intentos_login'")->fetchColumn();

        if ($tabla === false) {
            self::markTestSkipped("Requiere la tabla 'intentos_login' ya creada (ver database/schema.sql).");
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach ($this->identificadoresCreados as $identificador) {
            $this->pdo->prepare('DELETE FROM intentos_login WHERE identificador = :i')->execute(['i' => $identificador]);
        }
    }

    private function emailDePrueba(): string
    {
        $email = 'intentos-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->identificadoresCreados[] = 'email:' . mb_strtolower($email);

        return $email;
    }

    private function ipDePrueba(): string
    {
        $ip = '203.0.113.' . random_int(1, 254);
        $this->identificadoresCreados[] = 'ip:' . $ip;

        return $ip;
    }

    // ===================== Contabilización (señal por correo) =====================

    public function test_los_intentos_fallidos_se_contabilizan_como_senial_de_correo(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        self::assertNull($servicio->minutosRestantesDeBloqueo($ip));

        $servicio->registrarFallo($email, $ip);

        $fila = $this->pdo->prepare('SELECT intentos FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($email)]);
        self::assertSame(1, (int) $fila->fetchColumn());

        $servicio->registrarFallo($email, $ip);
        $fila->execute(['i' => 'email:' . mb_strtolower($email)]);
        self::assertSame(2, (int) $fila->fetchColumn());
    }

    /** El identificador de correo se normaliza (minúsculas/espacios) — mayúsculas distintas deben contar como el MISMO intento. */
    public function test_el_correo_se_normaliza_para_contar(): void
    {
        $base = 'intentos-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->identificadoresCreados[] = 'email:' . mb_strtolower($base);
        $ip = $this->ipDePrueba();

        $servicio = new LoginIntentosService();
        $servicio->registrarFallo('  ' . strtoupper($base) . '  ', $ip);
        $servicio->registrarFallo($base, $ip);

        $fila = $this->pdo->prepare('SELECT intentos FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($base)]);
        self::assertSame(2, (int) $fila->fetchColumn(), 'Las variantes de mayúsculas/espacios del mismo correo deben contar juntas.');
    }

    // ===================== El correo NUNCA bloquea (fase correctiva) =====================

    /** Por muchos fallos que se acumulen contra un correo, su fila nunca recibe bloqueado_hasta. */
    public function test_el_correo_nunca_recibe_bloqueado_hasta_sin_importar_cuantos_fallos(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 20; $i++) {
            $servicio->registrarFallo($email, $ip);
        }

        $fila = $this->pdo->prepare('SELECT bloqueado_hasta FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($email)]);
        self::assertNull($fila->fetchColumn(), 'El correo es solo señal de riesgo: jamás debe quedar con un bloqueado_hasta propio, ni con 20 fallos.');
    }

    /**
     * Hallazgo de la auditoría final (denegación de servicio dirigida):
     * un atacante que reparte intentos fallidos contra el correo de la
     * víctima desde MUCHAS IP DISTINTAS (ninguna de ellas la IP real de
     * la víctima) nunca debe lograr bloquear el acceso de la víctima
     * desde su propia IP.
     */
    public function test_intentos_distribuidos_contra_un_correo_desde_varias_ip_no_bloquean_a_la_victima(): void
    {
        $emailVictima = $this->emailDePrueba();
        $ipVictima = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        $ipsAtacante = [];

        for ($i = 0; $i < 10; $i++) {
            $ipAtacante = '198.51.100.' . random_int(1, 254);
            $ipsAtacante[] = $ipAtacante;
            $this->identificadoresCreados[] = 'ip:' . $ipAtacante;
            $servicio->registrarFallo($emailVictima, $ipAtacante);
        }

        self::assertNull(
            $servicio->minutosRestantesDeBloqueo($ipVictima),
            'La IP real de la víctima nunca debe quedar bloqueada por fallos distribuidos contra su correo desde IP ajenas.'
        );

        // Ninguna de las IP individuales del atacante alcanzó por sí sola el umbral (cada una falló solo una vez).
        foreach ($ipsAtacante as $ipAtacante) {
            self::assertNull($servicio->minutosRestantesDeBloqueo($ipAtacante));
        }
    }

    /** El propietario legítimo puede iniciar sesión con éxito desde otra IP mientras su correo acumula señal de riesgo. */
    public function test_el_propietario_puede_iniciar_sesion_desde_otra_ip_pese_a_la_senial_de_riesgo(): void
    {
        $emailVictima = $this->emailDePrueba();
        $ipPropietario = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 8; $i++) {
            $ipAtacante = '198.51.100.' . random_int(1, 254);
            $this->identificadoresCreados[] = 'ip:' . $ipAtacante;
            $servicio->registrarFallo($emailVictima, $ipAtacante);
        }

        self::assertNull(
            $servicio->minutosRestantesDeBloqueo($ipPropietario),
            'El propietario debe poder intentar iniciar sesión desde su propia IP: nunca estuvo bloqueada.'
        );

        // Un login exitoso real desde esa IP sigue funcionando (reinicia solo la señal de correo).
        $servicio->registrarExito($emailVictima);
        $fila = $this->pdo->prepare('SELECT COUNT(*) FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($emailVictima)]);
        self::assertSame(0, (int) $fila->fetchColumn());
    }

    // ===================== Umbral y bloqueo real (por IP) =====================

    public function test_al_superar_el_umbral_la_ip_se_bloquea(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 5; $i++) {
            $servicio->registrarFallo($email, $ip);
            self::assertNull($servicio->minutosRestantesDeBloqueo($ip), "No debe bloquear antes de superar el umbral (intento " . ($i + 1) . ').');
        }

        // Sexto intento: supera el umbral de 5.
        $servicio->registrarFallo($email, $ip);
        self::assertNotNull($servicio->minutosRestantesDeBloqueo($ip), 'Debe bloquear al superar el umbral.');
    }

    public function test_el_bloqueo_por_ip_bloquea_aunque_el_correo_sea_otro(): void
    {
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 6; $i++) {
            $correo = 'correo-distinto-' . $i . '-' . bin2hex(random_bytes(2)) . '@example.test';
            // Se registra cada correo para limpieza, aunque un solo
            // intento nunca deja un bloqueo propio: dejar residuos en
            // intentos_login (aunque "inofensivos") es exactamente el
            // tipo de fuga de fixtures que este mismo sprint de
            // seguridad identificó como un problema de proceso real en
            // una verificación anterior — nunca se repite aquí.
            $this->identificadoresCreados[] = 'email:' . mb_strtolower($correo);
            $servicio->registrarFallo($correo, $ip);
        }

        self::assertNotNull(
            $servicio->minutosRestantesDeBloqueo($ip),
            'La IP debe quedar bloqueada aunque cada intento haya usado un correo distinto (reparto de intentos entre cuentas).'
        );
    }

    /** Nunca un bloqueo permanente: el retraso está acotado a un máximo fijo, siempre expira. */
    public function test_el_bloqueo_nunca_es_permanente_tiene_un_tope(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 30; $i++) {
            $servicio->registrarFallo($email, $ip);
        }

        $fila = $this->pdo->prepare('SELECT TIMESTAMPDIFF(MINUTE, NOW(), bloqueado_hasta) AS minutos FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'ip:' . $ip]);
        $minutos = (int) $fila->fetchColumn();

        self::assertLessThanOrEqual(30, $minutos, 'El bloqueo nunca debe superar el tope máximo configurado (30 minutos), sin importar cuántos intentos adicionales se registren.');
    }

    /** El retraso aumenta (backoff) a medida que se repiten los excesos sobre el umbral. */
    public function test_el_retraso_aumenta_de_forma_progresiva(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 6; $i++) {
            $servicio->registrarFallo($email, $ip);
        }
        $minutosPrimerExceso = $this->minutosDeBloqueoEnBd($ip);

        for ($i = 0; $i < 2; $i++) {
            $servicio->registrarFallo($email, $ip);
        }
        $minutosSegundoExceso = $this->minutosDeBloqueoEnBd($ip);

        self::assertGreaterThan($minutosPrimerExceso, $minutosSegundoExceso, 'Más intentos por encima del umbral deben alargar el bloqueo (backoff progresivo).');
    }

    private function minutosDeBloqueoEnBd(string $ip): int
    {
        $fila = $this->pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), bloqueado_hasta) AS s FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'ip:' . $ip]);

        return (int) $fila->fetchColumn();
    }

    /** El periodo de espera termina correctamente: una vez vencido bloqueado_hasta, ya no se reporta como bloqueado. */
    public function test_el_periodo_de_espera_termina_correctamente(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 6; $i++) {
            $servicio->registrarFallo($email, $ip);
        }
        self::assertNotNull($servicio->minutosRestantesDeBloqueo($ip));

        $this->pdo->prepare('UPDATE intentos_login SET bloqueado_hasta = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE identificador = :i')
            ->execute(['i' => 'ip:' . $ip]);

        self::assertNull($servicio->minutosRestantesDeBloqueo($ip), 'Una vez vencido el bloqueo, debe recuperarse el acceso automáticamente.');
    }

    // ===================== Concurrencia (fase correctiva) =====================

    /**
     * Fase correctiva — Fase C: el incremento y el cálculo de
     * `bloqueado_hasta` ahora son UNA sola sentencia atómica. Simula
     * varias "peticiones concurrentes" ejecutando el mismo registro de
     * fallo repetidamente en sucesión rápida (PHPUnit es de un solo
     * proceso; la atomicidad real la garantiza MySQL a nivel de fila,
     * ver `tests/LoginIntentosConcurrenciaTest.php` para la prueba con
     * procesos de verdad en paralelo) y confirma que el conteo final es
     * EXACTO (ningún incremento se pierde) y que el bloqueo quedó
     * calculado en la MISMA operación que lo superó.
     */
    public function test_el_incremento_y_el_bloqueo_se_calculan_en_una_sola_operacion_atomica(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        for ($i = 0; $i < 6; $i++) {
            $servicio->registrarFallo($email, $ip);
        }

        $fila = $this->pdo->prepare('SELECT intentos, bloqueado_hasta FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'ip:' . $ip]);
        $f = $fila->fetch(PDO::FETCH_ASSOC);

        self::assertSame(6, (int) $f['intentos'], 'Ningún incremento debe perderse.');
        self::assertNotNull($f['bloqueado_hasta'], 'El bloqueo debe quedar calculado en la misma fila/operación que alcanzó el umbral.');
    }

    // ===================== Éxito reinicia el contador =====================

    public function test_un_exito_reinicia_la_senial_por_correo(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();
        $servicio = new LoginIntentosService();

        $servicio->registrarFallo($email, $ip);
        $servicio->registrarFallo($email, $ip);

        $servicio->registrarExito($email);

        $fila = $this->pdo->prepare('SELECT COUNT(*) FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($email)]);
        self::assertSame(0, (int) $fila->fetchColumn(), 'Un login exitoso debe reiniciar por completo la señal de riesgo de ese correo.');
    }

    /** El contador de IP NO se reinicia con un éxito en una cuenta distinta — ver docblock de la clase. */
    public function test_el_exito_no_reinicia_el_contador_de_ip(): void
    {
        $ip = $this->ipDePrueba();
        $emailAtacado = $this->emailDePrueba();
        $emailLegitimo = $this->emailDePrueba();
        $servicio = new LoginIntentosService();

        $servicio->registrarFallo($emailAtacado, $ip);
        $servicio->registrarFallo($emailAtacado, $ip);

        $servicio->registrarExito($emailLegitimo); // éxito en OTRA cuenta, misma IP

        $fila = $this->pdo->prepare('SELECT intentos FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'ip:' . $ip]);
        self::assertSame(2, (int) $fila->fetchColumn(), 'El contador de IP debe conservarse aunque la IP haya tenido un login exitoso en otra cuenta.');
    }

    // ===================== Nunca persiste contraseñas ni datos sensibles =====================

    public function test_la_tabla_nunca_almacena_la_contrasena(): void
    {
        $email = $this->emailDePrueba();
        $ip = $this->ipDePrueba();

        (new LoginIntentosService())->registrarFallo($email, $ip);

        $fila = $this->pdo->prepare('SELECT * FROM intentos_login WHERE identificador = :i');
        $fila->execute(['i' => 'email:' . mb_strtolower($email)]);
        $columnas = array_keys($fila->fetch(PDO::FETCH_ASSOC));

        self::assertSame(['id', 'identificador', 'intentos', 'primer_intento_at', 'ultimo_intento_at', 'bloqueado_hasta'], $columnas);
    }
}
