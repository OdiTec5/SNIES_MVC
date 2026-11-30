<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\Validators\CondicionPorFila;

/**
 * INC-001 — cobertura de TODAS las plantillas activas del catálogo (no de
 * ejemplos): una ejecución por plantilla y prueba. Catálogo en solo lectura;
 * Excel oficiales locales en solo lectura; mutaciones en el directorio
 * temporal. Cada comprobación exige el conjunto EXACTO de errores, así que
 * también detecta errores de contenido engañosos.
 *
 * Los Excel se identifican por hash o por el nombre oficial de INFO. Los que
 * no coinciden por hash son equivalentes locales, no archivos verificados
 * contra producción.
 */
class CoberturaCatalogoTest extends TestCase
{
    use LibroOficialTrait;

    protected function tearDown(): void
    {
        $this->borrarTemporales();
    }

    public static function plantillas(): array
    {
        if ((glob(dirname(__DIR__) . '/storage/templates/*.xlsx') ?: []) === []) {
            return ['sin archivos locales' => [0]];
        }

        $casos = [];

        foreach (self::catalogo() as $id => $p) {
            $casos["{$id} {$p['modulo']} - {$p['nombre']}"] = [$id];
        }

        return $casos;
    }

    private function plantilla(int $id): array
    {
        if ($id === 0) {
            self::markTestSkipped('No hay Excel oficiales en storage/templates.');
        }

        return self::catalogo()[$id];
    }

    #[DataProvider('plantillas')]
    public function test_definicion_reconoce_todas_las_hojas_encabezados_e_info(int $id): void
    {
        $p = $this->plantilla($id);
        $def = $this->definicionOficial($p);
        $libro = IOFactory::load(base_path($p['archivo']));
        $declarado = [];

        foreach ($def['sheets'] as $hoja) {
            self::assertTrue($hoja['must_exist'], $hoja['name']);
            $declarado[$hoja['name']] = array_column($hoja['columns'], 'name');

            foreach ($hoja['columns'] as $columna) {
                self::assertTrue($columna['must_exist'], "{$hoja['name']}.{$columna['name']}");
            }
        }

        $oficial = [];

        foreach ($libro->getAllSheets() as $hoja) {
            $oficial[$hoja->getTitle()] = $hoja->getTitle() === 'INFO' ? [] : array_values(array_filter(
                array_map(static fn ($v) => trim((string) $v), $hoja->toArray(null, true, true, false)[0]),
                static fn (string $v) => $v !== ''
            ));
        }

        $orden = static function (array $hojas): array {
            ksort($hojas);

            return array_map(static function (array $c): array {
                sort($c);

                return $c;
            }, $hojas);
        };
        self::assertSame($orden($oficial), $orden($declarado));
        self::assertSame('informacion', array_column($def['sheets'], 'role', 'name')['INFO']);

        $info = $libro->getSheetByName('INFO');
        self::assertSame((string) $info->getCell('B4')->getValue(), $def['identidad']['codigo']);
        self::assertSame(trim((string) preg_replace('/\s+/u', ' ', (string) $info->getCell('B2')->getValue())), $def['identidad']['nombre']);
        self::assertSame([], $this->claves($this->prevalidarRuta(base_path($p['archivo']), $def)), 'El archivo oficial sin tocar no puede dar errores.');
    }

    #[DataProvider('plantillas')]
    public function test_cada_encabezado_oficial_eliminado_se_detecta_con_y_sin_filas(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $base = $this->libroValido($def);
        self::assertSame([], $this->clavesDe($base, $def), 'El libro base debe ser válido.');

        foreach ($this->hojasDeDatos($def) as $nombre => $hoja) {
            foreach (array_column($hoja['columns'], 'name') as $columna) {
                $libro = $base;
                $libro[$nombre]['h'] = array_values(array_diff($libro[$nombre]['h'], [$columna]));
                $esperado = ["STRUCTURE_MISSING_COLUMN|{$nombre}|-|{$columna}"];

                self::assertSame($esperado, $this->clavesDe($libro, $def), "con filas: {$nombre}.{$columna}");
                $libro[$nombre]['f'] = [];
                self::assertSame($esperado, $this->clavesDe($libro, $def), "sin filas: {$nombre}.{$columna}");
            }
        }
    }

