<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\MapaColumnas;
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

    /**
     * Sprint 4, regla 04 (cambio funcional autorizado): los espacios al
     * inicio, al final o entre palabras ya no son un error por sí solos.
     * Antes estos tres casos esperaban FORMAT_UNNECESSARY_SPACES.
     */
    public function test_espacios_al_inicio_al_final_o_internos_no_generan_error(): void
    {
        foreach ([' Juan', 'Juan ', ' Juan ', 'Juan Carlos', "\tJuan\n"] as $valor) {
            self::assertSame(0, $this->validar($valor)->totalErrors(), json_encode($valor));
        }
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

    /**
     * Caso 6: el error debe traer hoja, fila, celda, columna, valor y mensaje.
     * Sprint 4: el error de referencia pasa a ser de tipo (un número en una
     * columna de texto), porque los espacios ya no generan error.
     */
    public function test_error_incluye_celda_calculada_correctamente(): void
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(['INSCRITO' => [['AÑO' => 2026, 'NOMBRE' => 123]]], $this->definicion(), $resultado);
        $error = $resultado->errors()[0];

        self::assertSame('FORMAT_INVALID_TYPE', $error->code);
        self::assertSame('INSCRITO', $error->sheet);
        self::assertSame(2, $error->row);
        self::assertSame('NOMBRE', $error->column);
        self::assertSame(123, $error->value);
        // NOMBRE es la 2a columna de la definición (AÑO=A, NOMBRE=B) -> B2.
        self::assertSame('B2', $error->cell);
    }

    /** La celda se calcula por la posición REAL en la fila, no por la posición en la definición. */
    public function test_celda_seis_columnas_usa_letra_correcta(): void
    {
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate(
            ['H' => [['A' => 'x', 'B' => 'x', 'C' => 'x', 'D' => 'x', 'E' => 'x', 'F' => 123]]],
            ['sheets' => [['name' => 'H', 'columns' => [['name' => 'F', 'type' => 'string']]]]],
            $resultado
        );

        self::assertSame('F2', $resultado->errors()[0]->cell);
    }

    // ===================== Sprint 3D: coordenadas con MapaColumnas =====================

    /** Archivo físico: A=AÑO, B sin encabezado, C=MOVILIDAD_POR_CONVENIO, D=NOMBRE. */
    private function datosConColumnaVacia(): array
    {
        return [
            'mapa' => MapaColumnas::desdeHojasCrudas(['H' => ['headers' => ['AÑO', null, 'MOVILIDAD_POR_CONVENIO', 'NOMBRE'], 'rows' => []]]),
            'definicion' => ['sheets' => [[
                'name' => 'H',
                'columns' => [
                    ['name' => 'AÑO'],
                    ['name' => 'MOVILIDAD_POR_CONVENIO', 'allowed_values' => ['S', 'N']],
                    ['name' => 'NOMBRE', 'max_length' => 3],
                ],
            ]]],
            // Como la entrega ExcelToDataAdapter: sin la columna B.
            // Sprint 4: AÑO lleva un número en una columna de texto (antes, un espacio).
            'datos' => ['H' => [1 => ['AÑO' => 2026, 'MOVILIDAD_POR_CONVENIO' => 'X', 'NOMBRE' => 'ABCD']]],
        ];
    }

    private function celdas(PrevalidationResult $resultado): array
    {
        return array_map(static fn ($e) => [$e->code, $e->column, $e->cell], $resultado->errors());
    }

    public function test_con_mapa_la_celda_es_la_posicion_fisica_real_aunque_haya_encabezados_vacios(): void
    {
        ['mapa' => $mapa, 'definicion' => $definicion, 'datos' => $datos] = $this->datosConColumnaVacia();
        $resultado = new PrevalidationResult();
        (new FormatValidator($mapa))->validate($datos, $definicion, $resultado);

        self::assertSame([
            ['FORMAT_INVALID_TYPE', 'AÑO', 'A3'],
            ['FORMAT_INVALID_VALUE', 'MOVILIDAD_POR_CONVENIO', 'C3'],
            ['FORMAT_MAX_LENGTH', 'NOMBRE', 'D3'],
        ], $this->celdas($resultado));
    }

    /**
     * Compatibilidad: sin mapa se conserva el cálculo anterior por posición
     * adaptada. Este caso DOCUMENTA su limitación conocida: con una columna
     * sin encabezado antes, la letra queda desplazada (B/C en vez de C/D).
     */
    public function test_sin_mapa_se_conserva_el_calculo_anterior_y_su_limitacion_documentada(): void
    {
        ['definicion' => $definicion, 'datos' => $datos] = $this->datosConColumnaVacia();
        $resultado = new PrevalidationResult();
        (new FormatValidator())->validate($datos, $definicion, $resultado);

        self::assertSame([
            ['FORMAT_INVALID_TYPE', 'AÑO', 'A3'],
            ['FORMAT_INVALID_VALUE', 'MOVILIDAD_POR_CONVENIO', 'B3'],
            ['FORMAT_MAX_LENGTH', 'NOMBRE', 'C3'],
        ], $this->celdas($resultado));
    }

    public function test_con_mapa_una_posicion_ambigua_no_recurre_a_la_posicion_adaptada(): void
    {
        $mapa = MapaColumnas::desdeHojasCrudas(['H' => ['headers' => ['NOMBRE', 'X', 'NOMBRE'], 'rows' => []]]);
        $resultado = new PrevalidationResult();
        (new FormatValidator($mapa))->validate(
            ['H' => [['NOMBRE' => 'ABCD']]],
            ['sheets' => [['name' => 'H', 'columns' => [['name' => 'NOMBRE', 'max_length' => 3]]]]],
            $resultado
        );

        self::assertSame([['FORMAT_MAX_LENGTH', 'NOMBRE', null]], $this->celdas($resultado));
    }

    public function test_el_mapa_no_cambia_codigos_ni_mensajes(): void
    {
        ['mapa' => $mapa, 'definicion' => $definicion, 'datos' => $datos] = $this->datosConColumnaVacia();
        $con = new PrevalidationResult();
        $sin = new PrevalidationResult();
        (new FormatValidator($mapa))->validate($datos, $definicion, $con);
        (new FormatValidator())->validate($datos, $definicion, $sin);

        $sinCelda = static fn (PrevalidationResult $r) => array_map(static function ($e) {
            $a = $e->toArray();
            unset($a['cell']);

            return $a;
        }, $r->errors());

        self::assertSame($sinCelda($sin), $sinCelda($con));
    }
}
