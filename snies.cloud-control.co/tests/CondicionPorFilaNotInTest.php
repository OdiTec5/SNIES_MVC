<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Validators\CondicionPorFila;

/**
 * Sprint 6.3 — operador `not_in` con `dominio` en CondicionPorFila. Sin BD.
 * Distingue valor válido distinto del conjunto, control vacío y control inválido.
 */
class CondicionPorFilaNotInTest extends TestCase
{
    private const NIT = ['column' => 'ID_TIPO_DOCUMENTO', 'not_in' => ['NT'], 'dominio' => ['CC', 'DE', 'CE', 'PS', 'NT']];
    private const PAIS = ['column' => 'ID_PAIS_INSTITUCION_ESTUDIO', 'not_in' => ['170'], 'dominio' => '/^[0-9]{1,3}$/'];

    private function cumple(array $condicion, mixed $valor): bool
    {
        return CondicionPorFila::cumple($condicion, [$condicion['column'] => $valor]);
    }

    public function test_valor_valido_distinto_del_conjunto_cumple(): void
    {
        foreach (['CC', 'DE', 'CE', 'PS'] as $valor) {
            self::assertTrue($this->cumple(self::NIT, $valor), $valor);
        }

        self::assertTrue($this->cumple(self::PAIS, '032'));
        self::assertTrue($this->cumple(self::PAIS, '840'));
        self::assertTrue($this->cumple(self::PAIS, 32), 'Un entero se compara por su texto.');
    }

    public function test_valor_del_conjunto_no_cumple(): void
    {
        self::assertFalse($this->cumple(self::NIT, 'NT'));
        self::assertFalse($this->cumple(self::PAIS, '170'));
        self::assertFalse($this->cumple(self::PAIS, 170));
    }

    public function test_control_vacio_no_cumple(): void
    {
        foreach ([null, '', '   ', "\u{00A0}"] as $valor) {
            self::assertFalse($this->cumple(self::NIT, $valor));
            self::assertFalse($this->cumple(self::PAIS, $valor));
        }

        self::assertFalse(CondicionPorFila::cumple(self::PAIS, []), 'Columna de control ausente.');
    }

    public function test_control_invalido_no_cumple(): void
    {
        foreach (['cc', ' CC', 'CC ', 'XX', 'NIT'] as $valor) {
            self::assertFalse($this->cumple(self::NIT, $valor), "'{$valor}'");
        }

        foreach (['ABC', '1700', ' 170', '170 ', '17.0', '-32'] as $valor) {
            self::assertFalse($this->cumple(self::PAIS, $valor), "'{$valor}'");
        }

        self::assertFalse($this->cumple(self::PAIS, 32.0), 'Un decimal nunca activa una condición.');
    }

    public function test_sin_dominio_basta_un_valor_informado_distinto(): void
    {
        $condicion = ['column' => 'X', 'not_in' => ['A']];

        self::assertTrue($this->cumple($condicion, 'B'));
        self::assertFalse($this->cumple($condicion, 'A'));
        self::assertFalse($this->cumple($condicion, ' '));
    }

    public function test_in_conserva_la_comparacion_exacta(): void
    {
        $condicion = ['column' => 'F', 'in' => ['1', '8']];

        self::assertTrue($this->cumple($condicion, '1'));
        self::assertTrue($this->cumple($condicion, 8));
        self::assertFalse($this->cumple($condicion, '01'));
        self::assertFalse($this->cumple($condicion, ' 1'));
        self::assertFalse($this->cumple($condicion, '9'));
    }

