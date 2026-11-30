<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Nucleo\Database;
use PDO;

/**
 * INC-004-A: dominios tomados de las tablas de referencia ya registradas en el
 * aplicativo (Tablas de referencia, `documentos_ayuda` de tipo
 * `tabla_referencia`), sin duplicar sus códigos en el código PHP.
 *
 * - `declarar()` (sin E/S, desde `DefinicionesPorPlantilla`): marca cada
 *   columna documentada que debe validarse contra una tabla.
 * - `aplicar()` (al ejecutar una prevalidación): carga cada tabla necesaria una
 *   sola vez y escribe sus códigos vigentes como `allowed_values`; el rechazo lo
 *   hace FormatValidator como error bloqueante en la celda (FORMAT_INVALID_VALUE).
 *
 * La tabla se identifica por la columna documental de su encabezado
 * (p. ej. ID_CINE_CAMPO_DETALLADO), no por su título, que se puede renombrar;
 * si hubiera varias, la más reciente. Vigencia (D-A2): la tabla trae
 * FECHA_INICIAL/FECHA_FINAL por código; un código es válido si su vigencia se
 * cruza con el periodo de la carga (semestre 1: 01/01-30/06; 2: 01/07-31/12).
 * Sin periodo, o sin esas columnas, no se filtra por vigencia. Tabla ausente,
 * vacía, sin códigos vigentes o con fallo de consulta: `ReferenciaNoDisponible`
 * (la comprobación nunca se da por ejecutada). Las tablas de referencia son
 * catálogos nacionales comunes a todas las instituciones.
 */
final class DominiosReferencia
{
    /** @var array<string, string> columna de la plantilla => tabla de referencia (nombre mostrado) */
    private const COLUMNAS = [
        'ID_CINE_CAMPO_DETALLADO' => 'Cine_Campo_Detallado',
    ];

    /** @var array<string, list<array{codigo: string, desde: ?\DateTimeImmutable, hasta: ?\DateTimeImmutable}>> */
    private static array $catalogos = [];

    /** Solo marca la columna; no lee ninguna tabla. */
    public static function declarar(array $columna): array
    {
        $tabla = self::COLUMNAS[(string) ($columna['name'] ?? '')] ?? null;

        if ($tabla !== null) {
            $columna['tabla_referencia'] = $tabla;
        }

        return $columna;
    }

    /**
     * @throws ReferenciaNoDisponible
     */
    public static function aplicar(array $definicion, ?int $anio = null, ?int $semestre = null, ?PDO $pdo = null): array
    {
        [$inicio, $fin] = self::ventana($anio, $semestre);

        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            foreach ($hoja['columns'] ?? [] as $j => $columna) {
                if (!isset($columna['tabla_referencia'])) {
                    continue;
                }

                $codigos = [];

                foreach (self::catalogo((string) $columna['name'], (string) $columna['tabla_referencia'], $pdo) as $fila) {
                    if (($fila['desde'] === null || $fin === null || $fila['desde'] <= $fin) && ($fila['hasta'] === null || $inicio === null || $fila['hasta'] >= $inicio)) {
                        $codigos[$fila['codigo']] = true;
                    }
                }

                if ($codigos === []) {
                    throw new ReferenciaNoDisponible("La tabla de referencia «{$columna['tabla_referencia']}» no tiene códigos vigentes para el periodo reportado; no fue posible validar {$columna['name']}.");
                }

                $definicion['sheets'][$i]['columns'][$j]['allowed_values'] = array_map('strval', array_keys($codigos));
            }
        }

        return $definicion;
    }

    /** Solo para pruebas: descarta los catálogos leídos en esta ejecución. */
    public static function olvidar(): void
    {
        self::$catalogos = [];
    }

    /**
     * @return list<array{codigo: string, desde: ?\DateTimeImmutable, hasta: ?\DateTimeImmutable}>
     */
    private static function catalogo(string $columna, string $tabla, ?PDO $pdo): array
    {
        if (isset(self::$catalogos[$columna])) {
            return self::$catalogos[$columna];
        }

        try {
            $registradas = ($pdo ?? Database::getConnection())
                ->query("SELECT id, archivo_path FROM documentos_ayuda WHERE tipo = 'tabla_referencia' AND activo = 1 AND archivo_path IS NOT NULL ORDER BY id DESC")
                ->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            throw new ReferenciaNoDisponible("No fue posible consultar la tabla de referencia «{$tabla}»; no se validó {$columna}.", 0, $e);
        }

        foreach ($registradas as $registrada) {
            $ruta = base_path((string) $registrada['archivo_path']);
            $archivo = is_file($ruta) ? @fopen($ruta, 'rb') : false;

            if ($archivo === false) {
                continue;
            }

            try {
                $encabezado = self::fila($archivo);

                if ($encabezado === null || !in_array($columna, $encabezado, true)) {
                    continue;
                }

                $indice = array_flip($encabezado);
                $filas = [];

                while (($fila = self::fila($archivo)) !== null) {
                    $codigo = trim((string) ($fila[$indice[$columna]] ?? ''));

                    if ($codigo !== '') {
                        $filas[] = [
                            'codigo' => $codigo,
                            'desde' => self::fecha($fila[$indice['FECHA_INICIAL'] ?? -1] ?? null),
                            'hasta' => self::fecha($fila[$indice['FECHA_FINAL'] ?? -1] ?? null),
                        ];
                    }
                }
            } finally {
                fclose($archivo);
            }

            if ($filas === []) {
                throw new ReferenciaNoDisponible("La tabla de referencia «{$tabla}» está vacía; no fue posible validar {$columna}.");
            }

            return self::$catalogos[$columna] = $filas;
        }

        throw new ReferenciaNoDisponible("La tabla de referencia «{$tabla}» no está registrada o su archivo no está disponible; no fue posible validar {$columna}.");
    }

    /** @param resource $archivo @return list<string>|null */
    private static function fila($archivo): ?array
    {
        $fila = fgetcsv($archivo, null, ';', '"', '');

        if ($fila === false) {
            return null;
        }

        return array_map(static fn ($v) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), $fila);
    }

    private static function fecha(?string $texto): ?\DateTimeImmutable
    {
        $texto = trim((string) $texto);
        $fecha = $texto === '' ? false : \DateTimeImmutable::createFromFormat('!d/m/Y', $texto);

        // Una fecha ilegible no se inventa: el código se trata como sin límite en ese extremo.
        return $fecha === false ? null : $fecha;
    }

    /** @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} */
    private static function ventana(?int $anio, ?int $semestre): array
    {
        if ($anio === null) {
            return [null, null];
        }

        return match ($semestre) {
            1 => [new \DateTimeImmutable("{$anio}-01-01"), new \DateTimeImmutable("{$anio}-06-30")],
            2 => [new \DateTimeImmutable("{$anio}-07-01"), new \DateTimeImmutable("{$anio}-12-31")],
            default => [new \DateTimeImmutable("{$anio}-01-01"), new \DateTimeImmutable("{$anio}-12-31")],
        };
    }
}