    #[DataProvider('plantillas')]
    public function test_cada_hoja_de_datos_eliminada_renombrada_vacia_o_con_columnas_ajenas(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $base = $this->libroValido($def);

        foreach ($this->hojasDeDatos($def) as $nombre => $hoja) {
            $libro = $base;
            unset($libro[$nombre]);
            self::assertSame(["STRUCTURE_MISSING_SHEET|{$nombre}|-|-"], $this->clavesDe($libro, $def), 'eliminada');

            foreach ([substr($nombre, 0, 28) . '_X', 'Errores'] as $otro) {
                $libro = [];

                foreach ($base as $k => $v) {
                    $libro[$k === $nombre ? $otro : $k] = $v;
                }

                self::assertSame(["STRUCTURE_MISSING_SHEET|{$nombre}|-|-", "STRUCTURE_UNEXPECTED_SHEET|{$otro}|-|-"], $this->clavesDe($libro, $def), "renombrada {$otro}");
            }

            $libro = $base;
            $libro[$nombre]['f'] = [];
            self::assertSame([], $this->clavesDe($libro, $def), 'con encabezados y sin registros');

            $libro[$nombre]['h'] = [];
            $esperado = array_map(static fn ($c) => "STRUCTURE_MISSING_COLUMN|{$nombre}|-|{$c}", array_column($hoja['columns'], 'name'));
            sort($esperado);
            self::assertSame($esperado, $this->clavesDe($libro, $def), 'presente sin encabezados');

            foreach ([[], [$this->filaValida($hoja) + ['AJENA' => 'z']]] as $filas) {
                $libro = $base;
                $libro[$nombre]['h'][] = 'AJENA';
                $libro[$nombre]['f'] = $filas;
                self::assertSame(["STRUCTURE_UNEXPECTED_COLUMN|{$nombre}|-|AJENA"], $this->clavesDe($libro, $def), 'columna ajena');
            }

            $libro = $base;
            $libro[$nombre]['h'][] = $libro[$nombre]['h'][0];
            self::assertSame(["STRUCTURE_DUPLICATE_HEADER|{$nombre}|1|{$libro[$nombre]['h'][0]}"], $this->clavesDe($libro, $def), 'encabezado duplicado');

            $libro = $base;
            $libro[$nombre]['f'][] = array_combine($libro[$nombre]['h'], $libro[$nombre]['h']);
            self::assertContains("STRUCTURE_REPEATED_HEADER_ROW|{$nombre}|3|-", $this->clavesDe($libro, $def), 'encabezado repetido');
        }

        self::assertSame([], $this->clavesDe(array_reverse($base, true), $def), 'No se impone orden físico de hojas.');
    }

