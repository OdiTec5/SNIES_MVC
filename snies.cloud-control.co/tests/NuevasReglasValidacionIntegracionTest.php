<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\AutoDefinicionService;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;

/**
 * Sprint "Nuevas reglas de validación para Investigación, Internacionalización,
 * Extensión y Bienestar": prueba de integración real, no solo unitaria —
 * ver el cierre explícito del encargo ("una regla no está terminada solo
 * porque exista su clase o su prueba unitaria; debe demostrarse integrada
 * en el flujo real carga → prevalidación").
 *
 * Usa la VERSIÓN REAL YA EXISTENTE de la plantilla oficial "proyectos de
 * investigación" (su Excel oficial vigente, resuelto por el catálogo; INC-007
 * D5: antes la fila 3216 y un nombre de archivo fijo) solo como REFERENCIA
 * DE LECTURA — nunca se modifica ni se borra. Lo único que esta
 * prueba crea (y borra en tearDown) es una fila desechable en `cargas` y su
 * `prevalidaciones`/`prevalidacion_detalles` asociada, con un archivo de
 * prueba propio que reproduce la estructura real de esa plantilla con 3
 * problemas deliberados, uno por cada regla nueva.
 */
class NuevasReglasValidacionIntegracionTest extends TestCase
{
    use TablaReferenciaDePruebaTrait;
    use LibroOficialTrait;

    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    private int $proyectosVersionId = 0;

    private const PROYECTOS_INVESTIGACION_SLUG = 'proyectos de investigación';

