<?php

declare(strict_types=1);

namespace Servicio\Participantes;

use Nucleo\Database;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;

/**
 * Importa la plantilla oficial "Participantes uno a uno" (fuente maestra
 * nacional, sin columna de institución) hacia la tabla `participantes`
 * existente, con `institucion_id = NULL` (ver database/schema.sql,
 * Sprint 4F).
 *
 * Estrategia deliberadamente simple (Sprint 4F, sección 14: "no staging
 * complejo si no es indispensable"): reemplazo completo de las filas
 * globales (`institucion_id IS NULL`) en una única transacción. No se creó
 * ninguna tabla de staging porque la UNIQUE KEY existente ya no protege
 * las filas NULL (ver nota en schema.sql) — la deduplicación exacta del
 * archivo se hace aquí, en memoria, antes de escribir nada.
 *
 * INC-PROD-002 (D4): protección preventiva. El reemplazo borra TODOS los
 * registros globales, así que se detiene sin escribir nada si:
 * - el archivo no trae ningún participante válido, o
 * - el maestro tiene registros locales: cualquier registro global cuyo
 *   identificador no sea de la fuente nacional (`snies-`), y también los
 *   creados o editados a mano en PVS (bitácora `participante_creado`/
 *   `participante_actualizado`), aunque usen el prefijo `snies-`.
 * No hay opción para forzarlo: conservar o reconciliar esos registros
 * requiere un diseño aprobado. La comprobación y el reemplazo ocurren bajo
 * `BloqueoMaestroParticipantes`, como las demás escrituras del maestro.
 * `simular()` informa el efecto de un reemplazo sin escribir nada; el script
 * de consola la ejecuta siempre y solo reemplaza con `--confirmar`.
 */
class ParticipanteImportService
{
    private const NOMBRE_HOJA = 'UnoAUno_Participantes_1202_1';

    private const COLUMNAS = [
        'ID_PARTICIPANTE',
        'NUM_DOCUMENTO',
        'PRIMER_NOMBRE',
        'SEGUNDO_NOMBRE',
        'PRIMER_APELLIDO',
        'SEGUNDO_APELLIDO',
    ];

    private const TAMANO_LOTE = 500;

    /** Prefijo de los identificadores de la fuente nacional («Participantes uno a uno»). */
    public const PREFIJO_NACIONAL = 'snies-';

