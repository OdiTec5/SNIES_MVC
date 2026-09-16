<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

/**
 * Transforma la estructura plana entregada por ExcelReader (encabezados +
 * filas posicionales) en el formato asociativo que espera
 * Servicio\Prevalidacion\PrevalidationEngine::validate():
 *
 *     ['HOJA' => [['COLUMNA' => valor, ...], ...], ...]
 *
 * No depende de PhpSpreadsheet ni de ningún validador: solo trabaja con
 * arrays planos. Esto mantiene al motor de prevalidación completamente
 * desacoplado de la librería de lectura de Excel — el motor nunca sabe
 * que PhpSpreadsheet existe.
 */
class ExcelToDataAdapter
{
    /**
     * @param array<string, array{headers: list<string>, rows: list<list<mixed>>}> $hojasCrudas
     * @return array<string, list<array<string, mixed>>>
     */
    public function adapt(array $hojasCrudas): array
    {
        $datos = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            $datos[$nombreHoja] = $this->adaptarHoja($hoja['headers'], $hoja['rows']);
        }

        return $datos;
    }

    /**
     * @param list<string> $encabezados
     * @param list<list<mixed>> $filas
     * @return list<array<string, mixed>>
     */
    private function adaptarHoja(array $encabezados, array $filas): array
    {
        $registros = [];

        foreach ($filas as $fila) {
            if ($this->filaVacia($fila)) {
                continue;
            }

            $registro = [];

            foreach ($encabezados as $indice => $encabezado) {
                if ($encabezado === null || $encabezado === '') {
                    continue;
                }

                $registro[(string) $encabezado] = $fila[$indice] ?? null;
            }

            $registros[] = $registro;
        }

        return $registros;
    }

    private function filaVacia(array $fila): bool
    {
        foreach ($fila as $valor) {
            if ($valor !== null && $valor !== '') {
                return false;
            }
        }

        return true;
    }
}
