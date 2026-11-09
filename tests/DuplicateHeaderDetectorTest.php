<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;

/** Sprint de seguridad "Corrección de IDOR, fuerza bruta, columnas duplicadas y encabezados repetidos", Hallazgo 3. */
class DuplicateHeaderDetectorTest extends TestCase
{
    private function hojasCrudas(string $nombreHoja, array $encabezados): array
    {
        return [$nombreHoja => ['headers' => $encabezados, 'rows' => []]];
    }

    // 1. Dos encabezados idénticos.
    public function test_dos_encabezados_identicos_generan_un_error(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', 'NOMBRE', 'CODIGO'])
        );

        self::assertCount(1, $errores);
        self::assertSame('STRUCTURE_DUPLICATE_HEADER', $errores[0]->code);
        self::assertSame('H', $errores[0]->sheet);
        self::assertSame(1, $errores[0]->row);
    }

    // 2. Tres encabezados idénticos.
    public function test_tres_encabezados_identicos_generan_dos_errores(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', 'NOMBRE', 'CODIGO', 'CODIGO'])
        );

        self::assertCount(2, $errores, 'Tres apariciones del mismo encabezado deben generar dos errores (cada repetición extra contra la primera real).');
        self::assertSame('C', $errores[0]->cell[0] ?? null, 'La primera repetición debe apuntar a la 3ra columna (C).');
    }

    // 3. Encabezados duplicados separados por otras columnas.
    public function test_duplicados_separados_por_otras_columnas_se_detectan(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', 'NOMBRE', 'FECHA', 'VALOR', 'CODIGO'])
        );

        self::assertCount(1, $errores);
        self::assertStringContainsString('A', $errores[0]->message);
        self::assertStringContainsString('E', $errores[0]->message);
    }

    // 4. Encabezados diferentes: sin falsos positivos.
    public function test_encabezados_diferentes_no_generan_falsos_positivos(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', 'NOMBRE', 'FECHA', 'VALOR'])
        );

        self::assertCount(0, $errores);
    }

    // 5. Columnas vacías: nunca se consideran duplicadas entre sí.
    public function test_columnas_con_encabezado_vacio_nunca_son_duplicadas(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', '', null, '', 'NOMBRE'])
        );

        self::assertCount(0, $errores, 'Varias columnas sin encabezado (vacío o nulo) nunca deben reportarse como duplicadas entre sí.');
    }

    // 6. Duplicados en hojas distintas: independencia total.
    public function test_duplicados_en_hojas_distintas_son_independientes(): void
    {
        $hojas = [
            'HOJA_A' => ['headers' => ['CODIGO', 'CODIGO'], 'rows' => []],
            'HOJA_B' => ['headers' => ['CODIGO', 'NOMBRE'], 'rows' => []], // no duplicado aquí
        ];

        $errores = (new DuplicateHeaderDetector())->detectar($hojas);

        self::assertCount(1, $errores, 'Solo HOJA_A tiene un duplicado real; HOJA_B no debe generar ningún error.');
        self::assertSame('HOJA_A', $errores[0]->sheet);
    }

    public function test_el_mismo_nombre_de_columna_en_hojas_distintas_no_es_duplicado(): void
    {
        $hojas = [
            'HOJA_A' => ['headers' => ['CODIGO', 'NOMBRE'], 'rows' => []],
            'HOJA_B' => ['headers' => ['CODIGO', 'NOMBRE'], 'rows' => []],
        ];

        $errores = (new DuplicateHeaderDetector())->detectar($hojas);

        self::assertCount(0, $errores, 'El mismo nombre de columna puede repetirse legítimamente ENTRE hojas distintas (p. ej. CODIGO_PROYECTO en varias hojas de relación) — solo DENTRO de la misma hoja es un problema.');
    }

    // 7. Se reportan las letras REALES de ambas columnas.
    public function test_se_reportan_las_letras_reales_de_ambas_columnas(): void
    {
        // B y D, como pide explícitamente el encargo.
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['X', 'CODIGO', 'Y', 'CODIGO'])
        );

        self::assertCount(1, $errores);
        self::assertStringContainsString('B', $errores[0]->message);
        self::assertStringContainsString('D', $errores[0]->message);
        self::assertSame('D1', $errores[0]->cell);
    }

    // Columna > Z (letra compuesta): confirma que la conversión de posición sigue siendo correcta.
    public function test_columnas_mas_alla_de_z_usan_letras_compuestas(): void
    {
        $encabezados = array_fill(0, 26, 'RELLENO'); // A..Z, cada una distinta entre sí sería lo ideal, pero para esta prueba basta con que la posición 26 (AA) y 27 (AB) se calculen bien.
        $encabezados[0] = 'UNICO_A';
        for ($i = 1; $i < 26; $i++) { $encabezados[$i] = 'RELLENO_' . $i; }
        $encabezados[26] = 'CODIGO'; // columna AA (índice 26)
        $encabezados[27] = 'CODIGO'; // columna AB (índice 27), duplicado real

        $errores = (new DuplicateHeaderDetector())->detectar($this->hojasCrudas('H', $encabezados));

        self::assertCount(1, $errores);
        self::assertStringContainsString('AA', $errores[0]->message);
        self::assertStringContainsString('AB', $errores[0]->message);
    }

    // Mayúsculas distintas: EXACTA (sensible a mayúsculas) — ver el docblock de la clase para la justificación basada en evidencia.
    public function test_mayusculas_distintas_no_se_consideran_duplicadas(): void
    {
        $errores = (new DuplicateHeaderDetector())->detectar(
            $this->hojasCrudas('H', ['CODIGO', 'codigo', 'Codigo'])
        );

        self::assertCount(0, $errores, 'Ver justificación en el docblock de la clase: la colisión real es por clave de array de PHP (sensible a mayúsculas), así que variantes de mayúsculas no causan la pérdida de datos que este hallazgo corrige.');
    }
}
