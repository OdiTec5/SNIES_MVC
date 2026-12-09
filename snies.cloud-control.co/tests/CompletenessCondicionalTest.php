<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\CompletenessValidator;

/**
 * Sprint 3B — obligatoriedad condicional por fila en CompletenessValidator.
 * Sin BD. Cubre también que el comportamiento NO condicional sigue igual.
 */
class CompletenessCondicionalTest extends TestCase
{
    private function definicion(): array
    {
        return ['sheets' => [[
            'name' => 'HOJA',
            'columns' => [
                ['name' => 'CONTROL', 'required' => true],
                // `required` original = true; la condición decide por fila.
                ['name' => 'DEPENDIENTE', 'required' => true, 'required_when' => ['column' => 'CONTROL', 'in' => ['S']]],
                ['name' => 'FIJO', 'required' => true],
                ['name' => 'OPCIONAL', 'required' => false],
            ],
        ]]];
    }

    /** @return list<array{0:string,1:?int,2:?string}> */
    private function errores(array $filas): array
    {
        $resultado = new PrevalidationResult();
        (new CompletenessValidator())->validate(['HOJA' => $filas], $this->definicion(), $resultado);

        return array_map(static fn ($e) => [$e->code, $e->row, $e->column], $resultado->errors());
    }

    private function fila(mixed $control, mixed $dependiente): array
    {
        return ['CONTROL' => $control, 'DEPENDIENTE' => $dependiente, 'FIJO' => 'x', 'OPCIONAL' => null];
    }

    public function test_condicion_cumplida_y_valor_vacio_genera_error_condicional_y_no_el_original(): void
    {
        self::assertSame(
            [['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 2, 'DEPENDIENTE']],
            $this->errores([$this->fila('S', '')])
        );
    }

    public function test_condicion_cumplida_y_valor_informado_no_genera_error(): void
    {
        self::assertSame([], $this->errores([$this->fila('S', 'CONV001')]));
    }

    public function test_condicion_no_cumplida_autoriza_el_vacio_sin_falso_error_original(): void
    {
        self::assertSame([], $this->errores([$this->fila('N', null)]));
        self::assertSame([], $this->errores([$this->fila('N', '   ')]));
    }

    public function test_control_vacio_solo_reporta_el_control_y_no_un_error_derivado(): void
    {
        self::assertSame([['COMPLETENESS_REQUIRED_EMPTY', 2, 'CONTROL']], $this->errores([$this->fila('', '')]));
    }

    public function test_control_invalido_no_genera_error_derivado(): void
    {
        self::assertSame([], $this->errores([$this->fila('X', '')]));
        self::assertSame([], $this->errores([$this->fila('s', '')]));
    }

    public function test_cero_es_un_valor_informado(): void
    {
        self::assertSame([], $this->errores([$this->fila('S', '0')]));
        self::assertSame([], $this->errores([$this->fila('S', 0)]));
    }

    public function test_cada_fila_se_evalua_independientemente_y_conserva_su_numero_real(): void
    {
        // Índices 0, 1, 3: la fila de Excel 4 (índice 2) era vacía y el adaptador la omitió.
        $filas = [0 => $this->fila('S', ''), 1 => $this->fila('N', ''), 3 => $this->fila('S', '')];

        self::assertSame(
            [
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 2, 'DEPENDIENTE'],
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 5, 'DEPENDIENTE'],
            ],
            $this->errores($filas)
        );
    }

    public function test_columnas_sin_condicion_conservan_el_comportamiento_original(): void
    {
        $fila = ['CONTROL' => 'N', 'DEPENDIENTE' => '', 'FIJO' => '', 'OPCIONAL' => ''];

        self::assertSame([['COMPLETENESS_REQUIRED_EMPTY', 2, 'FIJO']], $this->errores([$fila]));
    }

    public function test_mensaje_indica_el_campo_y_el_valor_de_control(): void
    {
        $resultado = new PrevalidationResult();
        (new CompletenessValidator())->validate(['HOJA' => [$this->fila('S', '')]], $this->definicion(), $resultado);

        self::assertSame('completitud', $resultado->errors()[0]->category);
        self::assertSame('El campo DEPENDIENTE es obligatorio cuando CONTROL es S.', $resultado->errors()[0]->message);
        self::assertSame('HOJA', $resultado->errors()[0]->sheet);
    }

    // ===================== Sprint 3D: coordenadas =====================

    public function test_con_mapa_el_error_condicional_y_el_original_llevan_la_celda_fisica(): void
    {
        // Archivo físico: A=CONTROL, B sin encabezado, C=DEPENDIENTE, D=FIJO, E=OPCIONAL.
        $mapa = MapaColumnas::desdeHojasCrudas(['HOJA' => ['headers' => ['CONTROL', null, 'DEPENDIENTE', 'FIJO', 'OPCIONAL'], 'rows' => []]]);
        $filas = [0 => $this->fila('S', ''), 3 => ['CONTROL' => 'N', 'DEPENDIENTE' => '', 'FIJO' => '', 'OPCIONAL' => '']];

        $resultado = new PrevalidationResult();
        (new CompletenessValidator($mapa))->validate(['HOJA' => $filas], $this->definicion(), $resultado);

        self::assertSame(
            [
                ['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 2, 'DEPENDIENTE', 'C2'],
                // INC-001: el error original también señala su celda física.
                ['COMPLETENESS_REQUIRED_EMPTY', 5, 'FIJO', 'D5'],
            ],
            array_map(static fn ($e) => [$e->code, $e->row, $e->column, $e->cell], $resultado->errors())
        );
    }

    public function test_sin_mapa_el_error_condicional_no_lleva_celda(): void
    {
        $resultado = new PrevalidationResult();
        (new CompletenessValidator())->validate(['HOJA' => [$this->fila('S', '')]], $this->definicion(), $resultado);

        self::assertNull($resultado->errors()[0]->cell);
    }

    public function test_columna_dependiente_ausente_del_archivo_no_se_reporta_aqui(): void
    {
        self::assertSame([], $this->errores([['CONTROL' => 'S', 'FIJO' => 'x', 'OPCIONAL' => null]]));
    }
}
