<?php

declare(strict_types=1);

namespace Tests;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelReader;

/**
 * Sprint 6.1: el color de una celda lo decide el hallazgo más grave (error
 * sobre advertencia), nunca el orden en que llegaron, y la limpieza
 * sucesiva restaura los colores originales y respeta lo del usuario.
 */
class ExcelAnnotatorSeveridadTest extends TestCase
{
    private const ROJO = 'FFC7CE';

    private const AMARILLO = 'FFEB9C';

    private array $archivos = [];

    protected function tearDown(): void
    {
        foreach ($this->archivos as $ruta) {
            @unlink($ruta);
        }
    }

    private function ruta(): string
    {
        return $this->archivos[] = sys_get_temp_dir() . '/snies_phpunit_severidad_' . uniqid('', true) . '.xlsx';
    }

    private function base(): string
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('D');
        $hoja->fromArray([['A', 'B', 'C', 'D'], [1, 2, 3, 4], [5, 6, 7, 8]], null, 'A1', true);
        $hoja->getStyle('C2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('00B0F0'); // color del usuario
        $hoja->getComment('D2')->getText()->createTextRun('nota del usuario');
        $info = $libro->createSheet()->setTitle('INFO');
        $info->fromArray([['Información de Control. No editar, mover o eliminar esta hoja.'], ['Nombre de la Plantilla', 'X'], ['Descripción', 'X'], ['Código de la Plantilla', 7]]);
        $ruta = $this->ruta();
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    private function h(string $tipo, string $celda, string $mensaje): array
    {
        return ['tipo' => $tipo, 'codigo' => strtoupper($tipo), 'categoria' => 'c', 'hoja' => 'D', 'fila' => (int) substr($celda, 1), 'celda' => $celda, 'mensaje' => $mensaje];
    }

    private function anotar(string $origen, array $detalles): string
    {
        $destino = $this->ruta();
        (new ExcelAnnotator())->anotar($origen, $detalles, $destino);

        return $destino;
    }

    private function color(string $ruta, string $celda): string
    {
        $f = IOFactory::load($ruta)->getSheetByName('D')->getStyle($celda)->getFill();

        return $f->getFillType() === Fill::FILL_SOLID ? $f->getStartColor()->getRGB() : 'sin relleno';
    }

    private function comentario(string $ruta, string $celda): ?string
    {
        $c = IOFactory::load($ruta)->getSheetByName('D')->getComments()[$celda] ?? null;

        return $c?->getText()->getPlainText();
    }

    public function test_prioridad_de_color_independiente_del_orden(): void
    {
        $base = $this->base();
        $errorLuegoAdvertencia = $this->anotar($base, [$this->h('error', 'A2', 'E1'), $this->h('advertencia', 'A2', 'W1')]);
        $advertenciaLuegoError = $this->anotar($base, [$this->h('advertencia', 'A2', 'W1'), $this->h('error', 'A2', 'E1')]);
        $soloAdvertencia = $this->anotar($base, [$this->h('advertencia', 'B2', 'W1'), $this->h('advertencia', 'B2', 'W2')]);

        self::assertSame(self::ROJO, $this->color($errorLuegoAdvertencia, 'A2'));
        self::assertSame(self::ROJO, $this->color($advertenciaLuegoError, 'A2'));
        self::assertSame(self::AMARILLO, $this->color($soloAdvertencia, 'B2'));

        // Todos los mensajes se conservan, errores primero, sin depender del orden de llegada.
        self::assertSame("E1\nW1", $this->comentario($errorLuegoAdvertencia, 'A2'));
        self::assertSame("E1\nW1", $this->comentario($advertenciaLuegoError, 'A2'));
        self::assertSame("W1\nW2", $this->comentario($soloAdvertencia, 'B2'));
    }

    public function test_ciclo_corregir_error_mantiene_advertencia_y_luego_limpia_todo(): void
    {
        $base = $this->base();
        $wb = IOFactory::load($base);
        $original = $wb->getSheetByName('D')->getStyle('C2')->getFill()->getHashCode();

        // 1) Error y advertencia en A2; advertencia sobre la celda con color del usuario (C2); error sobre la nota del usuario (D2).
        $v1 = $this->anotar($base, [
            $this->h('advertencia', 'A2', 'W-A2'), $this->h('error', 'A2', 'E-A2'),
            $this->h('advertencia', 'C2', 'W-C2'), $this->h('error', 'D2', 'E-D2'),
        ]);
        self::assertSame(self::ROJO, $this->color($v1, 'A2'));
        self::assertSame(self::AMARILLO, $this->color($v1, 'C2'));
        self::assertSame(self::ROJO, $this->color($v1, 'D2'));
        self::assertSame('nota del usuario', $this->comentario($v1, 'D2'), 'El comentario del usuario no se toca.');

        // 2) El usuario corrige el error de A2; queda solo la advertencia (el sistema reanota sobre el archivo anotado).
        $v2 = $this->anotar($v1, [$this->h('advertencia', 'A2', 'W-A2'), $this->h('advertencia', 'C2', 'W-C2')]);
        self::assertSame(self::AMARILLO, $this->color($v2, 'A2'), 'Corregido el error, la advertencia queda en amarillo.');
        self::assertSame('W-A2', $this->comentario($v2, 'A2'));
        self::assertSame('sin relleno', $this->color($v2, 'D2'));
        self::assertSame('nota del usuario', $this->comentario($v2, 'D2'));

        // 3) Todo corregido: colores originales, sin comentarios del sistema, nota del usuario intacta.
        $v3 = $this->anotar($v2, []);
        self::assertSame('sin relleno', $this->color($v3, 'A2'));
        self::assertNull($this->comentario($v3, 'A2'));
        self::assertSame($original, IOFactory::load($v3)->getSheetByName('D')->getStyle('C2')->getFill()->getHashCode(), 'Color del usuario restaurado.');
        self::assertSame('nota del usuario', $this->comentario($v3, 'D2'));

        foreach ([$v1, $v2, $v3] as $ruta) {
            $libro = IOFactory::load($ruta);
            self::assertSame(['D', 'INFO', 'Errores'], $libro->getSheetNames(), 'Una única hoja Errores e INFO intacta.');
            self::assertSame(['Tipo', 'Código', 'Categoría', 'Hoja', 'Fila', 'Celda', 'Columna/Campo', 'Mensaje', 'Valor actual'], $libro->getSheetByName('Errores')->rangeToArray('A1:I1')[0]);
            self::assertSame(['D', 'INFO'], array_keys((new ExcelReader())->read($ruta)), 'El motor no lee la hoja Errores al recargar.');
            self::assertSame('Código de la Plantilla', $libro->getSheetByName('INFO')->getCell('A4')->getValue());
        }
    }

    public function test_advertencia_general_sin_celda_solo_en_hoja_errores(): void
    {
        $general = ['tipo' => 'advertencia', 'codigo' => 'ADV_PERIODO_ABIERTO_HECAA', 'categoria' => 'contexto_externo', 'hoja' => 'D',
            'fila' => null, 'celda' => null, 'columna' => 'AÑO, SEMESTRE', 'campo' => 'AÑO, SEMESTRE', 'mensaje' => 'Verificar en HECAA-SNIES.'];
        $ruta = $this->anotar($this->base(), [$this->h('error', 'B3', 'E'), $general]);
        $libro = IOFactory::load($ruta);
        $filas = $libro->getSheetByName('Errores')->rangeToArray('A2:I3');

        self::assertSame(['error', 'advertencia'], array_column($filas, 0));
        self::assertSame([null, null], [$filas[1][4], $filas[1][5]], 'Sin fila ni celda inventadas.');
        self::assertSame(self::ROJO, $this->color($ruta, 'B3'));

        foreach (['A2', 'B2', 'A3', 'C3', 'D3'] as $celda) {
            self::assertArrayNotHasKey($celda, $libro->getSheetByName('D')->getComments());
        }
    }
}
