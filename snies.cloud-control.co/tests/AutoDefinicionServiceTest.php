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
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\ConsistencyValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\ParticipanteDatosValidator;
use Servicio\Prevalidacion\Validators\ParticipantesValidator;
use Servicio\Prevalidacion\Validators\PeriodoValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;

/**
 * Tarea "Completar la preparación de las 52 plantillas oficiales":
 * prueba `AutoDefinicionService` y `DefinicionesPorPlantilla::resolverParaPrevalidar()`
 * contra ARCHIVOS OFICIALES REALES ya presentes en `storage/templates/`
 * (nunca una estructura inventada) — "Admitidos", "Apoyos financieros,
 * académicos u otros", "Cupos proyectados y matrícula esperada" y
 * "Empresas de la IES", las cuatro con hojas y encabezados DISTINTOS
 * entre sí y de "Inscritos" (la única plantilla con definición curada).
 *
 *   C:\xampp\php\php.exe vendor/bin/phpunit --filter=AutoDefinicionServiceTest
 */
class AutoDefinicionServiceTest extends TestCase
{
    use LibroOficialTrait;

    private ?PDO $pdo = null;

    /** @var list<array{tabla:string,id:int|string,columnaId?:string}> */
    private array $creados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

    // INC-007 (D5): Excel oficial VIGENTE de cada plantilla, resuelto por el catálogo
    // (antes, nombres de archivo fijos que desaparecían al volver a publicar la plantilla).
    private string $admitidos = '';

    private string $cuposProyectados = '';

    private string $empresa = '';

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

