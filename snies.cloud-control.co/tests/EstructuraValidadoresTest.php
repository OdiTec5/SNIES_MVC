<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\StrictStructureValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;

/** INC-001 — StructureValidator y StrictStructureValidator con estructura oficial. Sin BD. */
class EstructuraValidadoresTest extends TestCase
{
    private function definicion(): array
    {
        return EstructuraOficialDefinicion::marcar(['sheets' => [[
            'name' => 'H', 'required' => false, 'columns' => [['name' => 'OBL', 'required' => true], ['name' => 'OPC', 'required' => false]],
        ]]], ['nombre' => 'Cursos', 'codigo' => '106']);
    }

    private function claves(object $validador, array $datos, ?array $definicion = null): array
    {
        $r = new PrevalidationResult();
        $validador->validate($datos, $definicion ?? $this->definicion(), $r);

        return array_map(static fn ($e) => "{$e->code}|{$e->sheet}|" . ($e->column ?? '-') . '|' . ($e->cell ?? '-'), $r->errors());
    }

    private function mapa(array $encabezados): MapaColumnas
    {
        return MapaColumnas::desdeHojasCrudas(['H' => ['headers' => $encabezados, 'rows' => []], 'INFO' => ['headers' => ['Información de Control'], 'rows' => []]]);
    }

    public function test_columnas_oficiales_se_exigen_con_y_sin_filas(): void
    {
        foreach ([[], [0 => ['OBL' => '1']]] as $filas) {
            self::assertSame(['STRUCTURE_MISSING_COLUMN|H|OPC|-'], $this->claves(new StructureValidator($this->mapa(['OBL'])), ['H' => $filas, 'INFO' => []]));
        }

        self::assertSame([], $this->claves(new StructureValidator($this->mapa(['OBL', 'OPC'])), ['H' => [], 'INFO' => []]));
        self::assertSame(
            ['STRUCTURE_MISSING_COLUMN|H|OBL|-', 'STRUCTURE_MISSING_COLUMN|H|OPC|-'],
            $this->claves(new StructureValidator($this->mapa([null, ''])), ['H' => [], 'INFO' => []]),
            'Hoja presente sin encabezados.'
        );
    }

    public function test_hojas_oficiales_e_info_se_exigen(): void
    {
        self::assertSame(['STRUCTURE_MISSING_SHEET|H|-|-', 'STRUCTURE_MISSING_SHEET|INFO|-|-'], $this->claves(new StructureValidator($this->mapa([])), []));
    }

    public function test_sin_marcas_y_sin_mapa_el_comportamiento_es_el_anterior(): void
    {
        $def = ['sheets' => [['name' => 'H', 'required' => false, 'columns' => [['name' => 'OBL', 'required' => true], ['name' => 'OPC', 'required' => false]]]]];

        self::assertSame([], $this->claves(new StructureValidator(), [], $def));
        self::assertSame([], $this->claves(new StructureValidator(), ['H' => []], $def));
        self::assertSame([], $this->claves(new StructureValidator(), ['H' => [['OBL' => '1']]], $def));
        self::assertSame(['STRUCTURE_MISSING_COLUMN|H|OBL|-'], $this->claves(new StructureValidator(), ['H' => [['OPC' => '1']]], $def));
        self::assertSame([], $this->claves(new StructureValidator($this->mapa(['OPC'])), ['H' => []], $def), 'Sin filas y sin must_exist no se exige nada.');
    }

    public function test_identidad_correcta_distinta_incompleta_y_ausente(): void
    {
        $datos = ['H' => [], 'INFO' => []];
        $v = fn (?array $id) => $this->claves(new StructureValidator($this->mapa(['OBL', 'OPC']), $id), $datos);

        self::assertSame([], $v(['nombre' => 'Cursos', 'codigo' => '106', 'control' => true]));
        self::assertSame([], $v(null), 'INFO ausente la reporta STRUCTURE_MISSING_SHEET.');

        foreach ([['Cursos', '999'], ['Otra', '106'], ['Consultoría', '102'], [null, '106'], ['Cursos', null]] as [$nombre, $codigo]) {
            self::assertSame(['STRUCTURE_TEMPLATE_IDENTITY_MISMATCH|INFO|-|-'], $v(['nombre' => $nombre, 'codigo' => $codigo]));
        }
    }

    public function test_columna_ajena_con_y_sin_filas_usa_la_celda_fisica(): void
    {
        $v = new StrictStructureValidator($this->mapa(['OBL', null, 'OPC', 'AJENA']));

        foreach ([[], [0 => ['OBL' => '1', 'OPC' => '1', 'AJENA' => 'x']]] as $filas) {
            self::assertSame(['STRUCTURE_UNEXPECTED_COLUMN|H|AJENA|D1'], $this->claves($v, ['H' => $filas, 'INFO' => []]));
        }
    }

    public function test_info_no_se_interpreta_como_tabla_y_otras_hojas_se_rechazan(): void
    {
        $datos = ['H' => [], 'INFO' => [['Información de Control' => 'Nombre', 'X' => 'y']], 'Errores' => [['A' => '1']], 'Hoja1' => [['A' => '1']]];

        self::assertSame(
            ['STRUCTURE_UNEXPECTED_SHEET|Errores|-|-', 'STRUCTURE_UNEXPECTED_SHEET|Hoja1|-|-'],
            $this->claves(new StrictStructureValidator($this->mapa(['OBL', 'OPC'])), $datos),
            'Una hoja titulada "Errores" que no generó el sistema no se beneficia de la excepción.'
        );
    }
}