    /**
     * @return array{filas_leidas:int, filas_omitidas_identidad_vacia:int, pares_distintos:int, filas_duplicadas_colapsadas:int, insertados:int, duracion_ms:int, memoria_pico_mb:float}
     */
    public function importar(string $filePath, ?int $limiteFilas = null): array
    {
        $inicio = microtime(true);

        [$distintos, $filasLeidas, $omitidasPorIdentidadVacia] = $this->leerArchivo($filePath, $limiteFilas);

        $filasDuplicadasColapsadas = $filasLeidas - $omitidasPorIdentidadVacia - count($distintos);

        $insertados = $this->reemplazarMaestro($distintos);

        return [
            'filas_leidas' => $filasLeidas,
            'filas_omitidas_identidad_vacia' => $omitidasPorIdentidadVacia,
            'pares_distintos' => count($distintos),
            'filas_duplicadas_colapsadas' => $filasDuplicadasColapsadas,
            'insertados' => $insertados,
            'duracion_ms' => (int) round((microtime(true) - $inicio) * 1000),
            'memoria_pico_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ];
    }

    /**
     * Lee el archivo nacional y deduplica los pares (el primero gana).
     *
     * @return array{0: array<string, array{id_participante:string, num_documento:string, primer_nombre:string, segundo_nombre:?string, primer_apellido:string, segundo_apellido:?string}>, 1: int, 2: int}
     */
    private function leerArchivo(string $filePath, ?int $limiteFilas): array
    {
        $hojaCruda = (new ExcelReader())->leerColumnas($filePath, self::NOMBRE_HOJA, self::COLUMNAS, $limiteFilas);

        $definicion = [
            'sheets' => [
                [
                    'name' => self::NOMBRE_HOJA,
                    'columns' => [
                        ['name' => 'ID_PARTICIPANTE', 'read_as' => 'text'],
                        ['name' => 'NUM_DOCUMENTO', 'read_as' => 'text'],
                    ],
                ],
            ],
        ];

        $registros = (new ExcelToDataAdapter())->adapt([self::NOMBRE_HOJA => $hojaCruda], $definicion)[self::NOMBRE_HOJA];
        unset($hojaCruda);

        $filasLeidas = count($registros);
        $omitidasPorIdentidadVacia = 0;

        /** @var array<string, array{id_participante:string, num_documento:string, primer_nombre:string, segundo_nombre:?string, primer_apellido:string, segundo_apellido:?string}> $distintos */
        $distintos = [];

        foreach ($registros as $registro) {
            $idParticipante = $this->normalizarTexto($registro['ID_PARTICIPANTE'] ?? null);
            $numDocumento = $this->normalizarTexto($registro['NUM_DOCUMENTO'] ?? null);

            if ($idParticipante === null || $numDocumento === null) {
                $omitidasPorIdentidadVacia++;

                continue;
            }

            $clave = $idParticipante . '|' . $numDocumento;

            // "El primero gana": si el mismo par se repite dentro del
            // archivo (duplicado exacto o con nombres ligeramente
            // distintos), se conserva la primera fila encontrada. No se
            // decide aquí cuál de las dos versiones del nombre es la
            // correcta — eso queda documentado como decisión pendiente
            // (Sprint 4E, sección Q-2).
            if (isset($distintos[$clave])) {
                continue;
            }

            $distintos[$clave] = [
                'id_participante' => $idParticipante,
                'num_documento' => $numDocumento,
                'primer_nombre' => (string) ($registro['PRIMER_NOMBRE'] ?? ''),
                'segundo_nombre' => $this->normalizarTexto($registro['SEGUNDO_NOMBRE'] ?? null),
                'primer_apellido' => (string) ($registro['PRIMER_APELLIDO'] ?? ''),
                'segundo_apellido' => $this->normalizarTexto($registro['SEGUNDO_APELLIDO'] ?? null),
            ];
        }

        unset($registros);

        return [$distintos, $filasLeidas, $omitidasPorIdentidadVacia];
    }

    private function normalizarTexto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /**
     * @param array<string, array{id_participante:string, num_documento:string, primer_nombre:string, segundo_nombre:?string, primer_apellido:string, segundo_apellido:?string}> $filas
     */
    private function reemplazarMaestro(array $filas): int
    {
        if ($filas === []) {
            throw new ImportacionMaestroBloqueada('Importación detenida: el archivo no trae ningún participante válido y el reemplazo dejaría vacío el maestro.');
        }

        return BloqueoMaestroParticipantes::ejecutar(Database::getConnection(), function (\PDO $pdo) use ($filas): int {
            $locales = self::registrosLocales($pdo);

            if ($locales > 0) {
                throw new ImportacionMaestroBloqueada(sprintf(
                    'Importación detenida: el maestro tiene %d registro(s) locales (incorporados desde la plantilla Participante '
                    . 'o registrados a mano) que el reemplazo completo eliminaría. No se modificó nada. Respalde la tabla '
                    . 'participantes y acuerde cómo conservarlos antes de importar.',
                    $locales
                ));
            }

            $pdo->exec('DELETE FROM participantes WHERE institucion_id IS NULL');

            $insertados = 0;

            foreach (array_chunk(array_values($filas), self::TAMANO_LOTE) as $lote) {
                $insertados += $this->insertarLote($pdo, $lote);
            }

            return $insertados;
        });
    }

    /** Acciones de bitácora del registro y la edición manual (`ParticipanteController`). */
    public const ACCIONES_MANUALES = ['participante_creado', 'participante_actualizado'];

    /**
     * INC-PROD-002: registros globales que no provienen de la fuente nacional: sin
     * prefijo `snies-`, o creados o editados a mano en PVS (con cualquier prefijo).
     */
    public static function registrosLocales(\PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM participantes p
             WHERE p.institucion_id IS NULL
               AND (p.id_participante NOT LIKE ?
                    OR EXISTS (SELECT 1 FROM actividad_log a
                               WHERE a.subject_type = 'participantes' AND a.subject_id = p.id AND a.accion IN (?, ?)))"
        );
        $stmt->execute([self::PREFIJO_NACIONAL . '%', ...self::ACCIONES_MANUALES]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * INC-PROD-002: efecto de un reemplazo, sin escribir nada.
     *
     * @return array{actuales:int, recibidos:int, se_conservarian:int, desaparecerian:int, nuevos:int, locales:int,
     *     recibidos_sin_prefijo_nacional:int, filas_omitidas_identidad_vacia:int, filas_duplicadas_colapsadas:int}
     */
    public function simular(string $filePath, ?int $limiteFilas = null): array
    {
        [$distintos, $filasLeidas, $omitidas] = $this->leerArchivo($filePath, $limiteFilas);
        $pdo = Database::getConnection();
        $actuales = [];

        foreach ($pdo->query('SELECT id_participante, num_documento FROM participantes WHERE institucion_id IS NULL', \PDO::FETCH_NUM) as [$id, $doc]) {
            $actuales[$id . '|' . $doc] = true;
        }

        $conservados = count(array_intersect_key($distintos, $actuales));

        return [
            'actuales' => count($actuales),
            'recibidos' => count($distintos),
            'se_conservarian' => $conservados,
            'desaparecerian' => count($actuales) - $conservados,
            'nuevos' => count($distintos) - $conservados,
            'locales' => self::registrosLocales($pdo),
            'recibidos_sin_prefijo_nacional' => count(array_filter(array_keys($distintos), static fn (string $k) => !str_starts_with($k, self::PREFIJO_NACIONAL))),
            'filas_omitidas_identidad_vacia' => $omitidas,
            'filas_duplicadas_colapsadas' => $filasLeidas - $omitidas - count($distintos),
        ];
    }

    /**
     * @param list<array{id_participante:string, num_documento:string, primer_nombre:string, segundo_nombre:?string, primer_apellido:string, segundo_apellido:?string}> $lote
     */
    private function insertarLote(\PDO $pdo, array $lote): int
    {
        $placeholders = [];
        $valores = [];

        foreach ($lote as $i => $fila) {
            $placeholders[] = "(NULL, :id_participante_{$i}, :num_documento_{$i}, :primer_nombre_{$i}, :segundo_nombre_{$i}, :primer_apellido_{$i}, :segundo_apellido_{$i})";

            $valores["id_participante_{$i}"] = $fila['id_participante'];
            $valores["num_documento_{$i}"] = $fila['num_documento'];
            $valores["primer_nombre_{$i}"] = $fila['primer_nombre'];
            $valores["segundo_nombre_{$i}"] = $fila['segundo_nombre'];
            $valores["primer_apellido_{$i}"] = $fila['primer_apellido'];
            $valores["segundo_apellido_{$i}"] = $fila['segundo_apellido'];
        }

        $sql = 'INSERT INTO participantes
                    (institucion_id, id_participante, num_documento, primer_nombre, segundo_nombre, primer_apellido, segundo_apellido)
                VALUES ' . implode(', ', $placeholders);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($valores);

        return count($lote);
    }
}
