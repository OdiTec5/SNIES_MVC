<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PDO;
use PHPUnit\Framework\TestCase;
use Servicio\DocumentoAyudaService;

/**
 * Sprint "Tablas de referencia, administración de documentos y reinicio
 * visual del progreso", Fases 2 y 3.
 *
 * `crearTablaReferencia()`/`reemplazarArchivoTablaReferencia()`/
 * `guardar()` exigen `is_uploaded_file()` internamente (vía
 * `FileStorageService::store()`), que solo es verdadero en una petición
 * HTTP real — misma limitación ya documentada en
 * `ManualAdminControllerTest` (ver su docblock) — así que esos dos
 * caminos se verificaron con peticiones HTTP reales (curl) contra el
 * servidor local en ejecución, según el informe de esta fase. Esta clase
 * cubre lo que SÍ es determinista desde PHPUnit: las filas se insertan
 * directamente (no a través del flujo de carga) para probar
 * renombrar/eliminar/listar sin depender de un archivo subido real.
 *
 * Las filas de prueba usan `tipo = 'tabla_referencia'`, el mismo tipo
 * nuevo de este sprint: a diferencia de los 5 tipos singleton (2 manuales
 * + 3 Resoluciones, cada uno con una fila real ya cargada por el
 * administrador real de este entorno), nunca hay riesgo de interferir
 * con datos reales porque este tipo admite varias filas por diseño y
 * ningún administrador real lo ha usado todavía.
 */
class DocumentoAyudaServiceTablaReferenciaTest extends TestCase
{
    private ?PDO $pdo = null;

    /** @var list<int> */
    private array $idsCreados = [];

    /** @var list<string> */
    private array $archivosCreados = [];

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
        foreach ($this->archivosCreados as $ruta) {
            @unlink($ruta);
        }

        if ($this->pdo === null) {
            return;
        }

        foreach ($this->idsCreados as $id) {
            $this->pdo->prepare('DELETE FROM documentos_ayuda WHERE id = :id')->execute(['id' => $id]);
        }

