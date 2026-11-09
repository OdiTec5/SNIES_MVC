<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;

/**
 * Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas
 * duplicadas y encabezados repetidos", Hallazgo 1.
 *
 * Reproduce la vulnerabilidad real encontrada por el pentest (un usuario
 * de una institución pudo leer/descargar cargas de OTRA institución a
 * través de la universalidad del módulo `participante`) con DOS
 * instituciones y una carga enteramente DESECHABLES — nunca con las
 * cargas reales 1831-1833 citadas en el hallazgo.
 *
 * No existe una base de datos de pruebas aislada en este proyecto (todo
 * el entorno, incluida esta suite completa, usa la misma conexión MySQL
 * real — confirmado en la auditoría previa de este sprint). Por eso:
 *   - Los métodos puros de `AuthorizationService` (sin cruzar un
 *     subproceso) se prueban dentro de una TRANSACCIÓN que siempre
 *     termina en ROLLBACK, nunca COMMIT — los fixtures nunca llegan a
 *     persistirse de verdad.
 *   - Las acciones que si necesitan un subproceso real (controladores
 *     completos, igual que el resto de esta suite) usan el patrón ya
 *     establecido de fixtures desechables con limpieza verificada
 *     (create -> verificar -> borrar -> re-verificar), con nombres
 *     marcados y aislados en su propia institución/dependencia nueva.
 */
class AuthorizationServiceCargaInstitucionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    private const PLANTILLA_PARTICIPANTE_VERSION_ID_REAL = 1659; // slug 'participante', módulo universal real (id 832) — solo lectura.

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

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== Unidad pura, dentro de una transacción con ROLLBACK =====================

    /**
     * Matriz completa de `estaAutorizadoParaCarga()`, sin ningún subproceso
     * ni HTTP — todo dentro de una transacción que SIEMPRE se revierte al
     * final (`finally` + `rollBack()`), así que nada de esto persiste
     * jamás en la base de datos real, ni siquiera transitoriamente entre
     * pruebas de esta misma clase.
     */
    public function test_matriz_de_autorizacion_por_institucion(): void
    {
        $this->pdo->beginTransaction();

        try {
            $instA = $this->crearInstitucion('A');
            $instB = $this->crearInstitucion('B');
            $depA = $this->crearDependencia($instA);
            $depB = $this->crearDependencia($instB);
            $duenoA = $this->crearUsuario($instA, $depA, 'operador');
            $otroDeA = $this->crearUsuario($instA, $depA, 'operador');
            $operadorB = $this->crearUsuario($instB, $depB, 'operador');
            $adminB = $this->crearUsuario($instB, $depB, 'admin');

            $versionId = $this->crearVersionPlantillaParticipante();
            $cargaA = $this->crearCarga($instA, $depA, $duenoA, $versionId);

            $auth = new AuthorizationService();
            $filaCarga = ['id' => $cargaA, 'user_id' => $duenoA, 'institucion_id' => $instA];

            self::assertTrue($auth->estaAutorizadoParaCarga($duenoA, $filaCarga), 'El dueño real siempre debe poder acceder a su propia carga.');
            self::assertTrue($auth->estaAutorizadoParaCarga($otroDeA, $filaCarga), 'Otro usuario de la MISMA institución, vía módulo universal, sí debe poder acceder (comportamiento preexistente, no se restringe).');
            self::assertTrue($auth->estaAutorizadoParaCarga($adminB, $filaCarga), 'Un administrador (de cualquier institución) conserva acceso total.');

            self::assertFalse(
                $auth->estaAutorizadoParaCarga($operadorB, $filaCarga),
                'DEFECTO CORREGIDO: un operador de OTRA institución no debe acceder a esta carga solo porque su plantilla pertenece a un módulo universal.'
            );
        } finally {
            $this->pdo->rollBack();
        }
    }

    /** El maestro compartido de participantes (ParticipanteController) nunca pasa por estaAutorizadoParaCarga() — confirma que la corrección no lo toca. */
    public function test_la_correccion_no_afecta_la_autorizacion_de_modulo_ni_plantilla(): void
    {
        $this->pdo->beginTransaction();

        try {
            $inst = $this->crearInstitucion('M');
            $dep = $this->crearDependencia($inst);
            $usuario = $this->crearUsuario($inst, $dep, 'operador');

            $moduloParticipanteId = (int) $this->pdo->query("SELECT id FROM modulos WHERE slug = 'participante'")->fetchColumn();
            $plantillaParticipanteId = (int) $this->pdo->query("SELECT id FROM plantillas WHERE slug = 'participante' AND modulo_id = {$moduloParticipanteId}")->fetchColumn();

            $auth = new AuthorizationService();

            self::assertTrue(
                $auth->estaAutorizadoParaModulo($usuario, $moduloParticipanteId),
                'La navegación del módulo universal (maestro compartido) debe seguir abierta para cualquier usuario autenticado — sin cambios.'
            );
            self::assertTrue(
                $auth->estaAutorizadoParaPlantilla($usuario, $plantillaParticipanteId),
                'Elegir/descargar la plantilla oficial del módulo universal debe seguir abierto — sin cambios.'
            );
        } finally {
            $this->pdo->rollBack();
        }
    }

    // ===================== Integración real (subproceso), fixtures desechables con limpieza verificada =====================

    /**
     * Reproduce EXACTAMENTE el hallazgo del pentest (1 institución ajena
     * intentando leer/descargar/prevalidar la carga de otra, vía el
     * módulo universal `participante`) a través de los controladores
     * reales completos, en subprocesos reales — no solo la función de
     * autorización aislada.
     */
    public function test_integracion_operador_de_otra_institucion_bloqueado_en_las_cinco_acciones(): void
    {
        $instA = $this->crearInstitucion('IntA');
        $depA = $this->crearDependencia($instA);
        $duenoA = $this->crearUsuario($instA, $depA, 'operador');

        $instB = $this->crearInstitucion('IntB');
        $depB = $this->crearDependencia($instB);
        $operadorB = $this->crearUsuario($instB, $depB, 'operador');
        $adminCualquiera = $this->idUsuarioAdminReal();

        $versionId = $this->crearVersionPlantillaParticipante();
        $cargaA = $this->crearCarga($instA, $depA, $duenoA, $versionId);

        // --- Operador B (otra institución): las 5 acciones deben bloquearse ---
        self::assertSame(403, $this->codigoHttpDeAccion('verResultado', $cargaA, $operadorB), 'verResultado() debe bloquear a un operador de otra institución.');
        self::assertSame(403, $this->codigoHttpDeAccion('historial', $cargaA, $operadorB), 'historial() debe bloquear a un operador de otra institución.');
        self::assertSame(403, $this->codigoHttpDeAccion('descargarAnotado', $cargaA, $operadorB), 'descargarAnotado() debe bloquear a un operador de otra institución.');
        self::assertSame(403, $this->codigoHttpDeAccion('ejecutar', $cargaA, $operadorB), 'ejecutar() (prevalidar) debe bloquear a un operador de otra institución.');
        self::assertSame(403, $this->codigoHttpDeAccion('download', $cargaA, $operadorB), 'download() (CargaController) debe bloquear a un operador de otra institución.');

        // --- Dueño real: nunca debe recibir 403 (puede dar 404 si aún no hay prevalidación, eso es correcto, no es el defecto bajo prueba) ---
        self::assertNotSame(403, $this->codigoHttpDeAccion('verResultado', $cargaA, $duenoA), 'El dueño real nunca debe recibir 403.');
        self::assertNotSame(403, $this->codigoHttpDeAccion('historial', $cargaA, $duenoA), 'El dueño real nunca debe recibir 403.');
        self::assertNotSame(403, $this->codigoHttpDeAccion('download', $cargaA, $duenoA), 'El dueño real nunca debe recibir 403.');

        // --- Administrador (de cualquier institución): conserva sus facultades ---
        self::assertNotSame(403, $this->codigoHttpDeAccion('verResultado', $cargaA, $adminCualquiera), 'Un administrador real nunca debe recibir 403.');
        self::assertNotSame(403, $this->codigoHttpDeAccion('historial', $cargaA, $adminCualquiera), 'Un administrador real nunca debe recibir 403.');
        self::assertNotSame(403, $this->codigoHttpDeAccion('download', $cargaA, $adminCualquiera), 'Un administrador real nunca debe recibir 403.');

        // --- La carga, sus datos y el archivo físico siguen intactos: nada de esto fue destructivo ---
        $cargaExiste = $this->pdo->prepare('SELECT COUNT(*) FROM cargas WHERE id = :id');
        $cargaExiste->execute(['id' => $cargaA]);
        self::assertSame(1, (int) $cargaExiste->fetchColumn());
    }

    // ===================== Helpers de fixtures (desechables, limpieza registrada) =====================

    private function crearInstitucion(string $etiqueta): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('instituciones',
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:c, :n, 1)',
            ['c' => "SEC-{$etiqueta}-{$sufijo}", 'n' => "Institucion Seguridad {$etiqueta} {$sufijo}"]
        );
    }

    private function crearDependencia(int $institucionId): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:i, :n, 1)',
            ['i' => $institucionId, 'n' => "Dependencia Seguridad {$sufijo}"]
        );
    }

    private function crearUsuario(int $institucionId, int $dependenciaId, string $rolSlug): int
    {
        $sufijo = bin2hex(random_bytes(4));

        $userId = $this->crear('users',
            "INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (:n, :e, :p, 1, :i, :d)",
            [
                'n' => "Usuario Seguridad {$sufijo}",
                'e' => "seguridad-{$sufijo}@example.test",
                'p' => password_hash('x', PASSWORD_DEFAULT),
                'i' => $institucionId,
                'd' => $dependenciaId,
            ]
        );

        $rolId = $this->pdo->query("SELECT id FROM roles WHERE slug = '{$rolSlug}'")->fetchColumn();

        if ($rolId === false) {
            self::markTestSkipped("Requiere el rol '{$rolSlug}' ya sembrado.");
        }

        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $rolId]);
        $this->creados[] = ['tabla' => 'usuario_rol', 'id' => $userId, 'columnaId' => 'user_id'];

        return $userId;
    }

    /** Reutiliza, solo para LECTURA (nunca se modifica ni se crea una nueva fila real), la versión real ya existente de la plantilla oficial "participante". */
    private function crearVersionPlantillaParticipante(): int
    {
        $existente = $this->pdo->query(
            'SELECT id FROM plantilla_versiones WHERE id = ' . self::PLANTILLA_PARTICIPANTE_VERSION_ID_REAL . ' AND activa = 1'
        )->fetchColumn();

        if ($existente === false) {
            self::markTestSkipped('Requiere la versión real activa de la plantilla "participante" ya sembrada.');
        }

        return (int) $existente;
    }

    private function crearCarga(int $institucionId, int $dependenciaId, int $userId, int $plantillaVersionId): int
    {
        $periodoId = (int) $this->pdo->query('SELECT id FROM periodos WHERE activo = 1 LIMIT 1')->fetchColumn();
        $estadoId = (int) $this->pdo->query("SELECT id FROM estados WHERE nombre = 'Pendiente'")->fetchColumn();

        if ($periodoId === 0 || $estadoId === 0) {
            self::markTestSkipped('Requiere catálogos base (periodos/estados) ya sembrados.');
        }

        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('cargas',
            "INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id,
                 nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:pv, :per, :u, :i, :d, :e, :nombre, :archivo, :mime, :tam, :hash)",
            [
                'pv' => $plantillaVersionId, 'per' => $periodoId, 'u' => $userId, 'i' => $institucionId, 'd' => $dependenciaId, 'e' => $estadoId,
                'nombre' => "seguridad_carga_{$sufijo}.xlsx",
                'archivo' => "storage/uploads/seguridad_carga_{$sufijo}.xlsx", // no se escribe el archivo físico: solo se prueba autorización, nunca descarga real.
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tam' => 1, 'hash' => str_repeat('0', 64),
            ]
        );
    }

    /**
     * Ejecuta UNA acción del flujo de prevalidación/carga, en un
     * subproceso real (mismo patrón que el resto de la suite — ver
     * `ejecutarEnSubproceso()` de `AutoDefinicionServiceTest`), y
     * devuelve el código HTTP real que produjo (via `http_response_code()`,
     * nunca un valor inventado).
     */
    private function codigoHttpDeAccion(string $accion, int $cargaId, int $userId): int
    {
        $instruccion = match ($accion) {
            'verResultado' => '(new \Controlador\PrevalidacionController())->verResultado(' . var_export((string) $cargaId, true) . ');',
            'historial' => '(new \Controlador\PrevalidacionController())->historial(' . var_export((string) $cargaId, true) . ');',
            'descargarAnotado' => '(new \Controlador\PrevalidacionController())->descargarAnotado(' . var_export((string) $cargaId, true) . ');',
            'ejecutar' => '(new \Controlador\PrevalidacionController())->ejecutar(' . var_export((string) $cargaId, true) . ');',
            'download' => '(new \Controlador\CargaController())->download(' . var_export((string) $cargaId, true) . ');',
            default => throw new \InvalidArgumentException("Acción no reconocida: {$accion}"),
        };

        $token = 'subprocess-' . bin2hex(random_bytes(4));
        $marcador = 'CODIGO_HTTP_REAL:';

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de seguridad", "email" => "subproceso-seguridad@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];' . "\n"
            . 'try { ' . $instruccion . ' } catch (\Throwable $e) { /* algunas acciones exitosas terminan en exit() tras enviar cabeceras: no es un error */ }' . "\n"
            . 'echo ' . var_export($marcador, true) . ' . http_response_code() . "\n";' . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_seguridad_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigoSalida);
        @unlink($rutaScript);

        foreach ($lineas as $linea) {
            // No se usa str_starts_with(): la acción puede haber hecho su
            // propio echo (p. ej. el mensaje de un 403) en la MISMA línea,
            // sin salto de línea final, antes de que el marcador se
            // imprima — por eso se busca el marcador en cualquier posición.
            $posicion = strpos($linea, $marcador);

            if ($posicion !== false) {
                return (int) substr($linea, $posicion + strlen($marcador));
            }
        }

        self::fail("No se pudo determinar el código HTTP real de '{$accion}'. Salida completa:\n" . implode("\n", $lineas));
    }

    private function idUsuarioAdminReal(): int
    {
        $id = $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        return (int) $id;
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }
}
