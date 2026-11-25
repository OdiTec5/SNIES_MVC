<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Validators\CondicionPorFila;

/**
 * Sprint 3B — evaluador genérico de condiciones por fila. Sin BD.
 */
class CondicionPorFilaTest extends TestCase
{
    private const CONDICION = ['column' => 'CONTROL', 'in' => ['S', '0']];

    public static function casosCumple(): array
    {
        return [
            'valor exacto' => ['S', true],
            'cero como texto es un valor' => ['0', true],
            'cero entero es un valor' => [0, true],
            'minúscula no coincide' => ['s', false],
            'espacio no se recorta' => [' S', false],
            'valor ajeno' => ['N', false],
            'vacío' => ['', false],
            'solo espacios' => ['   ', false],
            'null' => [null, false],
            'float nunca coincide' => [0.0, false],
            'bool nunca coincide' => [true, false],
        ];
    }

    #[DataProvider('casosCumple')]
    public function test_cumple_compara_exactamente_con_los_valores_declarados(mixed $valor, bool $esperado): void
    {
        self::assertSame($esperado, CondicionPorFila::cumple(self::CONDICION, ['CONTROL' => $valor, 'OTRA' => 'x']));
    }

    public function test_columna_de_control_ausente_no_cumple(): void
    {
        self::assertFalse(CondicionPorFila::cumple(self::CONDICION, ['OTRA' => 'S']));
    }

    public function test_la_posicion_de_la_columna_en_la_fila_no_importa(): void
    {
        self::assertTrue(CondicionPorFila::cumple(self::CONDICION, ['A' => 1, 'B' => 2, 'CONTROL' => 'S']));
        self::assertTrue(CondicionPorFila::cumple(self::CONDICION, ['CONTROL' => 'S', 'A' => 1]));
    }

    public static function vacios(): array
    {
        return [
            'null' => [null, true],
            'cadena vacía' => ['', true],
            'espacios' => ['  ', true],
            'cero texto' => ['0', false],
            'cero entero' => [0, false],
            'texto' => ['CONV001', false],
        ];
    }

    #[DataProvider('vacios')]
    public function test_esta_vacio_distingue_ausencia_del_valor_cero(mixed $valor, bool $esperado): void
    {
        self::assertSame($esperado, CondicionPorFila::estaVacio($valor));
    }

    public function test_condicion_mal_formada_se_rechaza_en_vez_de_no_exigir_en_silencio(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CondicionPorFila::cumple(['column' => 'CONTROL'], ['CONTROL' => 'S']);
    }

    public function test_valores_de_condicion_no_textuales_se_rechazan(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CondicionPorFila::cumple(['column' => 'CONTROL', 'in' => [1]], ['CONTROL' => '1']);
    }

    public function test_no_modifica_la_fila(): void
    {
        $fila = ['CONTROL' => ' S ', 'OTRA' => null];
        $copia = $fila;
        CondicionPorFila::cumple(self::CONDICION, $fila);

        self::assertSame($copia, $fila);
        self::assertSame('CONTROL', CondicionPorFila::columnaDeControl(self::CONDICION));
    }
}