    #[DataProvider('plantillas')]
    public function test_info_es_obligatoria_identifica_la_plantilla_y_no_recibe_validaciones_de_registros(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $base = $this->libroValido($def);
        $faltanDatos = array_map(static fn ($n) => "STRUCTURE_MISSING_SHEET|{$n}|-|-", array_keys($this->hojasDeDatos($def)));
        sort($faltanDatos);

        $sin = $base;
        unset($sin['INFO']);
        self::assertSame(['STRUCTURE_MISSING_SHEET|INFO|-|-'], $this->clavesDe($sin, $def), 'INFO eliminada');

        foreach (['info', 'INFO2'] as $otro) {
            self::assertSame(
                ['STRUCTURE_MISSING_SHEET|INFO|-|-', "STRUCTURE_UNEXPECTED_SHEET|{$otro}|-|-"],
                $this->clavesDe($sin + [$otro => $base['INFO']], $def),
                'INFO renombrada'
            );
        }

        $ajena = ['nombre' => 'Otra plantilla', 'codigo' => '99999'];
        $casos = [
            'de otra plantilla' => $this->infoDe($ajena),
            'código incorrecto' => $this->infoDe(['codigo' => '99999'] + $def['identidad']),
            'nombre incorrecto' => $this->infoDe(['nombre' => 'Otra plantilla'] + $def['identidad']),
            'incompleta' => [['Información de Control. No editar, mover o eliminar esta hoja.'], ['Nombre de la Plantilla', $def['identidad']['nombre']]],
            'vacía' => [],
        ];

        foreach ($casos as $caso => $crudo) {
            $libro = $base;
            $libro['INFO']['crudo'] = $crudo;
            self::assertSame(['STRUCTURE_TEMPLATE_IDENTITY_MISMATCH|INFO|-|-'], $this->clavesDe($libro, $def), "INFO {$caso}");
        }

        // Contenido que sería inválido en una hoja de registros: no se valida.
        $libro = $base;
        $libro['INFO']['crudo'][] = [' texto con espacios ', str_repeat('x', 500), 'NO_ES_COLUMNA'];
        self::assertSame([], $this->clavesDe($libro, $def), 'INFO no es una tabla');

        self::assertSame($faltanDatos, $this->clavesDe(['INFO' => $base['INFO']], $def), 'Libro solo con INFO');

        $vacio = array_map(static fn (array $h) => ['f' => []] + $h, $base);
        self::assertSame([], $this->clavesDe($vacio, $def), 'Todas las hojas y encabezados, sin registros');

        // INFO correcta con estructura de otra plantilla: no basta la identidad.
        $estructuraAjena = $this->clavesDe(['HOJA_AJENA' => ['h' => ['X'], 'f' => [['X' => '1']]], 'INFO' => $base['INFO']], $def);
        self::assertSame([...$faltanDatos, 'STRUCTURE_UNEXPECTED_SHEET|HOJA_AJENA|-|-'], $estructuraAjena);

        $extra = $base + ['Hoja1' => ['h' => ['X'], 'f' => []]];
        self::assertSame(['STRUCTURE_UNEXPECTED_SHEET|Hoja1|-|-'], $this->clavesDe($extra, $def), 'hoja adicional');
    }

    #[DataProvider('plantillas')]
    public function test_contenido_obligatorio_opcional_condicional_formato_y_celda_fisica_en_cada_hoja(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $base = $this->libroValido($def);

        foreach ($this->hojasDeDatos($def) as $nombre => $hoja) {
            $libro = $base;
            $libro[$nombre]['f'] = [];
            $esperado = [];
            $celdas = [];
            $agregar = static function (array $fila, ?string $codigo, array $columna) use (&$libro, &$esperado, &$celdas, $nombre): void {
                $libro[$nombre]['f'][] = $fila;

                if ($codigo !== null) {
                    $n = count($libro[$nombre]['f']) + 1;
                    $posicion = array_search($columna['name'], $libro[$nombre]['h'], true);
                    $esperado[] = "{$codigo}|{$nombre}|{$n}|{$columna['name']}";
                    $celdas["{$codigo}|{$n}|{$columna['name']}"] = MapaColumnas::letraColumna($posicion) . $n;
                }
            };

            foreach ($hoja['columns'] as $columna) {
                $n = count($libro[$nombre]['f']) + 1;
                $vacia = [$columna['name'] => ''] + $this->filaValida($hoja, $n);
                $vacia[$columna['name']] = '';

                $agregar($vacia, match (true) {
                    // Sprint 6.3: la condición se evalúa sobre la fila (un disparador sin
                    // allowed_values recibe '1' en la fila válida y puede no cumplirla).
                    isset($columna['required_when']) => CondicionPorFila::cumple($columna['required_when'], $vacia)
                        ? 'COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY'
                        : null,
                    // Sprint 6.2: exigible si el periodo de la carga (2026-1, prevalidarRuta) alcanza el de inicio.
                    isset($columna['required_from']) => [2026, 1] >= [$columna['required_from']['anio'], $columna['required_from']['semestre']]
                        ? 'COMPLETENESS_REQUIRED_EMPTY'
                        : null,
                    (bool) ($columna['required'] ?? false) => 'COMPLETENESS_REQUIRED_EMPTY',
                    default => null,
                }, $columna);

                if (isset($columna['max_length']) && !isset($columna['periodo_ref']) && !isset($columna['allowed_values']) && ($columna['type'] ?? 'string') === 'string') {
                    $larga = $this->filaValida($hoja, count($libro[$nombre]['f']) + 1);
                    $larga[$columna['name']] = str_repeat('9', $columna['max_length'] + 1);
                    $agregar($larga, 'FORMAT_MAX_LENGTH', $columna);
                }

                if (isset($columna['allowed_values'])) {
                    $mala = $this->filaValida($hoja, count($libro[$nombre]['f']) + 1);
                    $mala[$columna['name']] = 'Z';
                    $agregar($mala, 'FORMAT_INVALID_VALUE', $columna);
                }

                if (isset($columna['periodo_ref'])) {
                    $mala = $this->filaValida($hoja, count($libro[$nombre]['f']) + 1);
                    $mala[$columna['name']] = $columna['periodo_ref'] === 'anio' ? '1999' : '2';
                    $agregar($mala, $columna['periodo_ref'] === 'anio' ? 'PERIODO_ANIO_NO_CORRESPONDE' : 'PERIODO_SEMESTRE_NO_CORRESPONDE', $columna);
                }
            }

            $ruta = $this->escribir($libro);
            $errores = $this->prevalidarRuta($ruta, $def);
            sort($esperado);
            self::assertSame($esperado, $this->claves($errores), "{$id} {$nombre}");

            foreach ($errores as $e) {
                self::assertSame($celdas["{$e->code}|{$e->row}|{$e->column}"], $e->cell, "{$e->code} {$nombre}.{$e->column}");
            }

            @unlink($ruta);
        }
    }

