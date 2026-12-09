<?php

declare(strict_types=1);

namespace Tests;

use Controlador\PrevalidacionController;
use Nucleo\Database;
use Nucleo\Env;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;

/**
 * INC-001 — apoyo común: catálogo real (solo lectura) emparejado con los
 * Excel oficiales locales, libros sintéticos en el directorio temporal y el
 * mismo recorrido que `PrevalidacionController::ejecutar()`.
 */
trait LibroOficialTrait
{
    use MaestroDePruebaTrait;

    /** @var list<string> */
    private array $temporales = [];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $catalogo = null;

    protected function borrarTemporales(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }
    }

    private function temporal(string $extension = 'xlsx'): string
    {
        return $this->temporales[] = sys_get_temp_dir() . '/snies_phpunit_inc001_' . uniqid('', true) . '.' . $extension;
    }

    /**
     * Plantillas activas con su Excel local, identificado por hash o por el
     * nombre oficial de INFO. Nunca por semejanza.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function catalogo(): array
    {
        if (self::$catalogo !== null) {
            return self::$catalogo;
        }

        Env::load(dirname(__DIR__) . '/.env');
        $locales = [];

        foreach (glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: [] as $ruta) {
            $identidad = EstructuraOficialDefinicion::identidad((new ExcelReader())->read($ruta));
            $locales[hash_file('sha256', $ruta)] = ['ruta' => 'storage/templates/' . basename($ruta), 'nombre' => $identidad['nombre'] ?? null];
        }

        self::$catalogo = [];
        $filas = Database::getConnection()->query(
            'SELECT p.id, p.nombre, p.slug, m.slug AS modulo, v.hash
             FROM plantillas p JOIN modulos m ON m.id = p.modulo_id
             LEFT JOIN plantilla_versiones v ON v.plantilla_id = p.id AND v.activa = 1
             WHERE p.activa = 1 ORDER BY p.id'
        )->fetchAll();

        foreach ($filas as $fila) {
            $porHash = $locales[$fila['hash']] ?? null;
            $nombre = preg_replace('/\s+/u', ' ', (string) $fila['nombre']);
            $porNombre = array_values(array_filter($locales, static fn (array $l) => $l['nombre'] === $nombre));
            self::$catalogo[(int) $fila['id']] = [
                'id' => (int) $fila['id'],
                'nombre' => $fila['nombre'],
                'slug' => $fila['slug'],
                'modulo' => $fila['modulo'],
                'archivo' => $porHash['ruta'] ?? (count($porNombre) === 1 ? $porNombre[0]['ruta'] : null),
                'por_hash' => $porHash !== null,
            ];
        }

        return self::$catalogo;
    }

    /**
     * INC-007 (D5): Excel oficial VIGENTE de una plantilla del catálogo, por
     * slug, con el mismo emparejamiento que `catalogo()` (huella o nombre de
     * INFO). Evita fijar nombres de archivo de `storage/templates/`, que
     * cambian cada vez que se vuelve a publicar una plantilla.
     */
    private function archivoOficialVigente(string $slug): string
    {
        foreach (self::catalogo() as $plantilla) {
            if ($plantilla['slug'] === $slug && $plantilla['archivo'] !== null) {
                return $plantilla['archivo'];
            }
        }

        self::fail("Sin Excel oficial local verificable para la plantilla «{$slug}».");
    }

    private function definicionOficial(array $plantilla): array
    {
        if ($plantilla['archivo'] === null) {
            self::fail("Plantilla {$plantilla['id']} sin Excel de referencia local verificable.");
        }

        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar(
            $plantilla['slug'],
            (string) $plantilla['nombre'],
            $plantilla['archivo'],
            $plantilla['modulo']
        );
        self::assertNotNull($resolucion['definicion'], "Plantilla {$plantilla['id']}: {$resolucion['motivo']}");

        return $resolucion['definicion'];
    }

    /** @return array<string, array<string, mixed>> hojas de datos por nombre */
    private function hojasDeDatos(array $definicion): array
    {
        return array_filter(
            array_column($definicion['sheets'], null, 'name'),
            static fn (array $h) => ($h['role'] ?? null) === EstructuraOficialDefinicion::ROL_DATOS
        );
    }

    private function valorValido(array $columna, int $n = 1): string
    {
        // Sprint 6.6: un valor válido también respeta la longitud mínima documentada.
        return str_pad($this->valorBase($columna, $n), (int) ($columna['min_length'] ?? 0), '1');
    }

    private function valorBase(array $columna, int $n): string
    {
        return match (true) {
            ($columna['periodo_ref'] ?? null) === 'anio' => '2026',
            ($columna['periodo_ref'] ?? null) === 'semestre' => '1',
            isset($columna['allowed_values']) => (string) $columna['allowed_values'][0],
            // INC-004-A: código presente en la tabla de referencia CINE (real y de prueba).
            isset($columna['tabla_referencia']) => '11',
            ($columna['unique_within_sheet'] ?? false) => 'U' . $n,
            ($columna['type'] ?? null) === 'date' => '01/01/2000',
            ($columna['type'] ?? null) === 'alphabetic' => 'A',
            default => '1',
        };
    }

    private function filaValida(array $hoja, int $n = 1): array
    {
        $fila = [];

        foreach ($hoja['columns'] as $columna) {
            $fila[$columna['name']] = $this->valorValido($columna, $n);
        }

        return $fila;
    }

    /**
     * Libro válido: hoja => ['h' => encabezados, 'f' => filas] en el orden oficial, con INFO intacta.
     *
     * @return array<string, array{h: list<string>, f: list<array<string, mixed>>, crudo?: list<list<mixed>>}>
     */
    private function libroValido(array $definicion): array
    {
        $libro = [];

        foreach ($definicion['sheets'] as $hoja) {
            $libro[$hoja['name']] = $hoja['name'] === 'INFO'
                ? ['h' => [], 'f' => [], 'crudo' => $this->infoDe($definicion['identidad'])]
                : ['h' => array_column($hoja['columns'], 'name'), 'f' => [$this->filaValida($hoja)]];
        }

        return $libro;
    }

    /** @return list<list<string>> */
    private function infoDe(array $identidad): array
    {
        return [
            ['Información de Control. No editar, mover o eliminar esta hoja.'],
            ['Nombre de la Plantilla', (string) $identidad['nombre']],
            ['Descripción de la Plantilla', (string) $identidad['nombre']],
            ['Código de la Plantilla', (string) $identidad['codigo']],
        ];
    }

    private function escribir(array $libro): string
    {
        $wb = new Spreadsheet();
        $wb->removeSheetByIndex(0);

        foreach ($libro as $nombre => $contenido) {
            $hoja = $wb->createSheet();
            $hoja->setTitle((string) $nombre);

            foreach ($contenido['crudo'] ?? [] as $r => $celdas) {
                foreach ($celdas as $c => $valor) {
                    $hoja->setCellValueExplicit([$c + 1, $r + 1], $valor, DataType::TYPE_STRING);
                }
            }

            foreach (array_values($contenido['h']) as $c => $encabezado) {
                $hoja->setCellValueExplicit([$c + 1, 1], (string) $encabezado, DataType::TYPE_STRING);
            }

            foreach ($contenido['f'] as $r => $fila) {
                foreach (array_values($contenido['h']) as $c => $encabezado) {
                    if (($fila[$encabezado] ?? '') !== '') {
                        $hoja->setCellValueExplicit([$c + 1, $r + 2], (string) $fila[$encabezado], DataType::TYPE_STRING);
                    }
                }
            }
        }

        $ruta = $this->temporal();
        (new Xlsx($wb))->save($ruta);
        $wb->disconnectWorksheets();

        return $ruta;
    }

    /** Mismo recorrido que `ejecutar()`. @return list<\Servicio\Prevalidacion\ValidationError> */
    private function prevalidarRuta(string $ruta, array $definicion): array
    {
        $crudo = (new ExcelReader())->read($ruta);
        $duplicados = (new DuplicateHeaderDetector())->detectar($crudo);

        if ($duplicados !== []) {
            return $duplicados;
        }

        $controlador = new PrevalidacionController();
        $motor = (new \ReflectionMethod($controlador, 'construirMotor'))->invoke(
            $controlador,
            ['periodo_anio' => 2026, 'periodo_semestre' => 1],
            MapaColumnas::desdeHojasCrudas($crudo),
            EstructuraOficialDefinicion::identidad($crudo)
        );

        return $this->validarConMaestroDePrueba($motor, (new ExcelToDataAdapter())->adapt($crudo, $definicion), $definicion)->errors();
    }

    /** @return list<string> "CODIGO|hoja|fila|columna" ordenados */
    private function claves(array $errores): array
    {
        $claves = array_map(static fn ($e) => "{$e->code}|{$e->sheet}|" . ($e->row ?? '-') . '|' . ($e->column ?? '-'), $errores);
        sort($claves);

        return $claves;
    }

    private function clavesDe(array $libro, array $definicion): array
    {
        $ruta = $this->escribir($libro);

        try {
            return $this->claves($this->prevalidarRuta($ruta, $definicion));
        } finally {
            @unlink($ruta);
        }
    }

    /** @return list<array<string, mixed>> con la forma de `PrevalidationResultService::detalles()` */
    private function comoDetalles(array $errores): array
    {
        return array_map(static fn ($e) => [
            'tipo' => 'error', 'codigo' => $e->code, 'categoria' => $e->category, 'hoja' => $e->sheet,
            'fila' => $e->row, 'celda' => $e->cell, 'columna' => $e->column, 'campo' => $e->column,
            'mensaje' => $e->message, 'valor_actual' => $e->value === null ? null : (string) $e->value,
        ], $errores);
    }
}