    public function test_condicion_mal_formada_se_rechaza(): void
    {
        foreach ([
            ['column' => 'X', 'in' => ['A'], 'not_in' => ['B']],
            ['column' => 'X', 'not_in' => []],
            ['column' => 'X', 'not_in' => ['A'], 'dominio' => '/(/'],
            ['column' => 'X', 'not_in' => ['A'], 'dominio' => 5],
            ['not_in' => ['A']],
        ] as $condicion) {
            try {
                CondicionPorFila::cumple($condicion, ['X' => 'B']);
                self::fail('Debió rechazarse: ' . json_encode($condicion));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    // ===================== Cierre 6.3: `vacia`, `todas` y descripción =====================

    private const COMPUESTA = ['todas' => [
        ['column' => 'IES', 'vacia' => true],
        ['column' => 'NIVEL', 'in' => ['1', '2', '3', '4', '5', '6', '7', '8', '9', '11']],
    ]];

    public function test_vacia_usa_el_criterio_unico_de_vacio(): void
    {
        $vacia = ['column' => 'IES', 'vacia' => true];

        foreach ([null, '', '  ', "\u{00A0}"] as $valor) {
            self::assertTrue(CondicionPorFila::cumple($vacia, ['IES' => $valor]));
        }
        foreach (['0', 0, '1101', 'X'] as $valor) {
            self::assertFalse(CondicionPorFila::cumple($vacia, ['IES' => $valor]));
        }
        self::assertFalse(CondicionPorFila::cumple($vacia, []), 'Columna ausente: no se evalúa.');
    }

    public function test_todas_exige_que_se_cumplan_todas_las_partes(): void
    {
        self::assertTrue(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => '', 'NIVEL' => '3']));
        self::assertTrue(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => null, 'NIVEL' => 11]));
        self::assertFalse(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => '', 'NIVEL' => '10']));
        self::assertFalse(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => '', 'NIVEL' => '']));
        self::assertFalse(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => '', 'NIVEL' => '03']));
        self::assertFalse(CondicionPorFila::cumple(self::COMPUESTA, ['IES' => '1101', 'NIVEL' => '3']));
        self::assertFalse(CondicionPorFila::cumple(self::COMPUESTA, ['NIVEL' => '3']));
    }

    public function test_todas_admite_los_demas_operadores(): void
    {
        $mixta = ['todas' => [
            ['column' => 'A', 'not_in' => ['NT'], 'dominio' => ['CC', 'NT']],
            ['column' => 'B', 'in' => ['S']],
        ]];

        self::assertTrue(CondicionPorFila::cumple($mixta, ['A' => 'CC', 'B' => 'S']));
        self::assertFalse(CondicionPorFila::cumple($mixta, ['A' => 'NT', 'B' => 'S']));
        self::assertFalse(CondicionPorFila::cumple($mixta, ['A' => 'CC', 'B' => 'N']));
        self::assertSame('A', CondicionPorFila::columnaDeControl($mixta));
    }

    public function test_describir_conserva_el_texto_previo_y_describe_las_compuestas(): void
    {
        self::assertSame('CONTROL es S', CondicionPorFila::describir(['column' => 'CONTROL', 'in' => ['S']], ['CONTROL' => 'S']));
        self::assertSame('ID_TIPO_DOCUMENTO es CC', CondicionPorFila::describir(['column' => 'ID_TIPO_DOCUMENTO', 'not_in' => ['NT']], ['ID_TIPO_DOCUMENTO' => 'CC']));
        self::assertSame('IES está vacío y NIVEL es 3', CondicionPorFila::describir(self::COMPUESTA, ['IES' => '', 'NIVEL' => '3']));
    }

    public function test_compuestas_mal_formadas_se_rechazan(): void
    {
        foreach ([
            ['todas' => []],
            ['todas' => 'x'],
            ['todas' => [['column' => 'A', 'in' => ['1']]], 'column' => 'B'],
            ['todas' => ['a' => ['column' => 'A', 'in' => ['1']]]],
            ['column' => 'A', 'vacia' => false],
            ['column' => 'A', 'vacia' => true, 'in' => ['1']],
            ['vacia' => true],
        ] as $condicion) {
            try {
                CondicionPorFila::cumple($condicion, ['A' => '', 'B' => '']);
                self::fail('Debió rechazarse: ' . json_encode($condicion));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
