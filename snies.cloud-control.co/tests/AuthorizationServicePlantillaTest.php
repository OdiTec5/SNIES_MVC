<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\AuthorizationService;

/**
 * Prueba de INTEGRACIÓN real contra MariaDB de
 * `AuthorizationService::estaAutorizadoParaPlantilla()` /
 * `estaAutorizadoParaCarga()` — Sprint correctivo "Ajustes funcionales
 * de dashboard, permisos de plantillas y documentos de normatividad"
 * (ajuste 4: restricción de "Empresas de la IES" a Admisiones).
 *
 * Mismo patrón que el resto de la suite: fixtures propios con sufijo
 * aleatorio, institución y dependencia DESECHABLES (nunca se reutiliza
 * la institución/dependencia "Admisiones" reales) para que la prueba de
 * "pertenece a Admisiones" no dependa de, ni pueda chocar con, datos
 * reales — se construye una dependencia llamada igual ("Admisiones")
 * pero bajo una institución propia y aislada. Limpieza completa en
 * tearDown().
 */
class AuthorizationServicePlantillaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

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

    public function test_admin_esta_autorizado_para_cualquier_plantilla_incluida_una_restringida(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');
        $admin = $this->crearUsuario($f['institucion_otra_id'], null, 'admin');

        self::assertTrue((new AuthorizationService())->estaAutorizadoParaPlantilla($admin, $plantillaEmpresa));
    }

    public function test_plantilla_no_restringida_sigue_solo_el_criterio_de_modulo(): void
    {
        $f = $this->fixtureBase();
        $plantillaNormal = $this->crearPlantilla($f['modulo_id'], 'plantilla-normal-' . bin2hex(random_bytes(3)), 'Plantilla normal');

        self::assertTrue(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_modulo_id'], $plantillaNormal),
            'Un usuario autorizado para el módulo debe poder usar una plantilla SIN restricción propia.'
        );
        self::assertFalse(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_sin_modulo_id'], $plantillaNormal),
            'Un usuario SIN autorización para el módulo no debe poder usarla, restringida o no.'
        );
    }

    public function test_plantilla_restringida_autoriza_al_usuario_de_la_dependencia_exigida(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');

        self::assertTrue(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_admisiones_id'], $plantillaEmpresa),
            'Un usuario de la dependencia "Admisiones" (autorizado además para el módulo) debe poder usarla.'
        );
    }

    public function test_plantilla_restringida_deniega_a_usuario_de_otra_dependencia_aunque_el_modulo_sea_compartido(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');

        self::assertFalse(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_modulo_id'], $plantillaEmpresa),
            'Autorizado para el módulo pero de OTRA dependencia: debe quedar denegado para esta plantilla concreta.'
        );
    }

    public function test_plantilla_restringida_deniega_si_el_modulo_no_esta_autorizado_en_absoluto(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');

        self::assertFalse(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_sin_modulo_id'], $plantillaEmpresa)
        );
    }

    public function test_estaAutorizadoParaCarga_el_dueno_siempre_puede_acceder_aunque_no_cumpla_la_restriccion(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');
        $versionId = $this->crearVersion($plantillaEmpresa);
        // El propio usuario de otra dependencia es el DUEÑO de la carga
        // (p. ej. la creó antes de que existiera la restricción, o por un
        // fallo distinto ya cubierto en otra parte): sigue viendo lo suyo.
        $cargaId = $this->crearCarga($f, $versionId, $f['user_modulo_id']);

        $carga = ['id' => $cargaId, 'user_id' => $f['user_modulo_id'], 'institucion_id' => $f['institucion_otra_id']];

        self::assertTrue((new AuthorizationService())->estaAutorizadoParaCarga($f['user_modulo_id'], $carga));
    }

    public function test_estaAutorizadoParaCarga_otro_usuario_del_modulo_compartido_sin_la_dependencia_exigida_es_denegado(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');
        $versionId = $this->crearVersion($plantillaEmpresa);
        $cargaId = $this->crearCarga($f, $versionId, $f['user_admisiones_id']);

        $carga = ['id' => $cargaId, 'user_id' => $f['user_admisiones_id'], 'institucion_id' => $f['institucion_otra_id']];

        self::assertFalse(
            (new AuthorizationService())->estaAutorizadoParaCarga($f['user_modulo_id'], $carga),
            'Otro usuario autorizado para el módulo, pero de otra dependencia, no debe ver esta carga ajena.'
        );
    }

    public function test_estaAutorizadoParaCarga_otro_usuario_de_la_dependencia_exigida_puede_acceder(): void
    {
        $f = $this->fixtureBase();
        $plantillaEmpresa = $this->crearPlantilla($f['modulo_id'], 'empresa', 'Empresas de la IES');
        $versionId = $this->crearVersion($plantillaEmpresa);
        $otroUsuarioAdmisiones = $this->crearUsuario($f['institucion_otra_id'], $f['dependencia_admisiones_id'], 'operador');
        $this->asignarModulo($otroUsuarioAdmisiones, $f['modulo_id']);
        $cargaId = $this->crearCarga($f, $versionId, $f['user_admisiones_id']);

        $carga = ['id' => $cargaId, 'user_id' => $f['user_admisiones_id'], 'institucion_id' => $f['institucion_otra_id']];

        self::assertTrue(
            (new AuthorizationService())->estaAutorizadoParaCarga($otroUsuarioAdmisiones, $carga),
            'Dos usuarios DISTINTOS de Admisiones comparten el espacio de trabajo de esta plantilla.'
        );
    }

    // ============ Sprint 2: lista cerrada de plantillas por módulo ============

    public function test_lista_cerrada_solo_afecta_al_modulo_participante(): void
    {
        $authz = new AuthorizationService();

        self::assertTrue($authz->plantillaPermitidaPorModulo('participante', 'participante'));
        self::assertTrue($authz->plantillaPermitidaPorModulo('participante', 'actualizar'));
        self::assertFalse($authz->plantillaPermitidaPorModulo('participante', 'empresa'));
        self::assertFalse($authz->plantillaPermitidaPorModulo('participante', 'plantilla-nueva'), 'Cierre seguro.');
        self::assertFalse($authz->plantillaPermitidaPorModulo('participante', null), 'Cierre seguro sin slug.');

        // Cualquier otro módulo: sin restricción por esta lista.
        self::assertTrue($authz->plantillaPermitidaPorModulo('investigacion', 'empresa'));
        self::assertTrue($authz->plantillaPermitidaPorModulo('estudiantil', 'cualquier-plantilla'));
        self::assertTrue($authz->plantillaPermitidaPorModulo(null, null));
    }

    public function test_no_admin_accede_solo_a_participante_y_actualizar_en_el_modulo_participante(): void
    {
        $f = $this->fixtureBase();
        $moduloParticipante = $this->moduloParticipanteId();
        $authz = new AuthorizationService();

        $participante = $this->crearPlantilla($moduloParticipante, 'participante', 'Participante Prueba');
        $actualizar = $this->crearPlantilla($moduloParticipante, 'actualizar', 'Actualizar Prueba');
        $empresa = $this->crearPlantilla($moduloParticipante, 'empresa', 'Empresas Prueba');
        $nueva = $this->crearPlantilla($moduloParticipante, 'plantilla-nueva-' . bin2hex(random_bytes(3)), 'Nueva Prueba');

        // Operador de una dependencia cualquiera, sin ninguna fila en usuario_modulo.
        $operador = $f['user_sin_modulo_id'];

        self::assertTrue($authz->estaAutorizadoParaPlantilla($operador, $participante));
        self::assertTrue($authz->estaAutorizadoParaPlantilla($operador, $actualizar));
        self::assertFalse($authz->estaAutorizadoParaPlantilla($operador, $empresa));
        self::assertFalse($authz->estaAutorizadoParaPlantilla($operador, $nueva), 'Cierre seguro.');
    }

    public function test_operador_de_admisiones_tampoco_accede_a_empresa_en_participante(): void
    {
        $f = $this->fixtureBase();
        $empresa = $this->crearPlantilla($this->moduloParticipanteId(), 'empresa', 'Empresas Prueba');

        self::assertFalse(
            (new AuthorizationService())->estaAutorizadoParaPlantilla($f['user_admisiones_id'], $empresa),
            'Desde el Sprint 2 ningún usuario no administrador accede a Empresas, ni siquiera de Admisiones.'
        );
    }

    public function test_admin_conserva_acceso_a_las_tres_plantillas_de_participante(): void
    {
        $f = $this->fixtureBase();
        $moduloParticipante = $this->moduloParticipanteId();
        $admin = $this->crearUsuario($f['institucion_otra_id'], $f['dependencia_otra_id'], 'admin');
        $authz = new AuthorizationService();

        foreach (['participante', 'actualizar', 'empresa'] as $slug) {
            $plantilla = $this->crearPlantilla($moduloParticipante, $slug, 'Admin ' . $slug);
            self::assertTrue($authz->estaAutorizadoParaPlantilla($admin, $plantilla), "Admin debe acceder a {$slug}.");
        }
    }

    public function test_otros_modulos_no_cambian_con_la_lista_cerrada(): void
    {
        $f = $this->fixtureBase();
        $authz = new AuthorizationService();

        // Módulo de prueba (no `participante`), asignado vía usuario_modulo.
        $plantillaCualquiera = $this->crearPlantilla($f['modulo_id'], 'actualizar-otro-modulo', 'Otra Prueba');
        self::assertTrue($authz->estaAutorizadoParaPlantilla($f['user_modulo_id'], $plantillaCualquiera));
        self::assertFalse(
            $authz->estaAutorizadoParaPlantilla($f['user_sin_modulo_id'], $plantillaCualquiera),
            'Sin usuario_modulo sigue sin acceso, exactamente igual que antes.'
        );
    }

    public function test_carga_de_empresa_en_participante_admin_y_dueno_conservan_acceso_otro_operador_no(): void
    {
        $f = $this->fixtureBase();
        $empresa = $this->crearPlantilla($this->moduloParticipanteId(), 'empresa', 'Empresas Carga Prueba');
        $version = $this->crearVersion($empresa);
        $dueno = $f['user_admisiones_id'];
        $cargaId = $this->crearCarga($f, $version, $dueno);
        $carga = ['id' => $cargaId, 'user_id' => $dueno, 'institucion_id' => $f['institucion_otra_id']];
        $admin = $this->crearUsuario($f['institucion_otra_id'], $f['dependencia_otra_id'], 'admin');
        $authz = new AuthorizationService();

        self::assertTrue($authz->estaAutorizadoParaCarga($admin, $carga), 'El admin conserva acceso.');
        self::assertTrue($authz->estaAutorizadoParaCarga($dueno, $carga), 'El dueño conserva acceso a su carga.');
        self::assertFalse($authz->estaAutorizadoParaCarga($f['user_modulo_id'], $carga));
    }

    // ===================== Helpers =====================

    /**
     * El slug `participante` es UNIQUE en `modulos`, así que estos casos
     * usan el módulo real (no se puede crear uno propio con ese slug);
     * solo se le añaden plantillas desechables, que tearDown() elimina.
     */
    private function moduloParticipanteId(): int
    {
        $id = $this->pdo->query("SELECT id FROM modulos WHERE slug = 'participante'")->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el módulo "participante" ya sembrado.');
        }

        return (int) $id;
    }

    /**
     * @return array{
     *     institucion_otra_id:int, dependencia_otra_id:int, dependencia_admisiones_id:int,
     *     modulo_id:int, periodo_id:int,
     *     user_modulo_id:int, user_sin_modulo_id:int, user_admisiones_id:int
     * }
     */
    private function fixtureBase(): array
    {
        $sufijo = bin2hex(random_bytes(4));

        $institucionOtraId = $this->crear('instituciones',
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:codigo, :nombre, 1)',
            ['codigo' => 'AUTZ-' . $sufijo, 'nombre' => 'Institucion Autorizacion Prueba ' . $sufijo]
        );

        $dependenciaOtraId = $this->crear('dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)',
            ['institucion_id' => $institucionOtraId, 'nombre' => 'Dependencia Otra Prueba ' . $sufijo]
        );

        // Dependencia llamada EXACTAMENTE "Admisiones" (así es como
        // AuthorizationService la reconoce: por nombre real, nunca por
        // id fijo), pero bajo una institución propia desechable — nunca
        // la fila real de producción.
        $dependenciaAdmisionesId = $this->crear('dependencias',
            'INSERT INTO dependencias (institucion_id, nombre, activo) VALUES (:institucion_id, :nombre, 1)',
            ['institucion_id' => $institucionOtraId, 'nombre' => 'Admisiones']
        );

        $moduloId = $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)',
            ['nombre' => 'Modulo Autorizacion Prueba ' . $sufijo, 'slug' => 'modulo-autz-prueba-' . $sufijo]
        );

        $periodoId = $this->crear('periodos',
            'INSERT INTO periodos (nombre, anio, semestre, activo) VALUES (:nombre, 2026, 1, 1)',
            ['nombre' => 'AUTZ-' . $sufijo]
        );

        $userModuloId = $this->crearUsuario($institucionOtraId, $dependenciaOtraId, 'operador');
        $this->asignarModulo($userModuloId, $moduloId);

        $userSinModuloId = $this->crearUsuario($institucionOtraId, $dependenciaOtraId, 'operador');
        // Sin fila en usuario_modulo: deliberadamente no autorizado para
        // el módulo de prueba (y el módulo de prueba NO es universal).

        $userAdmisionesId = $this->crearUsuario($institucionOtraId, $dependenciaAdmisionesId, 'operador');
        $this->asignarModulo($userAdmisionesId, $moduloId);

        return [
            'institucion_otra_id' => $institucionOtraId,
            'dependencia_otra_id' => $dependenciaOtraId,
            'dependencia_admisiones_id' => $dependenciaAdmisionesId,
            'modulo_id' => $moduloId,
            'periodo_id' => $periodoId,
            'user_modulo_id' => $userModuloId,
            'user_sin_modulo_id' => $userSinModuloId,
            'user_admisiones_id' => $userAdmisionesId,
        ];
    }

    private function crearPlantilla(int $moduloId, string $slug, string $nombreBase): int
    {
        $sufijo = bin2hex(random_bytes(3));

        return $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            ['modulo_id' => $moduloId, 'nombre' => $nombreBase . ' ' . $sufijo, 'slug' => $slug]
        );
    }

    private function crearVersion(int $plantillaId): int
    {
        $sufijo = bin2hex(random_bytes(3));

        return $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, activa) VALUES (:plantilla_id, :version, 1)",
            ['plantilla_id' => $plantillaId, 'version' => '1.0-' . $sufijo]
        );
    }

    private function crearUsuario(int $institucionId, ?int $dependenciaId, string $rolSlug): int
    {
        $sufijo = bin2hex(random_bytes(4));

        $userId = $this->crear('users',
            'INSERT INTO users (institucion_id, dependencia_id, nombre, email, password, activo)
             VALUES (:institucion_id, :dependencia_id, :nombre, :email, :password, 1)',
            [
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'nombre' => 'Usuario Autorizacion Prueba ' . $sufijo,
                'email' => "autz-prueba-$sufijo@example.test",
                'password' => password_hash('x', PASSWORD_DEFAULT),
            ]
        );

        // usuario_rol / usuario_modulo tienen clave primaria COMPUESTA
        // (sin columna `id`): no se registran en $this->creados (que
        // asume `id`) — se limpian solas por ON DELETE CASCADE en cuanto
        // se borra la fila de `users` en tearDown().
        $rolId = (int) $this->pdo->query("SELECT id FROM roles WHERE slug = '{$rolSlug}'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:user_id, :rol_id)')
            ->execute(['user_id' => $userId, 'rol_id' => $rolId]);

        return $userId;
    }

    private function asignarModulo(int $userId, int $moduloId): void
    {
        $this->pdo->prepare('INSERT INTO usuario_modulo (user_id, modulo_id) VALUES (:user_id, :modulo_id)')
            ->execute(['user_id' => $userId, 'modulo_id' => $moduloId]);
    }

    /**
     * @param array{institucion_otra_id:int,dependencia_otra_id:int,periodo_id:int,...} $f
     */
    private function crearCarga(array $f, int $versionId, int $userId): int
    {
        $sufijo = bin2hex(random_bytes(4));
        $estadoId = (int) $this->pdo->query("SELECT id FROM estados WHERE nombre = 'Pendiente'")->fetchColumn();

        return $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id, estado_id,
                 nombre_archivo_original, archivo_path)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id, :estado_id,
                 :nombre_archivo_original, :archivo_path)',
            [
                'plantilla_version_id' => $versionId,
                'periodo_id' => $f['periodo_id'],
                'user_id' => $userId,
                'institucion_id' => $f['institucion_otra_id'],
                'dependencia_id' => $f['dependencia_otra_id'],
                'estado_id' => $estadoId,
                'nombre_archivo_original' => 'autz_prueba_' . $sufijo . '.xlsx',
                'archivo_path' => 'storage/uploads/autz_prueba_' . $sufijo . '.xlsx',
            ]
        );
    }

    private function crear(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = ['tabla' => $tabla, 'id' => $id];

        return $id;
    }
}
