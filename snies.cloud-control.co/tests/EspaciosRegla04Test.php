<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\CondicionPorFila;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 4, regla 04: los espacios en blanco no son un error por sí solos y
 * la longitud cuenta solo los caracteres que no son espacio. Sin BD.
 */
class EspaciosRegla04Test extends TestCase
{
    /** @return list<array{0:string,1:string,2:?string}> código, columna, valor original */
    private function validar(array $fila, array $columnas): array
    {
        $resultado = (new PrevalidationEngine())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator())
            ->validate(['H' => [$fila]], ['sheets' => [['name' => 'H', 'columns' => $columnas]]]);

        return array_map(static fn ($e) => [$e->code, $e->column, $e->value], $resultado->errors());
    }

    public static function longitudes(): array
    {
        return [
            'JUAN' => ['JUAN', 4],
            'JUAN CARLOS' => ['JUAN CARLOS', 10],
            'MARÍA JOSÉ (tildes)' => ['MARÍA JOSÉ', 9],
            'DE LA CRUZ' => ['DE LA CRUZ', 8],
            'ABC 123' => ['ABC 123', 6],
            '00123 (ceros iniciales)' => ['00123', 5],
            '0' => ['0', 1],
            'puntuación y signos' => ['A-B, C.D/E #1!', 12],
            'tabulación y saltos de línea' => ["A\tB\nC\r\nD", 4],
            'espacio no separable U+00A0' => ["A\u{00A0}B", 2],
            'espacio ideográfico U+3000 y fino U+2009' => ["Ñ\u{3000}Ü\u{2009}Ç", 3],
            'multibyte (CJK y emoji)' => ['日本 😀', 3],
            'espacios al inicio y al final' => ['   JUAN   ', 4],
        ];
    }

    /** La longitud máxima se cumple exactamente con N caracteres útiles y falla con N+1. */
    #[DataProvider('longitudes')]
    public function test_longitud_cuenta_caracteres_sin_espacios(string $valor, int $longitud): void
    {
        self::assertSame([], $this->validar(['C' => $valor], [['name' => 'C', 'max_length' => $longitud]]), 'Justo en el límite');
        self::assertSame([['FORMAT_MAX_LENGTH', 'C', $valor]], $this->validar(['C' => $valor], [['name' => 'C', 'max_length' => $longitud - 1]]), 'Uno por debajo');
    }

    public function test_espacios_no_generan_error_y_el_valor_original_se_conserva(): void
    {
        foreach ([' JUAN', 'JUAN ', ' JUAN ', 'JUAN CARLOS', "JUAN\u{00A0}"] as $valor) {
            self::assertSame([], $this->validar(['C' => $valor], [['name' => 'C', 'required' => true, 'max_length' => 20]]), json_encode($valor));
        }

        // El error informa el valor tal como llegó, con sus espacios.
        self::assertSame([['FORMAT_MAX_LENGTH', 'C', ' ABCD ']], $this->validar(['C' => ' ABCD '], [['name' => 'C', 'max_length' => 3]]));
    }

    public function test_solo_espacios_es_vacio_y_cero_es_dato(): void
    {
        foreach (['   ', "\t\n", "\u{00A0}", "\u{3000} \u{2009}"] as $vacio) {
            self::assertTrue(CondicionPorFila::estaVacio($vacio), json_encode($vacio));
            self::assertSame([['COMPLETENESS_REQUIRED_EMPTY', 'C', $vacio]], $this->validar(['C' => $vacio], [['name' => 'C', 'required' => true]]), 'obligatorio');
            self::assertSame([], $this->validar(['C' => $vacio], [['name' => 'C', 'required' => false, 'max_length' => 1]]), 'opcional');
        }

        self::assertFalse(CondicionPorFila::estaVacio(0));

        foreach (['0', ' 0 '] as $dato) {
            self::assertFalse(CondicionPorFila::estaVacio($dato));
            self::assertSame([], $this->validar(['C' => $dato], [['name' => 'C', 'required' => true]]));
        }
    }

    public function test_condicional_obligatorio_con_solo_espacios_es_error(): void
    {
        $columnas = [['name' => 'CTRL'], ['name' => 'DEP', 'required_when' => ['column' => 'CTRL', 'in' => ['S']]]];

        self::assertSame([['COMPLETENESS_CONDITIONAL_REQUIRED_EMPTY', 'DEP', "\u{00A0} "]], $this->validar(['CTRL' => 'S', 'DEP' => "\u{00A0} "], $columnas));
        self::assertSame([], $this->validar(['CTRL' => 'N', 'DEP' => '  '], $columnas));
    }

    /** Las demás reglas siguen igual: los espacios no convierten en válido un valor inválido. */
    public function test_otras_reglas_se_conservan(): void
    {
        self::assertSame([['FORMAT_INVALID_TYPE', 'N', '12 3']], $this->validar(['N' => '12 3'], [['name' => 'N', 'type' => 'integer']]));
        self::assertSame([['FORMAT_INVALID_TYPE', 'F', ' 2026-13-01']], $this->validar(['F' => ' 2026-13-01'], [['name' => 'F', 'type' => 'date']]));
        // INC-004-C (D-C1, decisión del propietario): en las fechas de texto también se ignoran los
        // espacios exteriores (R04); el formato sigue siendo estricto y los espacios internos, error.
        self::assertSame([], $this->validar(['F' => ' 01/01/2000 '], [['name' => 'F', 'type' => 'date']]), 'Fecha con espacios exteriores: válida.');
        self::assertSame([['FORMAT_INVALID_TYPE', 'F', '01/01/ 2000']], $this->validar(['F' => '01/01/ 2000'], [['name' => 'F', 'type' => 'date']]), 'Espacio interno: error.');
        self::assertSame([['FORMAT_INVALID_VALUE', 'V', 'X']], $this->validar(['V' => 'X'], [['name' => 'V', 'allowed_values' => ['S', 'N']]]));
        self::assertSame([['FORMAT_INVALID_VALUE', 'V', ' S']], $this->validar(['V' => ' S'], [['name' => 'V', 'allowed_values' => ['S', 'N']]]), 'Valores permitidos: comparación exacta sin cambios.');
        self::assertSame([], $this->validar(['N' => ' 123 '], [['name' => 'N', 'type' => 'integer']]), 'integer ya admitía espacios exteriores.');
    }

    public function test_utf8_invalido_no_oculta_un_exceso_de_longitud(): void
    {
        self::assertSame([['FORMAT_MAX_LENGTH', 'C', "AB\xFF"]], $this->validar(['C' => "AB\xFF"], [['name' => 'C', 'max_length' => 2]]));
    }
}