        $this->admitidos = $this->archivoOficialVigente('admitidos');
        $this->cuposProyectados = $this->archivoOficialVigente('cupos proyectados');
        $this->empresa = $this->archivoOficialVigente('empresa');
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
                $this->pdo->prepare('DELETE FROM prevalidaciones WHERE carga_id = :id')->execute(['id' => $fila['id']]);
            }
        }

        foreach (array_reverse($this->creados) as $fila) {
            $columna = $fila['columnaId'] ?? 'id';
            $this->pdo->prepare("DELETE FROM {$fila['tabla']} WHERE {$columna} = :id")->execute(['id' => $fila['id']]);
        }
    }

    // ===================== AutoDefinicionService (directo, archivos reales) =====================

    /**
     * A/E: reconoce la estructura REAL de "Admitidos" (hoja ADMITIDO +
     * INFO, encabezados propios, nada que ver con la hoja INSCRITO de
     * Inscritos) y deriva la obligatoriedad real desde los comentarios.
     */
    public function test_genera_definicion_generica_real_de_admitidos(): void
    {
        $definicion = (new AutoDefinicionService())->generar(base_path($this->admitidos), 'Admitidos');

        self::assertNotNull($definicion);
        self::assertTrue($definicion['auto_generado']);

        $nombresHoja = array_column($definicion['sheets'], 'name');
        self::assertContains('ADMITIDO', $nombresHoja);
        self::assertContains('INFO', $nombresHoja);

        $hojaAdmitido = $definicion['sheets'][array_search('ADMITIDO', $nombresHoja, true)];
        self::assertFalse($hojaAdmitido['required'], 'Ninguna hoja auto-generada debe marcarse obligatoria: no se puede probar eso solo con el archivo.');

        $columnas = [];
        foreach ($hojaAdmitido['columns'] as $columna) {
            $columnas[$columna['name']] = $columna;
        }

        self::assertArrayHasKey('ID_TIPO_DOCUMENTO', $columnas);
        self::assertTrue($columnas['ID_TIPO_DOCUMENTO']['required']);
        self::assertTrue($columnas['NUM_DOCUMENTO']['required']);
        // Sprint 6.2: «Obligatorio para admitidos de IES públicas…» es condicional (clase B).
        self::assertFalse($columnas['TELEFONO_CONTACTO']['required']);
        self::assertSame('B', $columnas['TELEFONO_CONTACTO']['condicional_documental']);
        self::assertSame(['anio' => 2022, 'semestre' => 1], $columnas['ID_ESTRATO']['required_from']);
        self::assertSame(1, $columnas['ID_ESTRATO']['max_length'], 'La longitud se conserva.');
        self::assertFalse($columnas['AÑO']['required'], 'AÑO es opcional según su comentario real, igual que en Inscritos.');

        // INC-003-A: la referencia al maestro no se infiere; ADMITIDO figura en la declaración
        // aprobada (TransversalParticipantesDocumental) y solo su NUM_DOCUMENTO la recibe.
        self::assertSame('num_documento', $columnas['NUM_DOCUMENTO']['participante_ref']);
        self::assertArrayNotHasKey('participante_modo', $columnas['NUM_DOCUMENTO'], 'Modo obligatorio (sin marca «si_existe»).');

        foreach ($columnas as $columna) {
            self::assertSame('text', $columna['read_as'], 'Toda columna auto-generada debe leerse como texto para no inventar un tipo estricto.');
            self::assertArrayNotHasKey('allowed_values', $columna, 'No se debe inventar un catálogo.');
            if ($columna['name'] !== 'NUM_DOCUMENTO') {
                self::assertArrayNotHasKey('participante_ref', $columna, 'Solo el documento declarado referencia al maestro.');
            }
            self::assertArrayNotHasKey('periodo_ref', $columna, 'No se debe inventar una referencia al periodo.');
        }
    }

    /**
     * Hallazgo real de esta tarea: la redacción "Campo obligatario. ..."
     * (sin la palabra al inicio) de "Cupos proyectados" también se
     * reconoce como obligatoria tras la corrección de PlantillaMetadataReader.
     */
    public function test_genera_definicion_generica_real_de_cupos_proyectados_con_comentario_atipico(): void
    {
        $definicion = (new AutoDefinicionService())->generar(base_path($this->cuposProyectados), 'Cupos proyectados y matrícula esperada');

        self::assertNotNull($definicion);

        $nombresHoja = array_column($definicion['sheets'], 'name');
        $hoja = $definicion['sheets'][array_search('CUPOS_PROYECT_MATRIC_ESPERADA', $nombresHoja, true)];

        $columnas = [];
        foreach ($hoja['columns'] as $columna) {
            $columnas[$columna['name']] = $columna;
        }

        self::assertTrue($columnas['PRO_CONSECUTIVO']['required']);
        self::assertTrue($columnas['CUPOS_NUEVOS_PROYECTADOS']['required']);
        self::assertFalse($columnas['AÑO']['required']);
    }

    /** E: una estructura radicalmente distinta (2 columnas, nada de participantes/periodo) también se reconoce sin asumir nada de Inscritos. */
    public function test_genera_definicion_generica_real_de_empresa_con_estructura_minima(): void
    {
        $definicion = (new AutoDefinicionService())->generar(base_path($this->empresa), 'Empresas de la IES');

        self::assertNotNull($definicion);

        $nombresHoja = array_column($definicion['sheets'], 'name');
        $hoja = $definicion['sheets'][array_search('EMPRESA_IES', $nombresHoja, true)];
        $nombresColumna = array_column($hoja['columns'], 'name');

        self::assertSame(['NIT', 'NOMBRE_EMPRESA'], $nombresColumna);
    }

    public function test_archivo_inexistente_devuelve_null(): void
    {
        self::assertNull((new AutoDefinicionService())->generar(base_path('storage/templates/no-existe-' . bin2hex(random_bytes(4)) . '.xlsx'), 'X'));
    }

    public function test_archivo_corrupto_devuelve_null_sin_lanzar_excepcion(): void
    {
        // Bytes binarios aleatorios (ni ZIP/XLSX, ni interpretable como CSV
        // de texto, a diferencia de un simple string de prueba, que
        // PhpSpreadsheet sí llega a leer como una fila de encabezados CSV):
        // esto fuerza un fallo real de lectura.
        $ruta = storage_path('uploads') . '/phpunit_corrupto_' . uniqid() . '.xlsx';
        file_put_contents($ruta, random_bytes(256));
        $this->archivosCreados[] = $ruta;

        self::assertNull((new AutoDefinicionService())->generar($ruta, 'X'));
    }

    // ===================== DefinicionesPorPlantilla::resolverParaPrevalidar() =====================

    public function test_resolver_prioriza_definicion_curada_cuando_existe(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('inscritos', 'Inscritos', null);

        self::assertSame('curada', $resolucion['origen']);
        self::assertArrayNotHasKey('auto_generado', $resolucion['definicion']);
    }

    public function test_resolver_deriva_definicion_auto_cuando_no_hay_curada_pero_hay_archivo_real(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('admitidos-no-curada-en-prueba', 'Admitidos', $this->admitidos);

        self::assertSame('auto', $resolucion['origen']);
        self::assertTrue($resolucion['definicion']['auto_generado']);
    }

    public function test_resolver_devuelve_ninguna_sin_definicion_curada_ni_archivo(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('plantilla-sin-nada-en-prueba', 'Sin Nada', null);

        self::assertSame('ninguna', $resolucion['origen']);
        self::assertNull($resolucion['definicion']);
    }

    /**
     * Sprint "Corrección de configuración transversal y definiciones de
     * plantillas" — 'inscritos' y 'relacion' deben resolver cada uno su
     * propia definición real, sin ninguna asociación cruzada: 'inscritos'
     * -> 6 columnas de "Actualizar documento inscritos" (hoja
     * ACTUALIZAR_DOCUMENTO_INSCRITO), 'relacion' -> 9 columnas de
     * "Inscritos - relación de inscritos" (hoja INSCRITO).
     */
    public function test_slug_inscritos_resuelve_la_definicion_de_actualizar_documento_inscritos(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('inscritos', 'Actualizar documento inscritos', null);

        self::assertSame('curada', $resolucion['origen']);
        self::assertSame('ACTUALIZAR_DOCUMENTO_INSCRITO', $resolucion['definicion']['sheets'][0]['name']);
        self::assertCount(6, $resolucion['definicion']['sheets'][0]['columns']);
    }

    public function test_slug_relacion_resuelve_la_definicion_de_inscritos_relacion_de_inscritos(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('relacion', 'Inscritos - relación de inscritos', null);

        self::assertSame('curada', $resolucion['origen']);
        self::assertSame('INSCRITO', $resolucion['definicion']['sheets'][0]['name']);
        self::assertCount(9, $resolucion['definicion']['sheets'][0]['columns']);
    }

    /** No debe existir ninguna asociación cruzada: las columnas de cada slug deben ser las suyas, no las del otro. */
    public function test_inscritos_y_relacion_no_tienen_asociacion_cruzada(): void
    {
        $inscritos = DefinicionesPorPlantilla::resolverParaPrevalidar('inscritos', 'Actualizar documento inscritos', null)['definicion'];
        $relacion = DefinicionesPorPlantilla::resolverParaPrevalidar('relacion', 'Inscritos - relación de inscritos', null)['definicion'];

        $columnasInscritos = array_map(static fn (array $c) => $c['name'], $inscritos['sheets'][0]['columns']);
        $columnasRelacion = array_map(static fn (array $c) => $c['name'], $relacion['sheets'][0]['columns']);

        self::assertContains('NUM_DOCUMENTO_NUEVO', $columnasInscritos);
        self::assertNotContains('NUM_DOCUMENTO_NUEVO', $columnasRelacion);
        self::assertContains('PRIMER_APELLIDO', $columnasRelacion);
        self::assertNotContains('PRIMER_APELLIDO', $columnasInscritos);
    }

    /**
     * 'relacion' está en la lista de exclusión aprobada: aunque su
     * definición real declara `participante_ref`/`comparar_con_participante`
     * (se conservan por fidelidad histórica, ver docblock de
     * `RelacionInscritosTemplate`), el saneador central debe neutralizarlas
     * antes de que `resolverParaPrevalidar()` las devuelva.
     */
    public function test_relacion_no_activa_la_validacion_transversal_tras_resolver(): void
    {
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar('relacion', 'Inscritos - relación de inscritos', null);

        foreach ($resolucion['definicion']['sheets'][0]['columns'] as $columna) {
            self::assertArrayNotHasKey('participante_ref', $columna);
            self::assertArrayNotHasKey('comparar_con_participante', $columna);
        }
    }

    // ===================== Sprint "Corrección de estado visual de validación transversal" =====================

    /** Caso 1 del encargo: 'inscritos' (definición curada nueva, 6 columnas) aparece sin validación transversal activa. */
    public function test_inscritos_no_tiene_validacion_transversal_activa(): void
    {
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('inscritos'));
    }

    /** Caso 2: 'relacion' (declara los 3 campos en su código, pero está excluida) aparece sin validación transversal activa. */
    public function test_relacion_no_tiene_validacion_transversal_activa(): void
    {
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('relacion'));
    }

    /** Caso 3: las 6 exclusiones aprobadas aparecen sin validación transversal activa. */
    public function test_las_seis_exclusiones_no_tienen_validacion_transversal_activa(): void
    {
        foreach ([
            'relacion',
            'programa',
            'complementaria',
            'convenios int',
            'derechos pecuniarios hasta 2017',
            'valor matrícula por programa hasta 2017',
        ] as $slug) {
            self::assertFalse(
                DefinicionesPorPlantilla::tieneValidacionTransversalActiva($slug),
                "El slug '$slug' no debería tener la validación transversal activa."
            );
        }
    }

    /** Caso 4: una definición AUTOMÁTICA real (sin configuración transversal, porque AutoDefinicionService nunca la asigna) aparece sin validación transversal activa. */
    public function test_definicion_automatica_real_no_tiene_validacion_transversal_activa(): void
    {
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('admitidos-no-curada-en-prueba'));
    }

    /** Un slug sin ninguna entrada (ni curada ni real) nunca debe considerarse activo. */
    public function test_slug_desconocido_no_tiene_validacion_transversal_activa(): void
    {
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva('plantilla-sin-nada-en-prueba'));
        self::assertFalse(DefinicionesPorPlantilla::tieneValidacionTransversalActiva(null));
    }

    // ===================== Motor completo con la definición auto-generada (archivo real) =====================

    /**
     * B/C/D: con la definición auto-generada real de "Admitidos", el
     * motor SÍ ejecuta estructura/completitud/formato (detecta un campo
     * obligatorio real vacío y no marca un opcional vacío como error),
     * y NO ejecuta la regla de periodo porque la definición auto-generada
     * no la declara. INC-003-A: la validación transversal de Participantes
     * SÍ se ejecuta (ADMITIDO está en la declaración aprobada): el documento
     * registrado pasa y el que no está en el maestro se reporta.
     */
    public function test_motor_ejecuta_reglas_generales_reales_y_omite_las_transversales_no_configuradas(): void
    {
        $definicion = (new AutoDefinicionService())->generar(base_path($this->admitidos), 'Admitidos');
        self::assertNotNull($definicion);

        // Fila 1: válida (todos los campos obligatorios reales presentes).
        // Fila 2: PRO_CONSECUTIVO (obligatorio real) vacío; AÑO (opcional real) también vacío;
        // ID_MUNICIPIO vacío: condicional entre los Sprints 6.2 y 6.5; obligatorio desde el 6.6 (D-6.6-1).
        $datosCrudos = [
            'ADMITIDO' => [
                'headers' => ['AÑO', 'SEMESTRE', 'ID_TIPO_DOCUMENTO', 'NUM_DOCUMENTO', 'PRO_CONSECUTIVO', 'ID_MUNICIPIO', 'TELEFONO_CONTACTO', 'EMAIL_PERSONAL', 'FECHA_NACIMIENTO', 'ID_ESTRATO', 'ID_BENEFICIARIO_LEY_VETERANOS'],
                'rows' => [
                    [2024, 1, 'CC', '1000000001', 123456, 8001, '3000000000', 'a@b.com', '01/01/2000', 2, 1],
                    [null, 1, 'CC', '1000000002', null, null, '3000000000', 'a@b.com', '01/01/2000', 2, 1],
                ],
            ],
        ];

        $datos = (new ExcelToDataAdapter())->adapt($datosCrudos, $definicion);

        $motor = (new PrevalidationEngine())
            ->addValidator(new StructureValidator())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator())
            ->addValidator(new ConsistencyValidator())
            ->addValidator(new ParticipantesValidator())
            ->addValidator(new ParticipanteDatosValidator())
            ->addValidator(new PeriodoValidator(2024, 1));

        $this->sembrarCentinela();
        $this->insertarParticipante('1000000001', 'PRUEBA', 'PRUEBA');

        try {
            $resultado = $motor->validate($datos, $definicion);
        } finally {
            $this->limpiarMaestroDePrueba();
        }

        $codigos = array_map(static fn ($e) => $e->code . ':' . $e->column, $resultado->errors());
        $participantes = array_values(array_filter($resultado->errors(), static fn ($e) => $e->category === 'participante'));
        self::assertCount(1, $participantes, 'Solo el documento que no está en el maestro.');
        self::assertSame(['PARTICIPANTE_NO_ENCONTRADO', 3, '1000000002'], [$participantes[0]->code, $participantes[0]->row, $participantes[0]->value]);

        self::assertContains('COMPLETENESS_REQUIRED_EMPTY:PRO_CONSECUTIVO', $codigos, 'El campo obligatorio real vacío debe reportarse.');
        // Sprint 6.6 (D-6.6-1): la nota de 1327 ID_MUNICIPIO dice «Obligatario» sin condición.
        self::assertContains('COMPLETENESS_REQUIRED_EMPTY:ID_MUNICIPIO', $codigos, 'Obligatoriedad recuperada (D-6.6-1).');

        foreach ($codigos as $codigo) {
            self::assertStringNotContainsString('AÑO', $codigo, 'AÑO es opcional: no debe reportarse vacío como error.');
        }

        foreach ($resultado->errors() as $error) {
            self::assertNotSame('periodo', $error->category, 'No debe ejecutarse ninguna regla de periodo: no está configurada.');
        }
    }

    // ===================== Frontera HTTP real (subproceso, archivo oficial real) =====================

    /**
     * A/B: flujo HTTP completo (`PrevalidacionController::ejecutar()`)
     * sobre una carga real sin definición curada, cuya versión de
     * plantilla usa el archivo oficial real de "Admitidos" como
     * referencia — antes de esta tarea, esto se bloqueaba con 422 "Sin
     * definición". Ahora debe completar la prevalidación general.
     */
    public function test_subproceso_ejecuta_prevalidacion_general_sobre_plantilla_sin_definicion_curada(): void
    {
        $sufijo = bin2hex(random_bytes(3));

        $institucionId = (int) $this->columnaUnica('SELECT id FROM instituciones LIMIT 1');
        $dependenciaId = (int) $this->columnaUnica('SELECT id FROM dependencias LIMIT 1');
        // Sprint 3D: periodo DETERMINISTA (el activo más antiguo; antes `LIMIT 1`
        // sin orden) y, más abajo, el archivo se escribe con el AÑO/SEMESTRE de
        // ESE periodo: desde el Sprint 3B toda plantilla con AÑO/SEMESTRE se
        // compara contra el periodo de la carga, y un año fijo 2024 ya no es
        // un dato correcto para una carga de otro periodo.
        $periodo = $this->pdo
            ->query('SELECT id, anio, semestre FROM periodos WHERE activo = 1 ORDER BY anio, semestre, id LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        $periodoId = $periodo === false ? 0 : (int) $periodo['id'];

        if ($institucionId === 0 || $dependenciaId === 0 || $periodoId === 0) {
            self::markTestSkipped('Requiere catálogos base ya sembrados (instituciones/dependencias/periodos).');
        }

        $moduloId = $this->crear('modulos',
            'INSERT INTO modulos (nombre, slug, activo) VALUES (:nombre, :slug, 1)',
            ['nombre' => "Modulo AutoDefinicion Prueba $sufijo", 'slug' => "modulo-autodefinicion-prueba-$sufijo"]
        );

        $plantillaId = $this->crear('plantillas',
            'INSERT INTO plantillas (modulo_id, nombre, slug, activa) VALUES (:modulo_id, :nombre, :slug, 1)',
            [
                'modulo_id' => $moduloId,
                // INC-001: el nombre debe ser el que declara la hoja INFO del
                // archivo oficial reutilizado (el módulo es nuevo: no colisiona).
                'nombre' => 'Admitidos',
                // Slug deliberadamente DISTINTO de 'admitidos' real: no debe
                // existir en DefinicionesPorPlantilla::MAPA, para forzar la
                // ruta de auto-generación (no la curada).
                'slug' => "admitidos-prueba-$sufijo",
            ]
        );

        // La versión de ESTA plantilla de prueba reutiliza, solo para
        // LECTURA, la ruta del archivo oficial real de "Admitidos" ya
        // presente en storage/templates/ (nunca se modifica ni se borra).
        $plantillaVersionId = $this->crear('plantilla_versiones',
            "INSERT INTO plantilla_versiones (plantilla_id, version, nombre_archivo_original, archivo_path, activa)
             VALUES (:plantilla_id, '1.0', 'Admitidos.xlsx', :archivo_path, 1)",
            ['plantilla_id' => $plantillaId, 'archivo_path' => $this->admitidos]
        );

        $rutaDatos = $this->generarXlsxAdmitidosValido($sufijo);

        // AÑO (A2) y SEMESTRE (B2) del mismo periodo de la carga; el resto del
        // archivo válido no cambia.
        $libro = \PhpOffice\PhpSpreadsheet\IOFactory::load($rutaDatos);
        $libro->getSheetByName('ADMITIDO')->setCellValue('A2', (int) $periodo['anio'])->setCellValue('B2', (int) $periodo['semestre']);

        // INC-001: un archivo válido conserva la hoja INFO oficial.
        $oficial = \PhpOffice\PhpSpreadsheet\IOFactory::load(base_path($this->admitidos));
        $libro->createSheet()->setTitle('INFO')->fromArray($oficial->getSheetByName('INFO')->toArray(null, true, true, false));
        (new Xlsx($libro))->save($rutaDatos);

        $cargaId = $this->crearCarga($plantillaVersionId, $periodoId, $institucionId, $dependenciaId, $rutaDatos);

        // INC-003-A: el documento del archivo está en el maestro (participante global de prueba).
        try {
            $this->sembrarMaestroDesdeArchivo($rutaDatos);
            $resultado = $this->ejecutarEnSubproceso($cargaId, $this->idUsuarioAdmin());
        } finally {
            $this->limpiarMaestroDePrueba();
        }
        self::assertSame(0, $resultado['codigo'], 'El subproceso debió terminar sin errores: ' . $resultado['salida']);

        $prevalidacion = $this->pdo->prepare('SELECT estado, total_errores FROM prevalidaciones WHERE carga_id = :id ORDER BY id DESC LIMIT 1');
        $prevalidacion->execute(['id' => $cargaId]);
        $fila = $prevalidacion->fetch();

        self::assertNotFalse($fila, 'Debió crearse un registro de prevalidación (no quedó bloqueada con "sin definición").');
        self::assertSame('COMPLETADA', $fila['estado']);
        self::assertSame(0, (int) $fila['total_errores'], 'El archivo de prueba, completo, no debe reportar errores con las reglas generales.');
    }

    // ===================== Helpers =====================

    private function generarXlsxAdmitidosValido(string $sufijo): string
    {
        $spreadsheet = new Spreadsheet();
        $hoja = $spreadsheet->getActiveSheet();
        $hoja->setTitle('ADMITIDO');
        $encabezados = ['AÑO', 'SEMESTRE', 'ID_TIPO_DOCUMENTO', 'NUM_DOCUMENTO', 'PRO_CONSECUTIVO', 'ID_MUNICIPIO', 'TELEFONO_CONTACTO', 'EMAIL_PERSONAL', 'FECHA_NACIMIENTO', 'ID_ESTRATO', 'ID_BENEFICIARIO_LEY_VETERANOS'];
        $hoja->fromArray($encabezados, null, 'A1');
        $hoja->fromArray(
            [2024, 1, 'CC', "1$sufijo", 123456, 8001, '3000000000', 'prueba@example.com', '01/01/2000', 2, 1],
            null,
            'A2'
        );

        $ruta = storage_path('uploads') . '/phpunit_admitidos_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($ruta);
        $this->archivosCreados[] = $ruta;

        return $ruta;
    }

    private function crearCarga(int $plantillaVersionId, int $periodoId, int $institucionId, int $dependenciaId, string $rutaArchivo): int
    {
        $estadoId = $this->columnaUnica("SELECT id FROM estados WHERE nombre = 'Pendiente'");

        if ($estadoId === null) {
            self::markTestSkipped("Requiere el estado 'Pendiente' ya sembrado.");
        }

        return $this->crear('cargas',
            'INSERT INTO cargas
                (plantilla_version_id, periodo_id, user_id, institucion_id, dependencia_id,
                 estado_id, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash)
             VALUES
                (:plantilla_version_id, :periodo_id, :user_id, :institucion_id, :dependencia_id,
                 :estado_id, :nombre, :archivo_path, :mime_type, :tamano_bytes, :hash)',
            [
                'plantilla_version_id' => $plantillaVersionId,
                'periodo_id' => $periodoId,
                'user_id' => $this->idUsuarioAdmin(),
                'institucion_id' => $institucionId,
                'dependencia_id' => $dependenciaId,
                'estado_id' => $estadoId,
                'nombre' => 'admitidos-prueba.xlsx',
                'archivo_path' => $this->rutaRelativa($rutaArchivo),
                'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'tamano_bytes' => (int) filesize($rutaArchivo),
                'hash' => hash_file('sha256', $rutaArchivo),
            ]
        );
    }

    /** Ver ParticipanteIncorporacionFlujoTest::ejecutarEnSubproceso() — mismo patrón exacto. */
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

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaScript) . ' 2>&1', $lineas, $codigo);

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
