<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Excel;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Servicio\PruebaLoggerService;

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
 * Tarea "Completar la preparación de las 52 plantillas": al auditar la
 * plantilla oficial real "Cupos proyectados y matrícula esperada" se
 * encontró una TERCERA redacción real, distinta de las dos ya
 * documentadas arriba: "Campo obligatario. Código SNIES del programa..."
 * — la palabra "obligat" no está al INICIO del comentario (hay un
 * prefijo "Campo " antes). La detección original exigía que apareciera
 * en la posición 0 exacta, lo que clasificaba esta columna como opcional
 * por error. Se corrige a una búsqueda de subcadena en cualquier
 * posición: revisado contra las plantillas reales ya auditadas
 * (Inscritos, Admitidos, Financiero, Participante, Cupos proyectados),
 * ningún comentario de columna OPCIONAL contiene la subcadena "obligat"
 * en ningún lugar, así que este cambio no introduce falsos positivos
 * conocidos — solo corrige el falso negativo real encontrado.
 *
 * Esta clase ya no es solo de uso offline/manual: desde la tarea
 * "Completar la preparación de las 52 plantillas" también la usa
 * `AutoDefinicionService` en el flujo real de prevalidación, para
 * derivar la obligatoriedad de una definición GENÉRICA cuando la
 * plantilla no tiene una definición curada en `DefinicionesPorPlantilla`
 * — ver el docblock de esa clase para el detalle de esa decisión.
 *
 * Sprint "Nuevas reglas de validación...", Regla 3: además de la
 * obligatoriedad, el mismo comentario real declara la longitud máxima
 * del campo entre paréntesis, siempre pegada a la palabra del tipo
 * ("alfanumérico (30)", "numérico(5)", "alfabético (1)"). Auditado
 * contra las 22 plantillas oficiales reales de Investigación,
 * Internacionalización, Extensión y Bienestar (358 comentarios con
 * palabra de tipo): el patrón "tipo(número)" apareció exactamente una
 * vez en 356 de ellos y dos veces (con el MISMO número en ambas, un
 * comentario con la frase repetida por error de captura del archivo
 * oficial) en los 2 restantes — nunca cero veces, nunca dos números
 * distintos. Por eso `extraerLongitudMaxima()` tomaba siempre la
 * PRIMERA coincidencia en ese caso (ambas concuerdan, no es ambiguo,
 * solo redundante). Un comentario de fecha como "tipo fecha (dd/mm/aaaa
 * o dd-mm-aaaa)" nunca coincide (el grupo capturado exige solo dígitos y
 * está anclado a una palabra de tipo alfanumérico/alfabético/numérico,
 * no a "fecha"), así que nunca se confunde un formato de fecha con una
 * longitud. Un comentario sin ninguna palabra de tipo (p. ej. "Año del
 * reporte de información") simplemente no aporta `max_length`, igual
 * que no aporta `required` — nunca se inventa un límite ausente.
 *
 * Sprint corrector "Precisión de filas y robustez de metadata", Tarea 2:
 * lo anterior describe el único caso real observado (0 o 1 número
 * distinto, nunca 2+ distintos). Si en el futuro una plantilla real
 * presentara una ambigüedad GENUINA (dos números DISTINTOS pegados a una
 * palabra de tipo en el mismo comentario), ya no se toma arbitrariamente
 * ninguno de los dos: `extraerLongitudMaxima()` devuelve `null` (se
 * comporta exactamente como si no hubiera ningún límite — nunca bloquea
 * la carga ni la prevalidación, y nunca aparece como un error de
 * validación para el operador) y se registra, aparte, una advertencia
 * TÉCNICA no bloqueante vía `PruebaLoggerService::warning()` con la
 * plantilla (cuando el llamador la conoce — parámetro opcional), la
 * hoja, la columna y el comentario completo, para que alguien pueda
 * revisar el archivo oficial real que lo provocó.
 */
class PlantillaMetadataReader
{
    /**
     * Declaración documental «tipo (N)» de la nota: palabra de tipo pegada a
     * un paréntesis con un único número. Es la misma ancla para la longitud
     * máxima y (Sprint 6.4) para el tipo: «numérico (5,2)» no coincide.
     */
    private const DECLARACION_TIPO = '/(alfanum[ée]rico|alfab[ée]tico|num[ée]rico)s?\s*\((\d+)\)/iu';

    /** Sprint 6.4: declaración documental de fecha de las plantillas oficiales. */
    private const DECLARACION_FECHA = '/tipo\s+fecha\s*\(\s*dd\/mm\/aaaa/iu';

    /**
     * @return array<string, array{comentario: ?string, required: ?bool, max_length: ?int, type: ?string}>
     */
    public function leerObligatoriedadDeEncabezados(string $filePath, string $nombreHoja, ?string $nombrePlantilla = null): array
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
                'max_length' => $comentario === null
                    ? null
                    : $this->extraerLongitudMaxima($comentario, $nombrePlantilla, $nombreHoja, (string) $nombreColumna),
                'type' => $comentario === null ? null : $this->extraerTipo($comentario),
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
        //
        // Subcadena en CUALQUIER posición (no solo al inicio): la
        // plantilla real "Cupos proyectados" antepone "Campo " antes de
        // "obligatario" — ver docblock de la clase para la evidencia.
        return stripos($comentario, 'obligat') !== false;
    }

    /**
     * Ver docblock de la clase para la evidencia real que sustenta este
     * patrón. El número queda atado a la palabra de tipo inmediatamente
     * anterior (con o sin espacio antes del paréntesis), nunca a un
     * paréntesis cualquiera del resto del comentario (p. ej. las listas
     * "Los valores válidos son: | 1 ... | 2 ..." no tienen la palabra de
     * tipo pegada al paréntesis, así que nunca se confunden con esto).
     *
     * Toma TODAS las coincidencias (no solo la primera) para distinguir
     * "repetido pero concordante" (0 ambigüedad real, caso real conocido
     * — ver docblock de la clase) de "genuinamente ambiguo" (2+ valores
     * DISTINTOS, nunca observado en las 22 plantillas auditadas): solo en
     * ese segundo caso se descarta el valor y se registra la advertencia.
     */
    private function extraerLongitudMaxima(string $comentario, ?string $nombrePlantilla, string $nombreHoja, string $nombreColumna): ?int
    {
        if (preg_match_all(self::DECLARACION_TIPO, $comentario, $coincidencias) === 0) {
            return null;
        }

        $valoresDistintos = array_unique(array_map('intval', $coincidencias[2]));

        if (count($valoresDistintos) > 1) {
            PruebaLoggerService::warning('plantillas', 'max_length.ambiguo', [
                'plantilla' => $nombrePlantilla,
                'hoja' => $nombreHoja,
                'columna' => $nombreColumna,
                'valores_encontrados' => $valoresDistintos,
                'comentario' => $comentario,
            ]);

            return null;
        }

        return $valoresDistintos[array_key_first($valoresDistintos)];
    }

    /**
     * Sprint 6.4 (6B-4, D-6.4-1): tipo documental de la columna, anclado a
     * la declaración de la nota (nunca a palabras sueltas: «sin decimales»
     * o «Fecha de…» no declaran tipo).
     * - «tipo fecha (dd/mm/aaaa…» -> `date`.
     * - Solo declaraciones «numérico (N)» -> `digits` (código o cantidad
     *   entera sin signo; conserva ceros iniciales).
     * - Alfabético y alfanumérico no aportan tipo (D-6.4-4; texto libre).
     * - Fecha y otra declaración a la vez, o tipos distintos: ambiguo -> null
     *   (se conserva el comportamiento anterior).
     */
    private function extraerTipo(string $comentario): ?string
    {
        $esFecha = preg_match(self::DECLARACION_FECHA, $comentario) === 1;
        preg_match_all(self::DECLARACION_TIPO, $comentario, $coincidencias);
        $palabras = array_unique(array_map(
            static fn (string $p) => str_replace(['é', 'É'], 'e', mb_strtolower($p)),
            $coincidencias[1]
        ));

        if ($esFecha) {
            return $palabras === [] ? 'date' : null;
        }

        return array_values($palabras) === ['numerico'] ? 'digits' : null;
    }
}
