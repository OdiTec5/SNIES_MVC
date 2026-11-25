<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;

/** INC-001 — descargas sucesivas y limpieza segura de anotaciones. Sin BD; archivos en el directorio temporal. */
class ExcelAnnotatorSucesivoTest extends TestCase
{
    /** @var list<string> */
    private array $archivos = [];

    protected function tearDown(): void
    {
        foreach ($this->archivos as $ruta) {
            @unlink($ruta);
        }
    }

    private function guardar(Spreadsheet $libro): string
    {
        $ruta = $this->archivos[] = sys_get_temp_dir() . '/snies_phpunit_sucesivo_' . uniqid('', true) . '.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    private function libro(): Spreadsheet
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('D');
        $hoja->fromArray([['A', 'B', 'C', 'D', 'E'], [1, 2, 3, 4, '=A2+B2'], [0, 2, 3, 4, '=A3+B3'], [1, 2, 3, 4, 5]], null, 'A1', true);
        $this->rellenar($hoja, 'B2', 'FFC7CE'); // rojo legítimo, idéntico al del sistema
        $this->rellenar($hoja, 'C2', 'FFFF00');
        $hoja->getStyle('C2')->getFont()->setBold(true);
        $hoja->getComment('A1')->getText()->createTextRun('Obligatorio, numérico (4).');
        $hoja->getComment('D2')->getText()->createTextRun('nota del usuario');
        $hoja->getCell('A4')->getDataValidation()->setType(DataValidation::TYPE_LIST)->setFormula1('"1,2"');
        $info = $libro->createSheet()->setTitle('INFO');
        $info->fromArray([['Información de Control. No editar, mover o eliminar esta hoja.'], ['Código de la Plantilla', 123]]);

        return $libro;
    }

    private function rellenar(Worksheet $hoja, string $celda, string $rgb): void
    {
        $hoja->getStyle($celda)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
    }

    private function error(string $celda, string $mensaje = 'm', string $hoja = 'D'): array
    {
        return ['tipo' => 'error', 'codigo' => 'X', 'hoja' => $hoja, 'celda' => $celda, 'mensaje' => $mensaje];
    }

    private function anotar(string $ruta, array $detalles): string
    {
        $destino = $this->archivos[] = sys_get_temp_dir() . '/snies_phpunit_sucesivo_' . uniqid('', true) . '.xlsx';
        (new ExcelAnnotator())->anotar($ruta, $detalles, $destino);

        return $destino;
    }

    private function relleno(string $ruta, string $celda): string
    {
        $f = IOFactory::load($ruta)->getSheetByName('D')->getStyle($celda)->getFill();

        return $f->getFillType() . ' ' . ($f->getFillType() === Fill::FILL_SOLID ? $f->getStartColor()->getRGB() : '');
    }

    private function comentario(string $ruta, string $celda): ?string
    {
        $c = IOFactory::load($ruta)->getSheetByName('D')->getComments()[$celda] ?? null;

        return $c?->getText()->getPlainText();
    }

    public function test_una_unica_hoja_errores_con_el_resultado_actual_en_muchas_descargas(): void
    {
        $ruta = $this->guardar($this->libro());

        for ($i = 1; $i <= 8; $i++) {
            $ruta = $this->anotar($ruta, [$this->error('A3', "mensaje {$i}")]);
            $libro = IOFactory::load($ruta);

            self::assertSame(['D', 'INFO', 'Errores'], $libro->getSheetNames());
            self::assertSame(['_SNIES_HOJA_ERRORES'], array_values(array_map(static fn ($r) => $r->getName(), $libro->getNamedRanges())));
            self::assertSame([null, "mensaje {$i}"], [$libro->getSheetByName('Errores')->getCell('H3')->getValue(), $libro->getSheetByName('Errores')->getCell('H2')->getValue()]);
            self::assertSame("mensaje {$i}", $this->comentario($ruta, 'A3'));
            self::assertSame(['D', 'INFO'], array_keys((new ExcelReader())->read($ruta)));
        }

        $ruta = $this->anotar($ruta, []);
        self::assertStringContainsString('no encontró errores', (string) IOFactory::load($ruta)->getSheetByName('Errores')->getCell('A2')->getValue());
        self::assertSame('none ', $this->relleno($ruta, 'A3'));
        self::assertNull($this->comentario($ruta, 'A3'));
    }

    public function test_corregido_se_limpia_persistente_se_actualiza_y_nuevo_se_crea(): void
    {
        $uno = $this->anotar($this->guardar($this->libro()), [$this->error('A2', 'm1'), $this->error('A2', 'm2'), $this->error('A3', 'viejo')]);
        self::assertSame("m1\nm2", $this->comentario($uno, 'A2'));

        $dos = $this->anotar($uno, [$this->error('A3', 'actual'), $this->error('B3', 'nuevo')]);
        self::assertSame(['none ', null], [$this->relleno($dos, 'A2'), $this->comentario($dos, 'A2')]);
        self::assertSame(['solid FFC7CE', 'actual'], [$this->relleno($dos, 'A3'), $this->comentario($dos, 'A3')]);
        self::assertSame(['solid FFC7CE', 'nuevo'], [$this->relleno($dos, 'B3'), $this->comentario($dos, 'B3')]);
    }

