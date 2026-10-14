<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Extrae la obligatoriedad REAL de las columnas de una plantilla oficial,
 * a partir del comentario de Excel asociado a cada celda de encabezado
 * (fila 1), en vez de que un desarrollador la decida por suposición.
 *
 * Hallazgo real (Sprint 4H.2, plantilla oficial "Inscritos", archivo real
 * de las cargas #105/#106): cada encabezado de la hoja `INSCRITO` tiene un
 * comentario de Excel con su descripción. Cuando la columna es obligatoria,
 * el comentario empieza con la palabra "Obligatorio" — aunque el archivo
 * real la escribe con DOS ortografías distintas ("Obligatorio" en
 * ID_SEXO_BIOLOGICO, "Obligatario" —con A— en las demás), por eso la
 * detección usa una coincidencia de subcadena tolerante ("obligator"),
 * no una comparación exacta de una sola grafía. Cuando la columna es
 * opcional, el comentario simplemente describe el tipo/longitud, sin esa
 * palabra. Ejemplos reales observados:
 *
 *   NUM_DOCUMENTO:    "Obligatario, alfanumérico (30).\nNúmero del..."      -> obligatorio
 *   SEGUNDO_NOMBRE:   "Alfabético (150).\nSegundo o más nombres..."          -> opcional
 *
 * Una columna SIN comentario no se asume obligatoria ni opcional por
 * defecto "a favor" de ninguna de las dos — se reporta `null` para que
 * quien construya la definición decida con esa información explícita,
 * en vez de que este lector invente una regla para el caso ausente.
 *
 * Esta clase es de USO OFFLINE/manual (p. ej. desde un script de
 * auditoría), para construir o verificar las definiciones estáticas de
 * `servicio/Prevalidacion/Definiciones/`. NO se invoca en el flujo de
 * prevalidación en tiempo real: las definiciones siguen siendo arrays PHP
 * estáticos (ver DefinicionesPorPlantilla), consistente con la
 * arquitectura "solución temporal" ya documentada ahí. Ligarla al flujo
 * en vivo acoplaría cada prevalidación a la existencia de un archivo
 * físico específico en disco, algo que no se pidió ni se diseñó aquí.
 */
class PlantillaMetadataReader
{
    /**
     * @return array<string, array{comentario: ?string, required: ?bool}>
     */
    public function leerObligatoriedadDeEncabezados(string $filePath, string $nombreHoja): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName($nombreHoja);

        if ($sheet === null) {
            throw new ExcelReadException("La hoja \"{$nombreHoja}\" no existe en el archivo.");
        }

        $encabezados = $sheet->toArray(null, true, true, true)[1] ?? [];
        $comentarios = $sheet->getComments();
        $metadata = [];

        foreach ($encabezados as $columnaLetra => $nombreColumna) {
            if ($nombreColumna === null || $nombreColumna === '') {
                continue;
            }

            $coordenada = $columnaLetra . '1';
            $comentario = isset($comentarios[$coordenada]) ? $comentarios[$coordenada]->getText()->getPlainText() : null;

            $metadata[(string) $nombreColumna] = [
                'comentario' => $comentario,
                'required' => $comentario === null ? null : $this->pareceObligatorio($comentario),
            ];
        }

        return $metadata;
    }

    private function pareceObligatorio(string $comentario): bool
    {
        // "obligat" (no "obligator"): el archivo real usa DOS ortografías
        // distintas para la misma palabra ("Obligatorio" y "Obligatario",
        // con A) que solo comparten el prefijo hasta "obligat" — divergen
        // justo después ("-orio" vs "-ario"). Ver docblock de la clase.
        return stripos($comentario, 'obligat') === 0;
    }
}
