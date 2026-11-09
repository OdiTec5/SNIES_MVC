<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\CargaService;

/**
 * Sprint de seguridad "...", fase correctiva — Fase A: IDOR de metadatos
 * en `/mis-modulos/{id}/cargas` (historial compartido de un módulo
 * universal). Dos instituciones ficticias (A con una carga real propia,
 * B con un operador) — nunca las cargas reales 1831-1833.
 *
 * Mismo patrón ya establecido en `AuthorizationServiceCargaInstitucionTest`:
 * sin base de datos de pruebas aislada en este proyecto, así que las
 * llamadas puras de servicio se hacen dentro de fixtures desechables con
 * limpieza verificada (create -> verificar -> borrar).
 */
class MiModuloCargasInstitucionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    private const PLANTILLA_PARTICIPANTE_VERSION_ID_REAL = 1659; // slug 'participante', módulo universal real — solo lectura.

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

    /**
     * Nivel de servicio (datos crudos, sin HTML de por medio): el
     * historial del módulo universal, acotado a la institución de B,
     * nunca debe incluir la carga de A — y acotado a la institución de
     * A, sí debe incluirla. El administrador (sin filtro, `null`) sigue
     * viendo ambas.
     */
    public function test_porModulo_filtra_por_institucion_y_admin_ve_todo(): void
    {
        $instA = $this->crearInstitucion('IntA');
        $depA = $this->crearDependencia($instA);
        $duenoA = $this->crearUsuario($instA, $depA, 'operador');

        $instB = $this->crearInstitucion('IntB');
        $depB = $this->crearDependencia($instB);
        $this->crearUsuario($instB, $depB, 'operador');

        $versionId = $this->versionPlantillaParticipante();
        $cargaA = $this->crearCarga($instA, $depA, $duenoA, $versionId, 'metadato-exclusivo-de-institucion-A');

        $moduloId = $this->moduloDeLaVersion($versionId);
        $cargaService = new CargaService();

        $listadoParaB = $cargaService->porModulo($moduloId, $instB);
        self::assertSame([], array_filter($listadoParaB, static fn (array $c) => (int) $c['id'] === $cargaA), 'La institución B nunca debe ver la carga de A en el historial del módulo.');

        $listadoParaA = $cargaService->porModulo($moduloId, $instA);
        self::assertNotEmpty(array_filter($listadoParaA, static fn (array $c) => (int) $c['id'] === $cargaA), 'La institución A debe seguir viendo su propia carga.');

        $listadoAdmin = $cargaService->porModulo($moduloId, null);
        self::assertNotEmpty(array_filter($listadoAdmin, static fn (array $c) => (int) $c['id'] === $cargaA), 'El administrador (sin filtro) debe seguir viendo la carga de cualquier institución.');
    }

    /** Mismo filtro para porPlantilla() (historial acotado a una sola tarjeta). */
    public function test_porPlantilla_filtra_por_institucion(): void
    {
        $instA = $this->crearInstitucion('IntA');
        $depA = $this->crearDependencia($instA);
        $duenoA = $this->crearUsuario($instA, $depA, 'operador');

        $instB = $this->crearInstitucion('IntB');

        $versionId = $this->versionPlantillaParticipante();
        $cargaA = $this->crearCarga($instA, $depA, $duenoA, $versionId, 'metadato-exclusivo-plantilla-A');
        $plantillaId = (int) $this->pdo->query("SELECT plantilla_id FROM plantilla_versiones WHERE id = {$versionId}")->fetchColumn();

        $cargaService = new CargaService();

        $listadoParaB = $cargaService->porPlantilla($plantillaId, $instB);
        self::assertSame([], array_filter($listadoParaB, static fn (array $c) => (int) $c['id'] === $cargaA));

        $listadoParaA = $cargaService->porPlantilla($plantillaId, $instA);
        self::assertNotEmpty(array_filter($listadoParaA, static fn (array $c) => (int) $c['id'] === $cargaA));
    }

    /**
     * Extremo a extremo, contra el controlador real y la vista real
     * renderizada (no solo los datos crudos del servicio): el HTML que
     * `/mis-modulos/{id}/cargas` produce para el operador B NUNCA debe
     * contener el nombre de archivo (metadato) de la carga de A, ni
     * siquiera como fila sin enlace. El propio operador de A, en la
     * misma pantalla, sigue viéndolo.
     */
    public function test_vista_real_de_cargas_del_modulo_nunca_expone_metadatos_de_otra_institucion(): void
    {
        $instA = $this->crearInstitucion('IntA');
        $depA = $this->crearDependencia($instA);
        $duenoA = $this->crearUsuario($instA, $depA, 'operador');

        $instB = $this->crearInstitucion('IntB');
        $depB = $this->crearDependencia($instB);
        $operadorB = $this->crearUsuario($instB, $depB, 'operador');

        $versionId = $this->versionPlantillaParticipante();
        $marcadorUnico = 'marcador-unico-' . bin2hex(random_bytes(4));
        $this->crearCarga($instA, $depA, $duenoA, $versionId, $marcadorUnico);

        $moduloId = $this->moduloDeLaVersion($versionId);

        $htmlParaB = $this->renderizarCargasDelModulo($moduloId, $operadorB);
        self::assertStringNotContainsString($marcadorUnico, $htmlParaB, 'La vista real nunca debe mostrar, ni como fila sin enlace, el metadato de una carga de otra institución.');

        $htmlParaA = $this->renderizarCargasDelModulo($moduloId, $duenoA);
        self::assertStringContainsString($marcadorUnico, $htmlParaA, 'El propio dueño (misma institución) debe seguir viendo su carga en esta pantalla.');
    }

    /**
     * El administrador, en la misma pantalla, conserva la visibilidad de
     * todas las instituciones (requisito explícito de la fase correctiva:
     * "el administrador debe conservar el acceso que le corresponde").
     */
    public function test_vista_real_de_cargas_del_modulo_el_administrador_sigue_viendo_todo(): void
    {
        $instA = $this->crearInstitucion('IntA');
        $depA = $this->crearDependencia($instA);
        $duenoA = $this->crearUsuario($instA, $depA, 'operador');

        $versionId = $this->versionPlantillaParticipante();
        $marcadorUnico = 'marcador-unico-admin-' . bin2hex(random_bytes(4));
        $this->crearCarga($instA, $depA, $duenoA, $versionId, $marcadorUnico);

        $moduloId = $this->moduloDeLaVersion($versionId);
        $adminId = $this->idUsuarioAdminReal();

        $htmlParaAdmin = $this->renderizarCargasDelModulo($moduloId, $adminId);
        self::assertStringContainsString($marcadorUnico, $htmlParaAdmin, 'El administrador debe seguir viendo cargas de cualquier institución en esta pantalla.');
    }

    /**
     * El maestro compartido de Participantes (ParticipanteController) es
     * una ruta COMPLETAMENTE SEPARADA (nunca pasa por CargaService) — se
     * confirma aquí, explícitamente, que esta corrección (que solo tocó
     * el historial de CARGAS diligenciadas) no le afecta en absoluto.
     */
    public function test_el_maestro_compartido_de_participantes_sigue_sin_depender_de_cargaservice(): void
    {
        $fuente = file_get_contents(base_path('controlador/ParticipanteController.php'));
        self::assertStringNotContainsString('CargaService', (string) $fuente, 'El maestro compartido de Participantes debe seguir siendo independiente del historial de cargas.');
    }

    // ===================== Helpers de fixtures (desechables, limpieza registrada) =====================

    private function crearInstitucion(string $etiqueta): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('instituciones',
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:c, :n, 1)',
            ['c' => "SECB-{$etiqueta}-{$sufijo}", 'n' => "Institucion SeguridadB {$etiqueta} {$sufijo}"]
        );
    }

    private function crearDependencia(int $institucionId): int
    {
        $sufijo = bin2hex(random_bytes(4));

        return $this->crear('dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:i, :n, 1)',
            ['i' => $institucionId, 'n' => "Dependencia SeguridadB {$sufijo}"]
        );
    }

    private function crearUsuario(int $institucionId, int $dependenciaId, string $rolSlug): int
    {
        $sufijo = bin2hex(random_bytes(4));

        $userId = $this->crear('users',
            "INSERT INTO users (nombre, email, password, activo, institucion_id, dependencia_id)
             VALUES (:n, :e, :p, 1, :i, :d)",
            [
                'n' => "Usuario SeguridadB {$sufijo}",
                'e' => "seguridadb-{$sufijo}@example.test",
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

    private function versionPlantillaParticipante(): int
    {
        $existente = $this->pdo->query(
            'SELECT id FROM plantilla_versiones WHERE id = ' . self::PLANTILLA_PARTICIPANTE_VERSION_ID_REAL . ' AND activa = 1'
        )->fetchColumn();

        if ($existente === false) {
            self::markTestSkipped('Requiere la versión real activa de la plantilla "participante" ya sembrada.');
        }

        return (int) $existente;
    }

    private function moduloDeLaVersion(int $plantillaVersionId): int
    {
        return (int) $this->pdo->query(
            "SELECT p.modulo_id FROM plantilla_versiones pv INNER JOIN plantillas p ON p.id = pv.plantilla_id WHERE pv.id = {$plantillaVersionId}"
        )->fetchColumn();
    }

    private function crearCarga(int $institucionId, int $dependenciaId, int $userId, int $plantillaVersionId, string $nombreMarcador): int
    {
        $periodoId = (int) $this->pdo->query('SELECT id FROM periodos WHERE activo = 1 LIMIT 1')->fetchColumn();
        $estadoId = (int) $this->pdo->query("SELECT id FROM estados WHERE nombre = 'Pendiente'")->fetchColumn();

        if ($periodoId === 0 || $estadoId === 0) {
            self::markTestSkipped('Requiere catálogos base (periodos/estados) ya sembrados.');
        }

        return $this->crear('cargas',
            "INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id,
                 nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:pv, :per, :u, :i, :d, :e, :nombre, :archivo, :mime, :tam, :hash)",
            [
                'pv' => $plantillaVersionId, 'per' => $periodoId, 'u' => $userId, 'i' => $institucionId, 'd' => $dependenciaId, 'e' => $estadoId,
                'nombre' => "{$nombreMarcador}.xlsx",
                'archivo' => "storage/uploads/{$nombreMarcador}.xlsx", // no se escribe el archivo físico: solo se prueba el listado, nunca descarga real.
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tam' => 1, 'hash' => str_repeat('0', 64),
            ]
        );
    }

    /**
     * Ejecuta `MiModuloController::cargas()` en el MISMO proceso (nunca
     * redirige ni llama `exit()`, a diferencia de las acciones de
     * `PrevalidacionController`/`CargaController` — ver sus propios
     * métodos, que sí usan subproceso) y devuelve el HTML real
     * renderizado.
     */
    private function renderizarCargasDelModulo(int $moduloId, int $userId): string
    {
        $_SESSION['auth_user'] = ['id' => $userId, 'nombre' => 'Prueba', 'email' => 'prueba@snies.local'];
        unset($_GET['plantilla_id']);

        ob_start();
        (new \Controlador\MiModuloController())->cargas((string) $moduloId);

        return ob_get_clean();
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
