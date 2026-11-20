<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\MensajeService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (mensajería interna).
 * Requiere pdo_mysql y el servidor MariaDB corriendo; bajo el PHP del
 * sistema se omite automáticamente. Para ejecutarla de verdad:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=MensajeriaTest
 *
 * Todo lo que crea se elimina en tearDown().
 */
class MensajeriaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int}> */
    private array $filasCreadas = [];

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
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->filasCreadas) as $fila) {
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE id = :id")->execute(['id' => $fila['id']]);
        }
    }

    public function test_enviar_mensaje_entre_usuarios_aparece_en_recibidos_y_enviados(): void
    {
        $remitenteId = $this->crearUsuario('remitente');
        $destinatarioId = $this->crearUsuario('destinatario');

        $mensajeService = new MensajeService();
        $mensajeId = $mensajeService->enviar($remitenteId, $destinatarioId, 'Asunto de prueba', 'Cuerpo de prueba');
        $this->filasCreadas[] = ['tabla' => 'mensajes', 'id' => $mensajeId];

        $recibidos = $mensajeService->recibidos($destinatarioId);
        $enviados = $mensajeService->enviados($remitenteId);

        self::assertCount(1, $recibidos);
        self::assertSame('Asunto de prueba', $recibidos[0]['asunto']);
        self::assertSame(0, (int) $recibidos[0]['leido']);

        self::assertCount(1, $enviados);
        self::assertSame('Asunto de prueba', $enviados[0]['asunto']);

        // No debe filtrarse a la bandeja de otro usuario.
        self::assertSame([], $mensajeService->recibidos($remitenteId));
        self::assertSame([], $mensajeService->enviados($destinatarioId));
    }

    public function test_marcar_leido_actualiza_el_contador_de_no_leidos(): void
    {
        $destinatarioId = $this->crearUsuario('destinatario_leido');

        $mensajeService = new MensajeService();
        $mensajeId = $mensajeService->enviar(null, $destinatarioId, 'Aviso', 'Cuerpo');
        $this->filasCreadas[] = ['tabla' => 'mensajes', 'id' => $mensajeId];

        self::assertSame(1, $mensajeService->contarNoLeidos($destinatarioId));

        $mensajeService->marcarLeido($mensajeId);

        self::assertSame(0, $mensajeService->contarNoLeidos($destinatarioId));
    }

    public function test_enviar_del_sistema_no_tiene_remitente_y_se_muestra_como_sistema(): void
    {
        $destinatarioId = $this->crearUsuario('destinatario_sistema');

        $mensajeService = new MensajeService();
        $mensajeId = $mensajeService->enviarDelSistema(
            $destinatarioId,
            'Errores encontrados en la prevalidación',
            'La prevalidación encontró 3 error(es).'
        );
        $this->filasCreadas[] = ['tabla' => 'mensajes', 'id' => $mensajeId];

        $mensaje = $mensajeService->encontrar($mensajeId);

        self::assertNotNull($mensaje);
        self::assertNull($mensaje['remitente_id']);
        self::assertNull($mensaje['remitente_nombre']);
        self::assertSame($destinatarioId, (int) $mensaje['destinatario_id']);
    }

    private function crearUsuario(string $etiqueta): int
    {
        $email = 'phpunit.mensajeria.' . $etiqueta . '.' . bin2hex(random_bytes(4)) . '@example.test';
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:nombre, :email, :password, 1)'
        );
        $stmt->execute([
            'nombre' => 'Usuario PHPUnit ' . $etiqueta,
            'email' => $email,
            'password' => password_hash('x', PASSWORD_DEFAULT),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'users', 'id' => $id];

        return $id;
    }
}