    private string $proyectosArchivo = '';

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

        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        // INC-007 (D5): versión propia y desechable de la plantilla real, con su
        // Excel oficial VIGENTE (antes, la fila 3216 de la base de pruebas, cuyo
        // archivo ya no existe). Se borra en tearDown.
        $plantillaId = $this->columnaUnica("SELECT id FROM plantillas WHERE slug = '" . self::PROYECTOS_INVESTIGACION_SLUG . "'");
        if ($plantillaId === null) {
            self::fail('La plantilla real "proyectos de investigación" no existe en la base de pruebas.');
        }
        $this->proyectosArchivo = $this->archivoOficialVigente(self::PROYECTOS_INVESTIGACION_SLUG);
        $this->proyectosVersionId = $this->crear('plantilla_versiones',
            'INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, hash, activa) VALUES (?, ?, ?, ?, ?, 0)',
            [$plantillaId, 'phpunit-' . bin2hex(random_bytes(4)), 'Proyectos de investigación.xlsx', $this->proyectosArchivo, hash_file('sha256', base_path($this->proyectosArchivo))]
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->archivosCreados as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach ($this->creados as $fila) {
            if ($fila['tabla'] === 'cargas') {
                $this->pdo->prepare('DELETE FROM prevalidacion_detalles WHERE prevalidacion_id IN (SELECT id FROM prevalidaciones WHERE carga_id = :id)')->execute(['id' => $fila['id']]);
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = :id')->execute(['id' => $fila['id']]);
            }
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== Regla 1 + Regla 3: derivación real (sin DB, sin HTTP) =====================

    /**
     * Prueba directa de `resolverParaPrevalidar()` — la misma función que
     * llama `PrevalidacionController::ejecutar()` — con el slug y el
     * archivo REALES: confirma que la Regla 1 (CodigosUnicosPorPlantilla)
     * y la Regla 3 (max_length desde comentarios) quedan activas sobre la
     * definición efectiva, no solo sobre un caso construido a mano.
     */
    public function test_la_definicion_real_de_proyectos_de_investigacion_activa_las_reglas_1_y_3(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar(
            self::PROYECTOS_INVESTIGACION_SLUG,
            'Proyectos de investigación',
            $this->proyectosArchivo
        );

        self::assertSame('auto', $resolucion['origen'], 'Esta plantilla no tiene definición curada: debe resolver por auto-generación.');

        $hojas = [];
        foreach ($resolucion['definicion']['sheets'] as $hoja) {
            $hojas[$hoja['name']] = $hoja;
        }

        $columnasPrincipal = [];
        foreach ($hojas['PROYECTOS_INVESTIGACION']['columns'] as $columna) {
            $columnasPrincipal[$columna['name']] = $columna;
        }

        self::assertTrue(
            $columnasPrincipal['CODIGO_PROYECTO']['unique_within_sheet'] ?? false,
            'Regla 1: CODIGO_PROYECTO debe ser único en la hoja principal.'
        );
        self::assertSame(40, $columnasPrincipal['CODIGO_PROYECTO']['max_length'] ?? null, 'Regla 3: longitud real del comentario oficial.');
        self::assertSame(400, $columnasPrincipal['NOMBRE_PROYECTO']['max_length'] ?? null);
        self::assertSame(5, $columnasPrincipal['DURACION_PROYECTO']['max_length'] ?? null);

        $columnasCentro = [];
        foreach ($hojas['PROY_INVEST_CENTRO']['columns'] as $columna) {
            $columnasCentro[$columna['name']] = $columna;
        }

        self::assertArrayNotHasKey(
            'unique_within_sheet',
            $columnasCentro['CODIGO_PROYECTO'],
            'Regla 1: en la hoja de relación, CODIGO_PROYECTO es una referencia repetible, nunca única.'
        );
    }

    public function test_sin_slug_la_definicion_auto_generada_nunca_declara_columnas_unicas(): void
    {
        $definicion = (new AutoDefinicionService())->generar(base_path($this->proyectosArchivo), 'Proyectos de investigación');

        foreach ($definicion['sheets'] as $hoja) {
            foreach ($hoja['columns'] as $columna) {
                self::assertArrayNotHasKey('unique_within_sheet', $columna, 'Sin el slug real, el solapamiento de Regla 1 nunca debe aplicarse por accidente.');
            }
        }
    }

    // ===================== Flujo HTTP real completo (subproceso) =====================

    /**
     * Sube un archivo de prueba con la ESTRUCTURA REAL de la hoja
     * principal "PROYECTOS_INVESTIGACION", con tres problemas deliberados
     * (uno por regla nueva), contra la versión REAL de la plantilla, y
     * ejecuta `PrevalidacionController::ejecutar()` igual que lo haría un
     * usuario real. Confirma que las 3 reglas nuevas, EN CONJUNTO con el
     * resto del motor ya existente, terminan como errores reales
     * persistidos — no solo como resultado de una llamada aislada.
     */
    public function test_subproceso_detecta_las_tres_reglas_nuevas_sobre_la_plantilla_real(): void
    {
        $sufijo = bin2hex(random_bytes(3));

        $institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($institucionId === 0 || $dependenciaId === 0 || $periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $rutaDatos = $this->generarXlsxConTresProblemas($sufijo);

        $cargaId = $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->proyectosVersionId,
                'periodo_id' => $periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'proyectos-investigacion-prueba.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaDatos),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaDatos),
                'hash' => hash_file('sha256', $rutaDatos),
            ]
        );

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores técnicos: ' . $resultado['salida']);

        $prevalidacion = $this->pdo->prepare('SELECT id, estado, total_errores FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $prevalidacion->execute(['id' => $cargaId]);
        $fila = $prevalidacion->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($fila, 'Debió crearse un registro de prevalidación real.');
        self::assertSame('COMPLETADA', $fila['estado']);
        self::assertGreaterThanOrEqual(3, (int) $fila['total_errores']);

        $estadoCarga = $this->pdo->prepare(
            'SELECT e.nombre FROM cargas c JOIN estados e ON e.id = c.estado_id WHERE c.id = :id'
        );
        $estadoCarga->execute(['id' => $cargaId]);
        self::assertSame('Con errores', $estadoCarga->fetchColumn());

        $detalles = $this->pdo->prepare('SELECT codigo, hoja, columna FROM prevalidacion_detalles WHERE prevalidacion_id = :id');
        $detalles->execute(['id' => $fila['id']]);
        $codigos = $detalles->fetchAll(PDO::FETCH_ASSOC);
        $soloCodigos = array_column($codigos, 'codigo');

        self::assertContains('DUPLICATE_UNIQUE_CODE', $soloCodigos, 'Regla 1: CODIGO_PROYECTO duplicado en la hoja principal real.');
        self::assertContains('STRUCTURE_UNEXPECTED_COLUMN', $soloCodigos, 'Regla 2: columna ajena a la plantilla oficial real.');
        self::assertContains('FORMAT_MAX_LENGTH', $soloCodigos, 'Regla 3: longitud derivada del comentario real (DURACION_PROYECTO, máx. 5).');

        foreach ($codigos as $detalle) {
            if ($detalle['codigo'] === 'STRUCTURE_UNEXPECTED_COLUMN') {
                self::assertSame('COLUMNA_NO_OFICIAL', $detalle['columna']);
            }
        }
    }

    /**
     * Sprint "Ajuste final — Detección de encabezados repetidos en filas
     * de datos": prueba de integración real (no solo unitaria) — sube un
     * archivo con la estructura real de "proyectos de investigación"
     * donde una fila de datos repite exactamente los encabezados
     * oficiales, contra la versión REAL de la plantilla, vía
     * `PrevalidacionController::ejecutar()` real.
     */
    public function test_subproceso_detecta_fila_de_encabezados_repetidos_sobre_la_plantilla_real(): void
    {
        $institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($institucionId === 0 || $dependenciaId === 0 || $periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $rutaDatos = $this->generarXlsxConFilaDeEncabezadosRepetidos();

        $cargaId = $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->proyectosVersionId,
                'periodo_id' => $periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'proyectos-investigacion-encabezados-repetidos.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaDatos),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaDatos),
                'hash' => hash_file('sha256', $rutaDatos),
            ]
        );

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores técnicos: ' . $resultado['salida']);

        $prevalidacion = $this->pdo->prepare('SELECT id, estado, total_errores FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $prevalidacion->execute(['id' => $cargaId]);
        $fila = $prevalidacion->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($fila);
        self::assertSame('COMPLETADA', $fila['estado']);

        $detalles = $this->pdo->prepare('SELECT codigo, hoja, fila FROM prevalidacion_detalles WHERE prevalidacion_id = :id');
        $detalles->execute(['id' => $fila['id']]);
        $filasDetalle = $detalles->fetchAll(PDO::FETCH_ASSOC);

        $deEstaRegla = array_values(array_filter($filasDetalle, static fn ($d) => $d['codigo'] === 'STRUCTURE_REPEATED_HEADER_ROW'));

        self::assertCount(1, $deEstaRegla, 'Debe reportarse exactamente un hallazgo de encabezados repetidos.');
        self::assertSame('PROYECTOS_INVESTIGACION', $deEstaRegla[0]['hoja']);
        self::assertSame(3, (int) $deEstaRegla[0]['fila'], 'La fila real con los encabezados repetidos es la 3 (la 2 es legítima).');
    }

    /**
     * Sprint de seguridad "...", Hallazgo 4: la misma prueba de integración
     * real anterior, pero con la fila de encabezados pegados en
     * mayúsculas/minúsculas DISTINTAS a las oficiales — prueba que la
     * detección sigue funcionando end-to-end (no solo a nivel de
     * validador aislado) cuando el usuario pega los encabezados con un
     * estilo de mayúsculas distinto al oficial.
     */
    public function test_subproceso_detecta_fila_de_encabezados_repetidos_con_mayusculas_distintas(): void
    {
        $institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        $periodoId = (int) $this->columnaUnica('SELECT id FROM periodos LIMIT 1');

        if ($institucionId === 0 || $dependenciaId === 0 || $periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        $rutaDatos = $this->generarXlsxConFilaDeEncabezadosRepetidosEnMinusculas();

        $cargaId = $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $this->proyectosVersionId,
                'periodo_id' => $periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'proyectos-investigacion-encabezados-repetidos-minusculas.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaDatos),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaDatos),
                'hash' => hash_file('sha256', $rutaDatos),
            ]
        );

        $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores técnicos: ' . $resultado['salida']);

        $prevalidacion = $this->pdo->prepare('SELECT id, estado FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $prevalidacion->execute(['id' => $cargaId]);
        $fila = $prevalidacion->fetch(PDO::FETCH_ASSOC);

        self::assertNotFalse($fila);
        self::assertSame('COMPLETADA', $fila['estado']);

        $detalles = $this->pdo->prepare('SELECT codigo, hoja, fila FROM prevalidacion_detalles WHERE prevalidacion_id = :id');
        $detalles->execute(['id' => $fila['id']]);
        $filasDetalle = $detalles->fetchAll(PDO::FETCH_ASSOC);

        $deEstaRegla = array_values(array_filter($filasDetalle, static fn ($d) => $d['codigo'] === 'STRUCTURE_REPEATED_HEADER_ROW'));

        self::assertCount(1, $deEstaRegla, 'Debe reportarse exactamente un hallazgo de encabezados repetidos, incluso con mayúsculas distintas a las oficiales.');
        self::assertSame('PROYECTOS_INVESTIGACION', $deEstaRegla[0]['hoja']);
        self::assertSame(3, (int) $deEstaRegla[0]['fila']);
    }

    // ===================== Helpers =====================

    /**
     * Reproduce la hoja principal real "PROYECTOS_INVESTIGACION" (mismos
     * 11 encabezados, en el mismo orden, auditados contra el archivo
     * oficial real) con tres filas:
     *   - Fila 2: válida.
     *   - Fila 3: CODIGO_PROYECTO duplicado de la fila 2 (Regla 1) y
     *     DURACION_PROYECTO de 6 dígitos ("123456"), que supera la
     *     longitud máxima real de esa columna (5, derivada de su
     *     comentario "Obligatario, numérico (5)." — Regla 3).
     * Y una 12ª columna "COLUMNA_NO_OFICIAL", ajena a la plantilla oficial
     * (Regla 2).
     */
    private function generarXlsxConTresProblemas(string $sufijo): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('PROYECTOS_INVESTIGACION');

        $encabezados = [
            'AÑO', 'SEMESTRE', 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO',
            'OBJETIVO_PROYECTO', 'RESUMEN_PROYECTO', 'RESULTADO_ESPERADO_PROYECTO',
            'FECHA_INICIO', 'ID_TIPO_PROY_INVESTIGACION', 'ID_OBJ_SOCIO_ECONOMICO',
            'COLUMNA_NO_OFICIAL',
        ];
        $hoja->fromArray($encabezados, null, 'A1');

        $hoja->fromArray(
            [2024, 1, "PI-$sufijo", 'Proyecto válido', '12', 'Objetivo', 'Resumen', 'Resultado esperado', '01/01/2024', '1', '1', 'dato ajeno'],
            null,
            'A2'
        );
        $hoja->fromArray(
            // Mismo CODIGO_PROYECTO que la fila 2 (Regla 1) + DURACION_PROYECTO con 6 dígitos (Regla 3).
            [2024, 1, "PI-$sufijo", 'Proyecto duplicado', '123456', 'Objetivo', 'Resumen', 'Resultado esperado', '02/01/2024', '1', '1', 'dato ajeno'],
            null,
            'A3'
        );

        $ruta = storage_path('uploads') . '/phpunit_proyectos_investigacion_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    /**
     * Reproduce la hoja principal real "PROYECTOS_INVESTIGACION" (mismos
     * 11 encabezados reales, sin la columna ajena de otras pruebas) con
     * una fila 2 legítima y una fila 3 que repite exactamente, columna
     * por columna, los encabezados oficiales.
     */
    private function generarXlsxConFilaDeEncabezadosRepetidos(): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('PROYECTOS_INVESTIGACION');

        $encabezados = [
            'AÑO', 'SEMESTRE', 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO',
            'OBJETIVO_PROYECTO', 'RESUMEN_PROYECTO', 'RESULTADO_ESPERADO_PROYECTO',
            'FECHA_INICIO', 'ID_TIPO_PROY_INVESTIGACION', 'ID_OBJ_SOCIO_ECONOMICO',
        ];
        $hoja->fromArray($encabezados, null, 'A1');

        $hoja->fromArray(
            [2024, 1, 'PI-LEGITIMO', 'Proyecto válido', '12', 'Objetivo', 'Resumen', 'Resultado esperado', '01/01/2024', '1', '1'],
            null,
            'A2'
        );
        // Fila 3: encabezados pegados por accidente dentro del área de registros.
        $hoja->fromArray($encabezados, null, 'A3');

        $ruta = storage_path('uploads') . '/phpunit_encabezados_repetidos_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    /**
     * Misma estructura real que `generarXlsxConFilaDeEncabezadosRepetidos()`,
     * pero la fila 3 pega los encabezados oficiales con mayúsculas/
     * minúsculas DISTINTAS a las reales (Hallazgo 4 del sprint de
     * seguridad), nunca con el texto exacto.
     */
    private function generarXlsxConFilaDeEncabezadosRepetidosEnMinusculas(): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('PROYECTOS_INVESTIGACION');

        $encabezados = [
            'AÑO', 'SEMESTRE', 'CODIGO_PROYECTO', 'NOMBRE_PROYECTO', 'DURACION_PROYECTO',
            'OBJETIVO_PROYECTO', 'RESUMEN_PROYECTO', 'RESULTADO_ESPERADO_PROYECTO',
            'FECHA_INICIO', 'ID_TIPO_PROY_INVESTIGACION', 'ID_OBJ_SOCIO_ECONOMICO',
        ];
        $hoja->fromArray($encabezados, null, 'A1');

        $hoja->fromArray(
            [2024, 1, 'PI-LEGITIMO', 'Proyecto válido', '12', 'Objetivo', 'Resumen', 'Resultado esperado', '01/01/2024', '1', '1'],
            null,
            'A2'
        );
        // Fila 3: encabezados pegados por accidente, con mayúsculas distintas a las oficiales.
        $hoja->fromArray(array_map('mb_strtolower', $encabezados), null, 'A3');

        $ruta = storage_path('uploads') . '/phpunit_encabezados_repetidos_minusculas_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    /** Mismo patrón que `AutoDefinicionServiceTest::ejecutarEnSubproceso()`. */
    private function ejecutarEnSubproceso(int $cargaId, int $userId): array
    {
        $token = 'subprocess-' . bin2hex(random_bytes(4));

        $script = '<?php' . "\n"
            . 'require ' . var_export(base_path('vendor/autoload.php'), true) . ';' . "\n"
            . '\Nucleo\Env::load(' . var_export(base_path('.env'), true) . ');' . "\n"
            . '$_SESSION["auth_user"] = ["id" => ' . $userId . ', "nombre" => "Subproceso de prueba", "email" => "subproceso@snies.local"];' . "\n"
            . '$_SESSION["_csrf_token"] = ' . var_export($token, true) . ';' . "\n"
            . '$_POST = ["_csrf_token" => ' . var_export($token, true) . '];' . "\n"
            . '(new \Controlador\PrevalidacionController())->ejecutar(' . var_export((string) $cargaId, true) . ');' . "\n";

        $rutaScript = storage_path('templates') . '/phpunit_subproceso_' . uniqid() . '.php';
        file_put_contents($rutaScript, $script);
        $this->archivosCreados[] = $rutaScript;

        // INC-004-A: la plantilla declara ID_CINE_CAMPO_DETALLADO; su tabla de referencia
        // debe estar registrada (de lo contrario la ejecución termina, con razón, en error técnico).
        try {
            $this->registrarTablaCine();
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);
        } finally {
            $this->eliminarTablasDePrueba();
        }

        return ['codigo' => $codigo, 'salida' => implode("\n", $lineas)];
    }

    private function idUsuarioAdmin(): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = :email');
        $stmt->execute(['email' => 'admin@snies.local']);
        $id = $stmt->fetchColumn();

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

    private function columnaUnica(string $sql): ?int
    {
        $valor = $this->pdo->query($sql)->fetchColumn();

        return $valor === false ? null : (int) $valor;
    }

    private function rutaRelativa(string $rutaAbsoluta): string
    {
        return trim(str_replace('\\', '/', str_replace(base_path(), '', $rutaAbsoluta)), '/');
    }
}