    public function test_rellenos_originales_incluso_rojos_se_recuperan_y_lo_no_anotado_no_cambia(): void
    {
        $original = $this->guardar($this->libro());
        $ruta = $this->anotar($original, [$this->error('B2'), $this->error('C2'), $this->error('A2')]);

        for ($i = 0; $i < 3; $i++) {
            $ruta = $this->anotar($ruta, [$this->error('C2', "r{$i}")]);
        }

        self::assertSame('solid FFC7CE', $this->relleno($ruta, 'B2'), 'Rojo legítimo.');
        self::assertNull($this->comentario($ruta, 'B2'));
        $ruta = $this->anotar($ruta, []);
        self::assertSame('solid FFFF00', $this->relleno($ruta, 'C2'));

        $a = IOFactory::load($original)->getSheetByName('D');
        $b = IOFactory::load($ruta)->getSheetByName('D');

        foreach ($a->getCoordinates() as $celda) {
            self::assertSame($a->getStyle($celda)->getHashCode(), $b->getStyle($celda)->getHashCode(), "Estilo {$celda}");
            self::assertSame($a->getCell($celda)->getValue(), $b->getCell($celda)->getValue(), "Valor o fórmula {$celda}");
            self::assertSame($this->comentario($original, $celda), $this->comentario($ruta, $celda), "Comentario {$celda}");
        }

        self::assertSame('"1,2"', $b->getCell('A4')->getDataValidation()->getFormula1());
        self::assertSame(
            IOFactory::load($original)->getSheetByName('INFO')->toArray(null, false, false, true),
            IOFactory::load($ruta)->getSheetByName('INFO')->toArray(null, false, false, true)
        );
    }

    public function test_comentarios_oficiales_y_del_usuario_nunca_se_modifican(): void
    {
        $uno = $this->anotar($this->guardar($this->libro()), [$this->error('A1'), $this->error('D2')]);
        self::assertSame(['solid FFC7CE', 'Obligatorio, numérico (4).'], [$this->relleno($uno, 'A1'), $this->comentario($uno, 'A1')]);
        self::assertSame(['solid FFC7CE', 'nota del usuario'], [$this->relleno($uno, 'D2'), $this->comentario($uno, 'D2')]);

        $dos = $this->anotar($uno, []);
        self::assertSame(['none ', 'Obligatorio, numérico (4).'], [$this->relleno($dos, 'A1'), $this->comentario($dos, 'A1')]);
        self::assertSame(['none ', 'nota del usuario'], [$this->relleno($dos, 'D2'), $this->comentario($dos, 'D2')]);
    }

    public function test_si_el_usuario_edita_el_comentario_o_cambia_el_color_se_conservan(): void
    {
        $libro = IOFactory::load($this->anotar($this->guardar($this->libro()), [$this->error('A2'), $this->error('A3')]));
        $hoja = $libro->getSheetByName('D');
        $hoja->getComment('A2')->getText()->createTextRun(' - lo reviso mañana');
        $this->rellenar($hoja, 'A3', '00FF00');

        $dos = $this->anotar($this->guardar($libro), []);
        self::assertSame('m - lo reviso mañana', $this->comentario($dos, 'A2'));
        self::assertSame('none ', $this->relleno($dos, 'A2'));
        self::assertSame(['solid 00FF00', null], [$this->relleno($dos, 'A3'), $this->comentario($dos, 'A3')]);
        self::assertSame('m - lo reviso mañana', $this->comentario($this->anotar($dos, []), 'A2'), 'Desde entonces es del usuario.');
    }

    public function test_las_marcas_acompanan_a_la_celda_si_se_insertan_filas(): void
    {
        $libro = IOFactory::load($this->anotar($this->guardar($this->libro()), [$this->error('A3'), $this->error('D2')]));
        $libro->getSheetByName('D')->insertNewRowBefore(2, 2);

        $dos = $this->anotar($this->guardar($libro), []);
        self::assertSame(['none ', null], [$this->relleno($dos, 'A5'), $this->comentario($dos, 'A5')]);
        // PhpSpreadsheet no desplaza nombres definidos absolutos (Excel sí): aquí solo se
        // comprueba que sin certeza no se toca nada.
        self::assertSame('nota del usuario', $this->comentario($dos, 'D4'));
    }

    public function test_nunca_se_elimina_una_hoja_que_el_sistema_no_reconoce_como_suya(): void
    {
        // Rango del sistema movido a una hoja oficial.
        $libro = $this->libro();
        $libro->addNamedRange(new NamedRange('_SNIES_HOJA_ERRORES', $libro->getSheetByName('D'), '$A$1'));
        self::assertSame(['D', 'INFO', 'Errores'], IOFactory::load($this->anotar($this->guardar($libro), []))->getSheetNames());

        // Hojas del usuario con nombre parecido, sin la marca.
        $libro = $this->libro();
        $libro->createSheet()->setTitle('Errores 1')->setCellValue('A1', 'mío');
        $ruta = $this->anotar($this->anotar($this->guardar($libro), []), []);
        self::assertSame(['D', 'INFO', 'Errores 1', 'Errores'], IOFactory::load($ruta)->getSheetNames());
        self::assertSame('mío', IOFactory::load($ruta)->getSheetByName('Errores 1')->getCell('A1')->getValue());
    }

    /** Archivos anotados antes de este cambio: sin marca no hay certeza, así que no se limpian. */
    public function test_anotaciones_sin_marca_del_sistema_se_conservan(): void
    {
        $libro = $this->libro();
        $this->rellenar($libro->getSheetByName('D'), 'A2', 'FFC7CE');
        $libro->getSheetByName('D')->getComment('A2')->getText()->createTextRun('El campo obligatorio A está vacío.');
        $ruta = $this->anotar($this->guardar($libro), []);

        self::assertSame(['solid FFC7CE', 'El campo obligatorio A está vacío.'], [$this->relleno($ruta, 'A2'), $this->comentario($ruta, 'A2')]);
    }
}