    #[DataProvider('plantillas')]
    public function test_descarga_anotada_correccion_y_nueva_carga(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $malo = $this->libroValido($def);
        $vaciados = [];

        foreach ($this->hojasDeDatos($def) as $nombre => $hoja) {
            $obligatorias = array_values(array_filter($hoja['columns'], static fn ($c) => ($c['required'] ?? false) && !isset($c['required_when']) && !($c['unique_within_sheet'] ?? false)));
            $columna = $obligatorias[0] ?? null;

            if ($columna !== null) {
                $malo[$nombre]['f'][0][$columna['name']] = '';
                $vaciados[$nombre] = $columna;
            } else {
                // Sprint 4: los espacios ya no son error; se excede la longitud
                // oficial. Una hoja sin ninguna regla de contenido queda válida.
                $larga = array_values(array_filter($hoja['columns'], static fn ($c) => isset($c['max_length']) && !isset($c['periodo_ref']) && !isset($c['allowed_values'])))[0] ?? null;

                if ($larga !== null) {
                    $malo[$nombre]['f'][0][$larga['name']] = str_repeat('9', $larga['max_length'] + 1);
                }
            }
        }

        $ruta = $this->escribir($malo);
        $errores = $this->prevalidarRuta($ruta, $def);
        self::assertNotSame([], $errores);

        $anotado = $this->temporal();
        (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($errores), $anotado);
        $original = IOFactory::load($ruta);
        $wb = IOFactory::load($anotado);

        self::assertSame([...$original->getSheetNames(), 'Errores'], $wb->getSheetNames(), 'Solo se añade Errores.');

        foreach ($original->getSheetNames() as $nombre) {
            self::assertSame(
                $original->getSheetByName($nombre)->toArray(null, false, false, true),
                $wb->getSheetByName($nombre)->toArray(null, false, false, true),
                "Contenido de {$nombre} intacto"
            );
        }

        $rojo = static fn (string $hoja, string $celda): bool => $wb->getSheetByName($hoja)->getStyle($celda)->getFill()->getFillType() === Fill::FILL_SOLID
            && $wb->getSheetByName($hoja)->getStyle($celda)->getFill()->getStartColor()->getRGB() === 'FFC7CE';

        foreach ($errores as $e) {
            self::assertNotNull($e->cell, $e->code);
            self::assertTrue($rojo($e->sheet, $e->cell), "{$e->sheet} {$e->cell}");
        }

        foreach ($wb->getSheetByName('INFO')->getCoordinates() as $celda) {
            self::assertFalse($rojo('INFO', $celda), 'INFO no se resalta.');
        }

        // Nueva carga sin corregir: los mismos errores, ninguno por Errores.
        self::assertSame($this->claves($errores), $this->claves($this->prevalidarRuta($anotado, $def)));
        self::assertArrayNotHasKey('Errores', (new ExcelReader())->read($anotado));

        // Corrección sobre el propio archivo anotado: el histórico no contamina.
        foreach ($errores as $e) {
            $columna = array_column($this->hojasDeDatos($def)[$e->sheet]['columns'], null, 'name')[$e->column];
            $wb->getSheetByName($e->sheet)->setCellValueExplicit($e->cell, $this->valorValido($columna), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }

        $corregido = $this->temporal();
        (new Xlsx($wb))->save($corregido);
        self::assertSame([], $this->claves($this->prevalidarRuta($corregido, $def)), 'Corregido: 0 errores con la hoja Errores presente.');
        self::assertContains('Errores', IOFactory::load($corregido)->getSheetNames());

        // Errores no protege a una hoja desconocida.
        $wb->createSheet()->setTitle('Observaciones')->setCellValue('A1', 'x');
        $extra = $this->temporal();
        (new Xlsx($wb))->save($extra);
        self::assertSame(['STRUCTURE_UNEXPECTED_SHEET|Observaciones|-|-'], $this->claves($this->prevalidarRuta($extra, $def)));

        // INFO + Errores sin hojas de datos: rechazado.
        foreach ([...array_keys($this->hojasDeDatos($def)), 'Observaciones'] as $nombre) {
            $wb->removeSheetByIndex($wb->getIndex($wb->getSheetByName($nombre)));
        }

        $solo = $this->temporal();
        (new Xlsx($wb))->save($solo);
        self::assertSame(['INFO', 'Errores'], IOFactory::load($solo)->getSheetNames());
        $esperado = array_map(static fn ($n) => "STRUCTURE_MISSING_SHEET|{$n}|-|-", array_keys($this->hojasDeDatos($def)));
        sort($esperado);
        self::assertSame($esperado, $this->claves($this->prevalidarRuta($solo, $def)), 'INFO + Errores');
    }

    /**
     * Ciclo descarga -> corrección -> recarga repetido sobre una COPIA del Excel
     * oficial real: una sola hoja Errores, resultado siempre actual, y al final
     * estilos, comentarios, encabezados e INFO como al principio.
     */
    #[DataProvider('plantillas')]
    public function test_descargas_sucesivas_conservan_el_archivo_y_una_unica_hoja_errores(int $id): void
    {
        $p = $this->plantilla($id);
        $def = $this->definicionOficial($p);
        $hojas = $this->hojasDeDatos($def);
        $wb = IOFactory::load(base_path($p['archivo']));
        $oficiales = $wb->getSheetNames();
        $texto = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
        $errores = []; // [hoja, celda, valor correcto, fila, valor inválido]

        foreach ($hojas as $nombre => $hoja) {
            $encabezados = array_map(static fn ($v) => trim((string) $v), $wb->getSheetByName($nombre)->toArray(null, true, true, false)[0]);
            $candidatas = array_values(array_filter($hoja['columns'], static fn ($c) => ($c['required'] ?? false) && !isset($c['required_when'])));
            // Sprint 4: sin obligatorias, el error es exceder la longitud oficial
            // (los espacios ya no son error). Sin ninguna regla aplicable, la hoja
            // se diligencia válida y no aporta errores.
            $larga = array_values(array_filter($hoja['columns'], static fn ($c) => isset($c['max_length']) && !isset($c['periodo_ref']) && !isset($c['allowed_values'])))[0] ?? null;
            $columna = $candidatas[0] ?? $larga ?? ['name' => null];

            foreach ([2, 3] as $fila) {
                foreach ($hoja['columns'] as $c) {
                    $celda = MapaColumnas::letraColumna((int) array_search($c['name'], $encabezados, true)) . $fila;
                    $correcto = $this->valorValido($c, $fila);
                    $valor = $correcto;

                    if ($c['name'] === $columna['name']) {
                        $valor = $candidatas === [] ? str_repeat('9', $larga['max_length'] + 1) : '';
                        $errores[] = [$nombre, $celda, $correcto, $fila, $valor];
                    }

                    $wb->getSheetByName($nombre)->setCellValueExplicit($celda, $valor, $texto);
                }
            }
        }

        $ruta = $this->temporal();
        (new Xlsx($wb))->save($ruta);
        $inicial = IOFactory::load($ruta);
        $ubicaciones = static function (array $lista): array {
            // Una celda puede tener varios hallazgos (longitud, tipo...).
            $u = array_unique(array_map(static fn (array $e) => "{$e[0]}!{$e[1]}", $lista));
            sort($u);

            return $u;
        };
        $ciclo = function (array $pendientes) use (&$ruta, $def, $oficiales, $ubicaciones, $id): \PhpOffice\PhpSpreadsheet\Spreadsheet {
            $obtenidos = $this->prevalidarRuta($ruta, $def);
            self::assertSame($ubicaciones($pendientes), $ubicaciones(array_map(static fn ($e) => [$e->sheet, $e->cell], $obtenidos)), (string) $id);
            $destino = $this->temporal();
            (new ExcelAnnotator())->anotar($ruta, $this->comoDetalles($obtenidos), $destino);
            $ruta = $destino;
            $libro = IOFactory::load($ruta);
            self::assertSame([...$oficiales, 'Errores'], $libro->getSheetNames(), 'Una única hoja Errores.');
            $filas = array_slice($libro->getSheetByName('Errores')->toArray(null, false, false, false), 1);
            $listados = array_map(static fn (array $f) => [$f[3], $f[5]], array_filter($filas, static fn (array $f) => $f[1] !== null));
            self::assertSame($ubicaciones($pendientes), $ubicaciones($listados), 'Errores solo lista los actuales.');
            self::assertSame($ubicaciones($pendientes), $ubicaciones(array_map(static fn ($e) => [$e->sheet, $e->cell], $this->prevalidarRuta($ruta, $def))), 'Recarga sin cambios.');

            return $libro;
        };
        $corregir = function (\PhpOffice\PhpSpreadsheet\Spreadsheet $libro, array $lista, bool $mal = false) use (&$ruta, $texto): void {
            foreach ($lista as [$hoja, $celda, $correcto, , $invalido]) {
                // Sprint 4: el error nuevo reutiliza el valor inválido original (un espacio ya no es error).
                $libro->getSheetByName($hoja)->setCellValueExplicit($celda, $mal ? $invalido : $correcto, $texto);
            }

            $ruta = $this->temporal();
            (new Xlsx($libro))->save($ruta);
        };

        $fila2 = array_values(array_filter($errores, static fn ($e) => $e[3] === 2));
        $fila3 = array_values(array_filter($errores, static fn ($e) => $e[3] === 3));
        $libro = $ciclo($errores);

        foreach ($errores as [$hoja, $celda]) {
            self::assertSame('FFC7CE', $libro->getSheetByName($hoja)->getStyle($celda)->getFill()->getStartColor()->getRGB(), "{$hoja} {$celda}");
        }

        $corregir($libro, $fila2);
        $libro = $ciclo($fila3);

        foreach ($fila2 as [$hoja, $celda]) {
            self::assertArrayNotHasKey($celda, $libro->getSheetByName($hoja)->getComments(), "Corregida: {$hoja} {$celda}");
            self::assertSame(
                $inicial->getSheetByName($hoja)->getStyle($celda)->getFill()->getHashCode(),
                $libro->getSheetByName($hoja)->getStyle($celda)->getFill()->getHashCode()
            );
        }

        foreach ($fila3 as [$hoja, $celda]) {
            self::assertArrayHasKey($celda, $libro->getSheetByName($hoja)->getComments(), "Persistente: {$hoja} {$celda}");
        }

        $corregir($libro, $fila3);
        $libro = $ciclo([]);

        // Representativas de 1, 3, 9 y 10 hojas: más vueltas, con un error nuevo en la última hoja.
        $ultimo = [$errores[count($errores) - 1]];

        for ($i = 0; $i < (in_array($id, [1, 2636, 2642, 2629], true) ? 3 : 1); $i++) {
            $corregir($libro, $ultimo, true);
            $libro = $ciclo($ultimo);
            $corregir($libro, $ultimo);
            $libro = $ciclo([]);
        }

        self::assertSame(['_SNIES_HOJA_ERRORES'], array_values(array_map(static fn ($r) => $r->getName(), array_filter($libro->getNamedRanges(), static fn ($r) => str_starts_with($r->getName(), '_SNIES_')))));

        foreach ($oficiales as $nombre) {
            $a = $inicial->getSheetByName($nombre);
            $b = $libro->getSheetByName($nombre);
            $comentarios = static fn ($hoja) => array_map(static fn ($c) => [$c->getText()->getPlainText(), $c->getAuthor()], $hoja->getComments());
            $antes = $comentarios($a);
            $despues = $comentarios($b);
            ksort($antes);
            ksort($despues);
            self::assertSame($antes, $despues, "Comentarios de {$nombre}");
            self::assertSame(array_keys($a->getDataValidationCollection()), array_keys($b->getDataValidationCollection()));

            foreach ($a->getCoordinates() as $celda) {
                self::assertSame($a->getStyle($celda)->getHashCode(), $b->getStyle($celda)->getHashCode(), "Estilo {$nombre} {$celda}");
            }

            if ($nombre === 'INFO') {
                self::assertSame($a->toArray(null, false, false, true), $b->toArray(null, false, false, true));
            } else {
                self::assertSame($a->rangeToArray('A1:' . $a->getHighestColumn() . '1'), $b->rangeToArray('A1:' . $a->getHighestColumn() . '1'));
            }
        }

        // La actualización de Errores no repara la estructura: sin la primera hoja de datos sigue el error.
        $primera = (string) array_key_first($hojas);
        $libro->removeSheetByIndex($libro->getIndex($libro->getSheetByName($primera)));

        if ($libro->getSheetCount() > 0) {
            $roto = $this->temporal();
            (new Xlsx($libro))->save($roto);
            $errRoto = $this->prevalidarRuta($roto, $def);
            self::assertSame(["STRUCTURE_MISSING_SHEET|{$primera}|-|-"], $this->claves($errRoto));
            $anotado = $this->temporal();
            (new ExcelAnnotator())->anotar($roto, $this->comoDetalles($errRoto), $anotado);
            self::assertSame(["STRUCTURE_MISSING_SHEET|{$primera}|-|-"], $this->claves($this->prevalidarRuta($anotado, $def)));
        }
    }

    /** El archivo de otra plantilla nunca sirve como referencia oficial. */
    #[DataProvider('plantillas')]
    public function test_oficial_de_otra_plantilla_sin_encabezados_o_solo_info_no_produce_definicion(int $id): void
    {
        $p = $this->plantilla($id);
        $otra = array_values(array_filter(self::catalogo(), static fn ($o) => $o['id'] !== $id && $o['slug'] !== null))[0];
        $resolver = static fn (string $archivo) => DefinicionesPorPlantilla::resolverParaPrevalidar($p['slug'], (string) $p['nombre'], $archivo, $p['modulo']);

        if ($p['slug'] !== null) {
            self::assertSame(
                ['definicion' => null, 'origen' => 'invalida', 'motivo' => EstructuraOficialDefinicion::MOTIVO_IDENTIDAD],
                $resolver($otra['archivo'])
            );
        } else {
            // Complementaria: no hay correspondencia de nombre aprobada; el archivo ajeno
            // se detecta al cargar, porque su identidad no es la del archivo del usuario.
            $ajena = $resolver($otra['archivo'])['definicion'];
            self::assertContains('STRUCTURE_TEMPLATE_IDENTITY_MISMATCH|INFO|-|-', $this->claves($this->prevalidarRuta(base_path($p['archivo']), $ajena)));
        }

        $relativa = fn (string $ruta) => str_repeat('../', count(explode('/', trim(base_path(), '/')))) . ltrim((string) realpath($ruta), '/');
        $variantes = [
            [EstructuraOficialDefinicion::MOTIVO_ESTRUCTURA, static function ($wb): void {
                foreach ($wb->getAllSheets() as $s) {
                    if ($s->getTitle() !== 'INFO') {
                        $s->insertNewRowBefore(1, 1);
                    }
                }
            }],
            [EstructuraOficialDefinicion::MOTIVO_ESTRUCTURA, static function ($wb): void {
                foreach ($wb->getSheetNames() as $n) {
                    if ($n !== 'INFO') {
                        $wb->removeSheetByIndex($wb->getIndex($wb->getSheetByName($n)));
                    }
                }
            }],
            [EstructuraOficialDefinicion::MOTIVO_INFO, static function ($wb): void {
                $wb->removeSheetByIndex($wb->getIndex($wb->getSheetByName('INFO')));
            }],
        ];

        foreach ($variantes as $i => [$motivo, $alterar]) {
            $wb = IOFactory::load(base_path($p['archivo']));
            $alterar($wb);
            $ruta = $this->temporal();
            (new Xlsx($wb))->save($ruta);
            self::assertSame($motivo, $resolver($relativa($ruta))['motivo'], "variante {$i}");
        }

        $corrupto = $this->temporal();
        file_put_contents($corrupto, random_bytes(2000));
        self::assertSame(EstructuraOficialDefinicion::MOTIVO_ARCHIVO, $resolver($relativa($corrupto))['motivo']);
    }

    /** El total del catálogo se reconcilia con los Excel disponibles: ninguna plantilla queda fuera en silencio. */
    public function test_ninguna_plantilla_activa_queda_sin_referencia(): void
    {
        $this->plantilla((int) array_key_first(self::plantillas() === ['sin archivos locales' => [0]] ? [0 => 1] : self::catalogo()));
        $sin = array_keys(array_filter(self::catalogo(), static fn ($p) => $p['archivo'] === null));
        $usados = array_column(self::catalogo(), 'archivo');

        self::assertSame([], $sin, 'Plantillas activas sin Excel de referencia verificable.');
        self::assertSame(count($usados), count(array_unique($usados)), 'Cada plantilla tiene su propio Excel.');
    }
    /**
     * Sprint 4, regla 04, en todas las hojas de datos de las 57 plantillas:
     * los espacios al inicio, al final y entre palabras no generan error y la
     * longitud máxima cuenta solo caracteres que no son espacio. Se usan las
     * columnas de texto libre (sin catálogo, periodo ni condición), donde la
     * comparación exacta no aplica.
     */
    #[DataProvider('plantillas')]
    public function test_espacios_no_son_error_y_la_longitud_no_los_cuenta(int $id): void
    {
        $def = $this->definicionOficial($this->plantilla($id));
        $base = $this->libroValido($def);
        $libres = 0;

        foreach ($this->hojasDeDatos($def) as $nombre => $hoja) {
            $texto = array_filter($hoja['columns'], static fn ($c) => ($c['type'] ?? 'string') === 'string'
                && !isset($c['allowed_values']) && !isset($c['periodo_ref']) && !isset($c['required_when']) && !isset($c['empty_when']));
            $espaciada = $this->filaValida($hoja, 1);
            $justa = $this->filaValida($hoja, 2);
            $larga = $this->filaValida($hoja, 3);
            $esperado = [];

            foreach ($texto as $c) {
                $espaciada[$c['name']] = ($c['max_length'] ?? 99) >= 3 ? "  A B\u{00A0}C\t " : ' A ';

                // Sprint 6.6: con longitud mínima, el texto espaciado la alcanza sin contar espacios.
                if (isset($c['min_length'])) {
                    $espaciada[$c['name']] = '  ' . implode(' ', str_split(str_repeat('7', $c['min_length']))) . "\u{00A0} ";
                }

                if (isset($c['max_length'])) {
                    $justa[$c['name']] = ' ' . implode(' ', str_split(str_repeat('9', $c['max_length']))) . "\u{00A0}";
                    $larga[$c['name']] = ' ' . implode(' ', str_split(str_repeat('8', $c['max_length'] + 1))) . ' ';
                    $esperado[] = "FORMAT_MAX_LENGTH|{$nombre}|4|{$c['name']}";
                }
            }

            $libres += count($texto);
            $libro = $base;
            $libro[$nombre]['f'] = [$espaciada, $justa, $larga];
            sort($esperado);
            self::assertSame($esperado, $this->clavesDe($libro, $def), "{$id} {$nombre}");

            // Obligatoria con solo espacios (incluido NBSP) = vacía.
            foreach (array_filter($hoja['columns'], static fn ($c) => ($c['required'] ?? false) === true) as $c) {
                $vacia = $this->filaValida($hoja, 1);
                $vacia[$c['name']] = " \u{00A0}\t";
                $libro[$nombre]['f'] = [$vacia];
                self::assertSame(["COMPLETENESS_REQUIRED_EMPTY|{$nombre}|2|{$c['name']}"], $this->clavesDe($libro, $def), "{$id} {$nombre}.{$c['name']} vacía");
                break;
            }
        }

        self::assertGreaterThan(0, $libres, "{$id}: sin columnas de texto libre que probar.");
    }
}
