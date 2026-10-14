<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\Validators\FormatValidator;

/**
 * Sprint 4H.1 — diagnóstico real: FORMAT_UNNECESSARY_SPACES apareció para
 * SEGUNDO_NOMBRE en un archivo oficial real porque la celda contenía
 * literalmente un único carácter espacio (U+0020), invisible a simple
 * vista en Excel. Se confirmó, byte a byte, en cada etapa del pipeline
 * (PhpSpreadsheet -> ExcelReader -> ExcelToDataAdapter -> FormatValidator)
 * que el valor NO se altera en ningún punto: es un caso real, no un falso
 * positivo. Esta prueba fija ese comportamiento y el de la mejora de
 * información del error (celda + mensaje específico).
 */
class FormatValidatorTest extends TestCase
{
    private function definicion(): array
    {
        return [
            'sheets' => [
                [
                    'name' => 'INSCRITO',
                    'columns' => [
                        ['name' => 'AÑO', 'type' => 'integer'],
                        ['name' => 'NOMBRE', 'type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    private function validar(string $valorNombre): PrevalidationResult
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['INSCRITO' => [['AÑO' => 2026, 'NOMBRE' => $valorNombre]]],
            $this->definicion(),
            $resultado
        );

        return $resultado;
    }

    /** Caso 1: sin espacios → sin error. */
    public function test_valor_sin_espacios_no_genera_error(): void
    {
        $resultado = $this->validar('Juan');

        self::assertSame(0, $resultado->totalErrors());
    }

    /** Caso 2: espacio al inicio. */
    public function test_espacio_al_inicio_genera_error_con_mensaje_especifico(): void
    {
        $resultado = $this->validar(' Juan');

        self::assertSame(1, $resultado->totalErrors());
        $error = $resultado->errors()[0];
        self::assertSame('FORMAT_UNNECESSARY_SPACES', $error->code);
        self::assertSame('El campo NOMBRE contiene un espacio al inicio.', $error->message);
    }

    /** Caso 3: espacio al final. */
    public function test_espacio_al_final_genera_error_con_mensaje_especifico(): void
    {
        $resultado = $this->validar('Juan ');

        self::assertSame(1, $resultado->totalErrors());
        self::assertSame('El campo NOMBRE contiene un espacio al final.', $resultado->errors()[0]->message);
    }

    /** Espacio al inicio Y al final a la vez: mensaje distingue ambos lados. */
    public function test_espacio_al_inicio_y_al_final_genera_mensaje_combinado(): void
    {
        $resultado = $this->validar(' Juan ');

        self::assertSame('El campo NOMBRE contiene espacios al inicio y al final.', $resultado->errors()[0]->message);
    }

    /**
     * Caso 5 (el caso real diagnosticado, corregido en Sprint 4H.2): un
     * valor compuesto ÚNICAMENTE por un espacio — el mismo carácter
     * U+0020 confirmado en el archivo real, filas 3/6/20 de
     * INSCRITO/SEGUNDO_NOMBRE — ya NO genera FORMAT_UNNECESSARY_SPACES:
     * no hay ningún carácter visible que "formatear", equivale a estar
     * vacío (responsabilidad de CompletenessValidator, no de este
     * validador). Antes de esta corrección SÍ generaba un error aquí;
     * ese era exactamente el falso positivo reportado sobre la plantilla
     * real "Inscritos".
     */
    public function test_valor_compuesto_solo_por_espacios_no_genera_error_de_formato(): void
    {
        $resultado = $this->validar(' ');

        self::assertSame(0, $resultado->totalErrors());
    }

    /** Caso 6: el error debe traer hoja, fila, celda, columna, valor y mensaje. */
    public function test_error_incluye_celda_calculada_correctamente(): void
    {
        $resultado = $this->validar(' Juan');
        $error = $resultado->errors()[0];

        self::assertSame('INSCRITO', $error->sheet);
        self::assertSame(2, $error->row);
        self::assertSame('NOMBRE', $error->column);
        self::assertSame(' Juan', $error->value);
        // NOMBRE es la 2a columna de la definición (AÑO=A, NOMBRE=B) -> B2.
        self::assertSame('B2', $error->cell);
    }

    /** La celda se calcula por la posición REAL en la fila, no por la posición en la definición. */
    public function test_celda_seis_columnas_usa_letra_correcta(): void
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['H' => [['A' => 'x', 'B' => 'x', 'C' => 'x', 'D' => 'x', 'E' => 'x', 'F' => ' con espacio ']]],
            ['sheets' => [['name' => 'H', 'columns' => [['name' => 'F', 'type' => 'string']]]]],
            $resultado
        );

        self::assertSame('F2', $resultado->errors()[0]->cell);
    }
}
