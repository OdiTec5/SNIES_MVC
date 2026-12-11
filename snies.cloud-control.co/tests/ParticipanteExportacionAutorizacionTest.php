<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Autorización de la exportación masiva del maestro de participantes
 * (requerimiento del propietario 2026-11-30, sobre LIB-C SEG-002): la pueden
 * usar administradores y operadores autorizados de cualquier dependencia,
 * siempre acotada a globales + la institución del usuario según la base.
 *
 * Integración real contra MariaDB (ejecutar con DB_DATABASE=snies_mvc_test).
 * descargarMaestro() termina en exit(), por eso cada petición se ejecuta en
 * un subproceso PHP que imprime al final el código HTTP fijado.
 */
class ParticipanteExportacionAutorizacionTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<array{0:string,1:string,2:int}> tabla, columna, valor (borrado en orden inverso) */
    private array $creados = [];

    /** @var list<string> */
    private array $temporales = [];

    private string $sufijo = '';

    /** @var array<string,int> */
    private array $ids = [];

    protected function setUp(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere la extensión pdo_mysql.');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $this->pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        $this->sufijo = bin2hex(random_bytes(4));
        $this->sembrar();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach (array_reverse($this->creados) as [$tabla, $columna, $valor]) {
            $this->pdo->prepare("DELETE FROM {$tabla} WHERE {$columna} = :v")->execute(['v' => $valor]);
        }
    }

    // ===================== Permitidos =====================

    public function test_administrador_autorizado_exporta_globales_y_su_institucion(): void
    {
        $r = $this->descargar($this->ids['admin_a']);

        self::assertSame(200, $r['codigo'], $r['salida']);
        $this->assertAlcanceInstitucionA($r['salida']);
    }

    public function test_operadores_de_dependencias_distintas_de_la_misma_institucion_exportan(): void
    {
        foreach (['operador_a_dep1', 'operador_a_dep2', 'operador_a_sin_dependencia'] as $usuario) {
            $r = $this->descargar($this->ids[$usuario]);

            self::assertSame(200, $r['codigo'], "{$usuario}: {$r['salida']}");
            $this->assertAlcanceInstitucionA($r['salida']);
        }
    }

    public function test_operador_de_otra_institucion_no_obtiene_registros_ajenos(): void
    {
        $r = $this->descargar($this->ids['operador_b']);

        self::assertSame(200, $r['codigo'], $r['salida']);
        self::assertStringContainsString($this->doc('GLOBAL'), $r['salida'], 'Los globales se exportan a toda institución válida.');
        self::assertStringContainsString($this->doc('B'), $r['salida']);
        self::assertStringNotContainsString($this->doc('A'), $r['salida'], 'Nunca registros de otra institución.');
    }

    // ===================== Denegados =====================

    public function test_usuario_sin_permiso_participantes_ver_es_denegado(): void
    {
        $r = $this->descargar($this->ids['sin_permiso']);

        self::assertSame(403, $r['codigo']);
        $this->assertSinDatos($r['salida']);
    }

    public function test_usuarios_sin_institucion_valida_son_denegados(): void
    {
        foreach (['sin_institucion', 'institucion_inactiva', 'cuenta_inactiva'] as $usuario) {
            $r = $this->descargar($this->ids[$usuario]);

            // SEC-003 (v1.2.0): la sesión de una cuenta inactiva se revoca en
            // require_auth(), ANTES de llegar a la exportación: redirección al
            // login (302) en lugar del 403 de la comprobación de exportación.
            // En ambos casos no se entrega ningún dato (aserciones siguientes).
            $esperado = $usuario === 'cuenta_inactiva' ? 302 : 403;

            self::assertSame($esperado, $r['codigo'], "{$usuario}: {$r['salida']}");
            $this->assertSinDatos($r['salida']);
            self::assertStringNotContainsString('maestro_participantes_', $r['salida']);
        }
    }

    // ===================== Manipulación de parámetros =====================

    public function test_parametros_del_cliente_no_amplian_el_alcance(): void
    {
        $b = $this->ids['inst_b'];
        $manipulacion = '$_GET = $_POST = $_REQUEST = $_COOKIE = ["institucion_id" => ' . $b . ', "institucion" => ' . $b
            . ', "alcance" => "todo", "q" => "%"];';

        $r = $this->descargar($this->ids['operador_a_dep1'], $manipulacion);
        self::assertSame(200, $r['codigo'], $r['salida']);
        $this->assertAlcanceInstitucionA($r['salida']);

        // Un usuario sin institución tampoco la obtiene por parámetro.
        $r = $this->descargar($this->ids['sin_institucion'], $manipulacion);
        self::assertSame(403, $r['codigo']);
        $this->assertSinDatos($r['salida']);
    }

    // ===================== CSV seguro (LIB-C) =====================

    public function test_csv_conserva_neutralizacion_ceros_y_formato(): void
    {
        $r = $this->descargar($this->ids['operador_a_dep2']);

        self::assertSame(200, $r['codigo'], $r['salida']);
        self::assertStringStartsWith("\xEF\xBB\xBF" . 'id,institucion_id,id_participante,num_documento,', $r['salida']);
        self::assertStringContainsString('"=""0' . $this->doc('GLOBAL') . '"""', $r['salida'], 'Documento protegido como texto con cero inicial.');
        self::assertStringContainsString("'=HYPERLINK(\"\"x\"\")", $r['salida'], 'Fórmula neutralizada con apóstrofo.');
        self::assertStringContainsString("'+57", $r['salida']);
        self::assertStringNotContainsString('Warning', $r['salida']);
        self::assertStringNotContainsString('Deprecated', $r['salida']);
    }

    // ===================== Visibilidad del botón =====================

    public function test_el_boton_coincide_con_la_autorizacion_real(): void
    {
        $enlace = 'participantes/maestro/descargar';

        foreach (['admin_a' => true, 'operador_a_dep1' => true, 'operador_b' => true,
                  'sin_institucion' => false, 'institucion_inactiva' => false] as $usuario => $visible) {
            $r = $this->ejecutar($this->ids[$usuario], '(new \Controlador\ParticipanteController())->index();');

            self::assertSame(200, $r['codigo'], "{$usuario}: {$r['salida']}");
            self::assertSame($visible, str_contains($r['salida'], $enlace), "Botón para {$usuario}");
            self::assertSame($visible, $this->descargar($this->ids[$usuario])['codigo'] === 200, "Controlador para {$usuario}");
        }
    }

    // ===================== Auditoría existente =====================

    public function test_la_exportacion_queda_en_el_registro_de_actividad(): void
    {
        $this->descargar($this->ids['operador_a_dep1']);
        $this->descargar($this->ids['sin_institucion']);

        $contar = function (string $usuario): int {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM actividad_log WHERE user_id = :u AND accion = 'maestro_participantes_descargado'"
            );
            $stmt->execute(['u' => $this->ids[$usuario]]);

            return (int) $stmt->fetchColumn();
        };

        self::assertSame(1, $contar('operador_a_dep1'));
        self::assertSame(0, $contar('sin_institucion'));
    }

    // ===================== Apoyo =====================

    private function assertAlcanceInstitucionA(string $csv): void
    {
        self::assertStringContainsString($this->doc('GLOBAL'), $csv);
        self::assertStringContainsString($this->doc('A'), $csv);
        self::assertStringNotContainsString($this->doc('B'), $csv, 'Nunca registros de otra institución.');
    }

    private function assertSinDatos(string $salida): void
    {
        foreach (['GLOBAL', 'A', 'B'] as $marca) {
            self::assertStringNotContainsString($this->doc($marca), $salida);
        }
    }

    private function doc(string $marca): string
    {
        return 'EXP' . $marca . $this->sufijo;
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function descargar(int $userId, string $antes = ''): array
    {
        return $this->ejecutar($userId, $antes . '(new \Controlador\ParticipanteController())->descargarMaestro();');
    }

    /**
     * @return array{codigo:int,salida:string}
     */
    private function ejecutar(int $userId, string $instruccion): array
    {
        $lineas = [
            '<?php',
            'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';',
            '\Nucleo\Env::load(' . var_export(dirname(__DIR__) . '/.env', true) . ');',
            '\Nucleo\Session::start();',
            '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Prueba exportación", "email" => "exp@snies.local"];',
            'register_shutdown_function(static function (): void { echo "\n#CODIGO#", (int) (http_response_code() ?: 200); });',
            $instruccion,
        ];

        $ruta = tempnam(sys_get_temp_dir(), 'exp_maestro_');
        file_put_contents($ruta, implode("\n", $lineas) . "\n");
        $this->temporales[] = $ruta;

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ruta) . ' 2>&1', $salida, $codigoProceso);
        $texto = implode("\n", $salida);

        self::assertMatchesRegularExpression('/#CODIGO#\d+$/', $texto, "Subproceso sin código final: {$texto}");
        $posicion = strrpos($texto, '#CODIGO#');

        return ['codigo' => (int) substr($texto, $posicion + 8), 'salida' => substr($texto, 0, $posicion)];
    }

    private function sembrar(): void
    {
        $s = $this->sufijo;

        $institucion = fn (string $clave, int $activo) => $this->ids[$clave] = $this->insertar(
            'instituciones',
            'INSERT INTO instituciones (codigo_snies, nombre, activo) VALUES (:c, :n, :a)',
            ['c' => 'T' . $clave[5] . $s, 'n' => "Institución prueba {$clave} {$s}", 'a' => $activo]
        );
        $institucion('inst_a', 1);
        $institucion('inst_b', 1);
        $institucion('inst_i', 0);

        $dependencia = fn (string $nombre) => $this->insertar(
            'dependencias',
            'INSERT INTO dependencias (institucion_id, nombre) VALUES (:i, :n)',
            ['i' => $this->ids['inst_a'], 'n' => "{$nombre} {$s}"]
        );
        $dep1 = $dependencia('Admisiones prueba');
        $dep2 = $dependencia('Bienestar prueba');

        $this->ids['rol_sin_permiso'] = $this->insertar(
            'roles',
            'INSERT INTO roles (nombre, slug) VALUES (:n, :s)',
            ['n' => "Sin permiso {$s}", 's' => "sin-permiso-{$s}"]
        );

        $rol = function (string $slug): int {
            $id = $this->pdo->query('SELECT id FROM roles WHERE slug = ' . $this->pdo->quote($slug))->fetchColumn();

            if ($id === false) {
                self::markTestSkipped("Requiere el rol sembrado '{$slug}'.");
            }

            return (int) $id;
        };

        $usuarios = [
            'admin_a' => [$this->ids['inst_a'], null, 1, $rol('admin')],
            'operador_a_dep1' => [$this->ids['inst_a'], $dep1, 1, $rol('operador')],
            'operador_a_dep2' => [$this->ids['inst_a'], $dep2, 1, $rol('operador')],
            'operador_a_sin_dependencia' => [$this->ids['inst_a'], null, 1, $rol('operador')],
            'operador_b' => [$this->ids['inst_b'], null, 1, $rol('operador')],
            'sin_permiso' => [$this->ids['inst_a'], $dep1, 1, $this->ids['rol_sin_permiso']],
            'sin_institucion' => [null, null, 1, $rol('operador')],
            'institucion_inactiva' => [$this->ids['inst_i'], null, 1, $rol('operador')],
            'cuenta_inactiva' => [$this->ids['inst_a'], $dep1, 0, $rol('operador')],
        ];

        foreach ($usuarios as $clave => [$institucionId, $dependenciaId, $activo, $rolId]) {
            $id = $this->insertar(
                'users',
                'INSERT INTO users (institucion_id, dependencia_id, nombre, email, password, activo)
                 VALUES (:i, :d, :n, :e, :p, :a)',
                ['i' => $institucionId, 'd' => $dependenciaId, 'n' => "Prueba {$clave}",
                 'e' => "exp-{$clave}-{$s}@snies.local", 'p' => 'x', 'a' => $activo]
            );
            $this->ids[$clave] = $id;
            $this->pdo->prepare('INSERT INTO usuario_rol (user_id, rol_id) VALUES (:u, :r)')->execute(['u' => $id, 'r' => $rolId]);
            $this->creados[] = ['usuario_rol', 'user_id', $id];
            $this->creados[] = ['actividad_log', 'user_id', $id];
        }

        $participante = fn (?int $institucionId, string $documento, string $nombre, string $apellido) => $this->insertar(
            'participantes',
            'INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido)
             VALUES (:i, :p, :d, :n, :a)',
            ['i' => $institucionId, 'p' => 'P' . $documento, 'd' => $documento, 'n' => $nombre, 'a' => $apellido]
        );
        $participante(null, '0' . $this->doc('GLOBAL'), '=HYPERLINK("x")', '+57');
        $participante($this->ids['inst_a'], $this->doc('A'), 'ANA', 'PEREZ');
        $participante($this->ids['inst_b'], $this->doc('B'), 'BETO', 'GOMEZ');
    }

    private function insertar(string $tabla, string $sql, array $parametros): int
    {
        $this->pdo->prepare($sql)->execute($parametros);
        $id = (int) $this->pdo->lastInsertId();
        $this->creados[] = [$tabla, 'id', $id];

        return $id;
    }
}
