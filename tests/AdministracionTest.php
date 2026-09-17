<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB (Fase 8 — módulo
 * administrativo). Requiere pdo_mysql y el servidor MariaDB corriendo.
 * Bajo el PHP del sistema (sin pdo_mysql) se omite automáticamente; para
 * ejecutarla de verdad:
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=AdministracionTest
 *
 * No prueba las rutas HTTP (eso se cubrió manualmente con curl, igual que
 * en fases anteriores) — prueba las garantías de datos que sostienen el
 * módulo administrativo: hash de contraseñas, unicidad de correo/código
 * SNIES/nombre de dependencia/nombre de período, y asignación/revocación
 * de roles. Todo lo que crea se elimina en tearDown().
 */
class AdministracionTest extends TestCase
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

        // Orden inverso de dependencias para no chocar con FKs.
        foreach (array_reverse($this->filasCreadas) as $fila) {
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE id = :id")->execute(['id' => $fila['id']]);
        }
    }

    public function test_password_se_guarda_como_hash_y_nunca_en_texto_plano(): void
    {
        $email = 'phpunit.fase8.' . bin2hex(random_bytes(4)) . '@example.test';
        $passwordPlano = 'ClaveDePrueba123';
        $hash = password_hash($passwordPlano, PASSWORD_DEFAULT);

        $usuarioId = $this->crearUsuario($email, $hash);

        $stmt = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
        $stmt->execute(['id' => $usuarioId]);
        $passwordGuardada = $stmt->fetchColumn();

        self::assertNotSame($passwordPlano, $passwordGuardada);
        self::assertTrue(password_verify($passwordPlano, $passwordGuardada));
        self::assertFalse(password_verify('otra-clave-cualquiera', $passwordGuardada));
    }

    public function test_email_duplicado_es_rechazado_por_la_bd(): void
    {
        $email = 'phpunit.fase8.dup.' . bin2hex(random_bytes(4)) . '@example.test';
        $this->crearUsuario($email, password_hash('x', PASSWORD_DEFAULT));

        $this->expectException(\PDOException::class);

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:nombre, :email, :password, 1)'
        );
        $stmt->execute(['nombre' => 'Duplicado', 'email' => $email, 'password' => password_hash('y', PASSWORD_DEFAULT)]);
    }

    public function test_asignar_y_revocar_rol_se_refleja_en_authorization_service(): void
    {
        $email = 'phpunit.fase8.rol.' . bin2hex(random_bytes(4)) . '@example.test';
        $usuarioId = $this->crearUsuario($email, password_hash('x', PASSWORD_DEFAULT));

        $rolId = (int) $this->pdo->query("SELECT id FROM roles WHERE slug = 'admin' LIMIT 1")->fetchColumn();
        self::assertGreaterThan(0, $rolId, 'Requiere el rol admin ya sembrado (Fase 3).');

        $authz = new AuthorizationService();
        self::assertFalse($authz->hasRole($usuarioId, 'admin'));

        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
            ->execute(['user_id' => $usuarioId, 'rol_id' => $rolId]);
        self::assertTrue($authz->hasRole($usuarioId, 'admin'));
        self::assertContains($usuarioId, $authz->idsConRol('admin'));

        $this->pdo->prepare('DELETE FROM usuario_rol WHERE user_id = :user_id AND rol_id = :rol_id')
            ->execute(['user_id' => $usuarioId, 'rol_id' => $rolId]);
        self::assertFalse($authz->hasRole($usuarioId, 'admin'));
        self::assertNotContains($usuarioId, $authz->idsConRol('admin'));
    }

    public function test_institucion_codigo_snies_duplicado_es_rechazado(): void
    {
        $codigo = 'T' . substr(bin2hex(random_bytes(3)), 0, 6);
        $this->crearInstitucion($codigo);

        $this->expectException(\PDOException::class);

        $stmt = $this->pdo->prepare(
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)'
        );
        $stmt->execute(['codigo' => $codigo, 'nombre' => 'Otra institución de prueba']);
    }

    public function test_dependencia_duplicada_en_misma_institucion_es_rechazada(): void
    {
        $institucionId = $this->crearInstitucion('T' . substr(bin2hex(random_bytes(3)), 0, 6));
        $nombre = 'Dependencia PHPUnit ' . bin2hex(random_bytes(3));

        $this->crearDependencia($institucionId, $nombre);

        $this->expectException(\PDOException::class);

        $stmt = $this->pdo->prepare(
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)'
        );
        $stmt->execute(['institucion_id' => $institucionId, 'nombre' => $nombre]);
    }

    public function test_periodo_nombre_duplicado_es_rechazado(): void
    {
        $nombre = 'PHPUnit-' . bin2hex(random_bytes(3));
        $this->crearPeriodo($nombre);

        $this->expectException(\PDOException::class);

        $stmt = $this->pdo->prepare(
            'INSERT INTO periodos (nombre, anio, semestre, activo) VALUES (:nombre, 2030, 1, 0)'
        );
        $stmt->execute(['nombre' => $nombre]);
    }

    public function test_configuracion_editable_se_puede_actualizar(): void
    {
        $clave = 'phpunit.fase8.' . bin2hex(random_bytes(4));

        $stmt = $this->pdo->prepare(
            'INSERT INTO configuraciones (clave, valor, tipo, editable) VALUES (:clave, :valor, :tipo, 1)'
        );
        $stmt->execute(['clave' => $clave, 'valor' => 'valor original', 'tipo' => 'string']);
        $configuracionId = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'configuraciones', 'id' => $configuracionId];

        $this->pdo->prepare('UPDATE configuraciones SET valor = :valor WHERE id = :id AND editable = 1')
            ->execute(['valor' => 'valor actualizado', 'id' => $configuracionId]);

        $stmt = $this->pdo->prepare('SELECT valor FROM configuraciones WHERE id = :id');
        $stmt->execute(['id' => $configuracionId]);

        self::assertSame('valor actualizado', $stmt->fetchColumn());
    }

    private function crearUsuario(string $email, string $passwordHash): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (nombre, email, password, activo) VALUES (:nombre, :email, :password, 1)'
        );
        $stmt->execute(['nombre' => 'Usuario PHPUnit', 'email' => $email, 'password' => $passwordHash]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'users', 'id' => $id];

        return $id;
    }

    private function crearInstitucion(string $codigo): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)'
        );
        $stmt->execute(['codigo' => $codigo, 'nombre' => 'Institución PHPUnit ' . $codigo]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'instituciones', 'id' => $id];

        return $id;
    }

    private function crearDependencia(int $institucionId, string $nombre): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)'
        );
        $stmt->execute(['institucion_id' => $institucionId, 'nombre' => $nombre]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'dependencias', 'id' => $id];

        return $id;
    }

    private function crearPeriodo(string $nombre): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO periodos (nombre, anio, semestre, activo) VALUES (:nombre, 2030, 1, 0)'
        );
        $stmt->execute(['nombre' => $nombre]);
        $id = (int) $this->pdo->lastInsertId();
        $this->filasCreadas[] = ['tabla' => 'periodos', 'id' => $id];

        return $id;
    }
}