        $this->pdo->prepare(
            "DELETE FROM actividad_log WHERE accion IN ('tabla_referencia_renombrada', 'tabla_referencia_eliminada')"
        )->execute();
    }

    // ===================== listar/obtener =====================

    public function test_listar_solo_incluye_filas_activas_del_tipo_tabla_referencia(): void
    {
        $idActiva = $this->insertarFilaDirecta('Tabla activa de prueba', activo: 1);
        $idInactiva = $this->insertarFilaDirecta('Tabla inactiva de prueba', activo: 0);

        $servicio = new DocumentoAyudaService();
        $titulos = array_column($servicio->listarTablasReferencia(), 'titulo');

        self::assertContains('Tabla activa de prueba', $titulos);
        self::assertNotContains('Tabla inactiva de prueba', $titulos);

        unset($idInactiva); // solo documenta la intención, no requiere más aserciones.
    }

    public function test_obtener_tabla_referencia_por_id_inexistente_devuelve_null(): void
    {
        self::assertNull((new DocumentoAyudaService())->obtenerTablaReferencia(PHP_INT_MAX));
    }

    // ===================== renombrar =====================

    public function test_renombrar_actualiza_solo_el_titulo(): void
    {
        $id = $this->insertarFilaDirecta('Nombre original', activo: 1);
        $servicio = new DocumentoAyudaService();

        $antes = $servicio->obtenerTablaReferencia($id);
        $servicio->renombrarTablaReferencia($id, 'Nombre actualizado', 1);
        $despues = $servicio->obtenerTablaReferencia($id);

        self::assertSame('Nombre actualizado', $despues['titulo']);
        self::assertSame($antes['archivo_path'], $despues['archivo_path'], 'Renombrar nunca debe tocar el archivo.');
        self::assertSame($antes['hash'], $despues['hash']);
    }

    public function test_renombrar_recorta_espacios_y_longitud_maxima(): void
    {
        $id = $this->insertarFilaDirecta('Original', activo: 1);
        $servicio = new DocumentoAyudaService();

        $servicio->renombrarTablaReferencia($id, '   Con espacios   ', 1);
        self::assertSame('Con espacios', $servicio->obtenerTablaReferencia($id)['titulo']);

        $servicio->renombrarTablaReferencia($id, str_repeat('A', 250), 1);
        self::assertSame(200, mb_strlen((string) $servicio->obtenerTablaReferencia($id)['titulo']));
    }

    public function test_renombrar_con_nombre_vacio_lanza_excepcion_y_no_modifica_nada(): void
    {
        $id = $this->insertarFilaDirecta('Nombre que debe conservarse', activo: 1);
        $servicio = new DocumentoAyudaService();

        try {
            $servicio->renombrarTablaReferencia($id, '   ', 1);
            self::fail('Debió lanzar RuntimeException.');
        } catch (\RuntimeException) {
            // esperado
        }

        self::assertSame('Nombre que debe conservarse', $servicio->obtenerTablaReferencia($id)['titulo']);
    }

    public function test_renombrar_id_inexistente_lanza_excepcion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DocumentoAyudaService())->renombrarTablaReferencia(PHP_INT_MAX, 'Cualquiera', 1);
    }

    public function test_renombrar_registra_quien_lo_hizo(): void
    {
        $userId = $this->idUsuarioReal();
        $id = $this->insertarFilaDirecta('Original', activo: 1);
        (new DocumentoAyudaService())->renombrarTablaReferencia($id, 'Renombrada', $userId);

        $fila = $this->pdo->prepare(
            "SELECT user_id FROM actividad_log WHERE accion = 'tabla_referencia_renombrada' AND subject_id = :id ORDER BY id DESC LIMIT 1"
        );
        $fila->execute(['id' => $id]);

        self::assertSame($userId, (int) $fila->fetchColumn());
    }

    // ===================== eliminar =====================

    public function test_eliminar_desactiva_la_fila_y_borra_el_archivo_fisico(): void
    {
        $rutaArchivo = storage_path('tablas_referencia') . '/phpunit_eliminar_' . uniqid() . '.xlsx';

        if (!is_dir(dirname($rutaArchivo))) {
            mkdir(dirname($rutaArchivo), 0755, true);
        }

        file_put_contents($rutaArchivo, 'contenido de prueba, no es un xlsx real pero sirve para probar el borrado físico');
        $this->archivosCreados[] = $rutaArchivo;

        $id = $this->insertarFilaDirecta('Para eliminar', activo: 1, archivoPath: $this->rutaRelativa($rutaArchivo));

        self::assertFileExists($rutaArchivo);

        (new DocumentoAyudaService())->eliminarTablaReferencia($id, $this->idUsuarioReal());

        self::assertFileDoesNotExist($rutaArchivo, 'El archivo físico debe eliminarse: nadie más debe poder descargarlo.');

        $fila = $this->pdo->prepare('SELECT activo FROM documentos_ayuda WHERE id = :id');
        $fila->execute(['id' => $id]);
        self::assertSame(0, (int) $fila->fetchColumn(), 'La fila se conserva desactivada, no se borra, para trazabilidad.');

        self::assertNull((new DocumentoAyudaService())->obtenerTablaReferencia($id), 'Una vez desactivada, no debe aparecer como disponible.');
    }

    public function test_eliminar_id_inexistente_lanza_excepcion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DocumentoAyudaService())->eliminarTablaReferencia(PHP_INT_MAX, 1);
    }

    // ===================== Nombre editable (Resoluciones) — solo guardas, sin tocar filas reales =====================

    public function test_solo_las_tres_resoluciones_son_nombre_editable(): void
    {
        self::assertTrue(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_RESOLUCION_1));
        self::assertTrue(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_RESOLUCION_2));
        self::assertTrue(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_RESOLUCION_3));
        self::assertFalse(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_VALIDACION));
        self::assertFalse(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_CONCEPTOS));
        self::assertFalse(DocumentoAyudaService::esNombreEditable(DocumentoAyudaService::TIPO_TABLA_REFERENCIA));
    }

    /** No necesita ninguna fila real: el tipo se rechaza antes de tocar la base de datos. */
    public function test_actualizar_titulo_de_un_tipo_no_editable_lanza_excepcion_sin_tocar_nada(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DocumentoAyudaService())->actualizarTitulo(DocumentoAyudaService::TIPO_VALIDACION, 'Nuevo nombre', 1);
    }

    /**
     * El nombre vacío se rechaza ANTES de consultar si existe una fila —
     * por eso esta prueba es segura incluso para un tipo real con una
     * fila real ya cargada por el administrador: nunca llega a tocarla.
     */
    public function test_actualizar_titulo_vacio_lanza_excepcion_antes_de_tocar_la_fila_real(): void
    {
        $this->expectException(\RuntimeException::class);
        (new DocumentoAyudaService())->actualizarTitulo(DocumentoAyudaService::TIPO_RESOLUCION_1, '   ', 1);
    }

    public function test_nombre_visible_de_un_tipo_sin_registro_usa_la_etiqueta_por_defecto(): void
    {
        // Tipo deliberadamente inexistente: obtener() nunca encuentra una
        // fila (no es uno de los TIPOS_VALIDOS), así que nombreVisible()
        // debe caer a su propio valor como fallback — sin tocar ninguna
        // fila real.
        self::assertSame('tipo-sin-registro-de-prueba', (new DocumentoAyudaService())->nombreVisible('tipo-sin-registro-de-prueba'));
    }

    // ===================== Helpers =====================

    private function insertarFilaDirecta(string $titulo, int $activo, ?string $archivoPath = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO documentos_ayuda (titulo, tipo, nombre_archivo_original, archivo_path, activo, fecha_publicacion)
             VALUES (:titulo, :tipo, :nombre, :archivo_path, :activo, CURDATE())'
        )->execute([
            'titulo' => $titulo,
            'tipo' => DocumentoAyudaService::TIPO_TABLA_REFERENCIA,
            'nombre' => 'prueba.xlsx',
            'archivo_path' => $archivoPath,
            'activo' => $activo,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->idsCreados[] = $id;

        return $id;
    }

    private function idUsuarioReal(): int
    {
        $id = $this->pdo->query("SELECT id FROM users WHERE email = 'admin@snies.local'")->fetchColumn();

        if ($id === false) {
            self::markTestSkipped('Requiere el usuario admin@snies.local ya sembrado.');
        }

        return (int) $id;
    }

    private function rutaRelativa(string $rutaAbsoluta): string
    {
        return trim(str_replace('\\', '/', str_replace(base_path(), '', $rutaAbsoluta)), '/');
    }
}
